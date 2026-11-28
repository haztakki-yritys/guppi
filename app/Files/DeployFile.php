<?php

declare(strict_types=1);

namespace App\Files;

use App\Data\Environment;
use App\Data\Project;
use App\Services\ScaffoldService;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Edits the text rather than dumping parsed YAML, so the
 * file keeps its comments, ordering and quoting.
 */
readonly class DeployFile
{
    public function __construct(
        public string $path,
    ) {}

    public static function for(Project $project, Environment $environment): self
    {
        $name = $environment->destination === null ? 'deploy.yml' : "deploy.{$environment->destination}.yml";

        return new self($project->root . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . $name);
    }

    public function servesOverHttps(string $domain): bool
    {
        $proxy = $this->settings()['proxy'] ?? [];

        return ($proxy['ssl'] ?? false) === true && in_array($domain, $this->hostsIn($proxy), true);
    }

    /**
     * Returns false when the file is too unusual to
     * change safely, such as one that uses ERB.
     */
    public function addHttpsDomain(string $domain): bool
    {
        if ($this->servesOverHttps($domain) || ! $this->canBeEdited()) {
            return $this->servesOverHttps($domain);
        }

        $original = $this->contents();

        $changed = $this->withSsl($this->withHost($original, $domain));

        if (! $this->isOnlyTheProxyChange($original, $changed, $domain)) {
            return false;
        }

        $this->write($changed);

        return true;
    }

    /**
     * Replaces the placeholder that guppi init writes, or
     * the address of the server this one replaced.
     */
    public function pointAtServer(string $address, ?string $previousAddress, ?string $architecture): bool
    {
        if (! File::exists($this->path)) {
            return false;
        }

        $original = $this->contents();

        $oldAddresses = array_values(array_filter([ScaffoldService::placeholderHost(), $previousAddress]));

        $changed = preg_replace($this->wholeAddressPattern($oldAddresses), $address, $original);

        if ($changed === $original) {
            return preg_match($this->wholeAddressPattern([$address]), $original) === 1;
        }

        if ($architecture !== null) {
            $changed = preg_replace('/^(\s*arch:\s*)(amd64|arm64)(\s*)$/m', '${1}' . $architecture . '${3}', $changed);
        }

        if (! $this->parses($changed)) {
            return false;
        }

        $this->write($changed);

        return true;
    }

    /**
     * A file Guppi can't read is assumed to have its own
     * proxy, so it never causes a false warning.
     */
    public function definesItsOwnProxy(): bool
    {
        return ! $this->canBeEdited() || array_key_exists('proxy', $this->settings());
    }

    /**
     * @param  list<string>  $domains
     */
    public function proxySnippet(array $domains): string
    {
        return implode("\n", [
            'proxy:',
            '  hosts:',
            ...array_map(fn (string $domain) => "    - {$domain}", $domains),
            '  ssl: true',
        ]);
    }

    /**
     * Matches an address only where it stands alone, so 1.2.3.4
     * never matches inside 11.2.3.45, and it works in block
     * lists, inline lists and quoted values alike.
     *
     * @param  list<string>  $addresses
     */
    private function wholeAddressPattern(array $addresses): string
    {
        $alternatives = implode('|', array_map(fn (string $address) => preg_quote($address, '/'), $addresses));

        return '/(?<![0-9A-Za-z.:])(' . $alternatives . ')(?![0-9A-Za-z.:])/';
    }

    private function contents(): string
    {
        return str_replace("\r\n", "\n", File::get($this->path));
    }

    private function write(string $contents): void
    {
        $usesWindowsLineEndings = str_contains(File::get($this->path), "\r\n");

        File::put($this->path, $usesWindowsLineEndings ? str_replace("\n", "\r\n", $contents) : $contents);
    }

    private function canBeEdited(): bool
    {
        return
            File::exists($this->path)
            && ! Str::contains($this->contents(), '<%')
            && $this->parses($this->contents());
    }

    private function withHost(string $contents, string $domain): string
    {
        $lines = explode("\n", $contents);

        $proxyLine = $this->proxyLineIndex($lines);

        if ($proxyLine === null) {
            return rtrim($contents, "\n") . "\n\nproxy:\n  hosts:\n    - {$domain}\n";
        }

        $indent = $this->childIndent($lines, $proxyLine);

        $hostLine = $this->childLineIndex($lines, $proxyLine, $indent, 'host');

        if ($hostLine !== null) {
            $existing = trim(Str::after($lines[$hostLine], ':'));

            array_splice($lines, $hostLine, 1, [
                "{$indent}hosts:",
                "{$indent}  - {$existing}",
                "{$indent}  - {$domain}",
            ]);

            return implode("\n", $lines);
        }

        $hostsLine = $this->childLineIndex($lines, $proxyLine, $indent, 'hosts');

        if ($hostsLine !== null) {
            $lastItem = $hostsLine;

            for ($next = $hostsLine + 1; isset($lines[$next]) && preg_match('/^\s+(- |#)/', $lines[$next]); $next++) {
                if (preg_match('/^\s+- /', $lines[$next])) {
                    $lastItem = $next;
                }
            }

            $itemPrefix = $lastItem === $hostsLine ? "{$indent}  - " : Str::before($lines[$lastItem], '- ') . '- ';

            array_splice($lines, $lastItem + 1, 0, ["{$itemPrefix}{$domain}"]);

            return implode("\n", $lines);
        }

        array_splice($lines, $proxyLine + 1, 0, ["{$indent}hosts:", "{$indent}  - {$domain}"]);

        return implode("\n", $lines);
    }

    private function withSsl(string $contents): string
    {
        $lines = explode("\n", $contents);

        $proxyLine = $this->proxyLineIndex($lines);

        $indent = $this->childIndent($lines, $proxyLine);

        $sslLine = $this->childLineIndex($lines, $proxyLine, $indent, 'ssl');

        if ($sslLine === null) {
            array_splice($lines, $proxyLine + 1, 0, ["{$indent}ssl: true"]);
        } else {
            $lines[$sslLine] = "{$indent}ssl: true";
        }

        return implode("\n", $lines);
    }

    /**
     * @param  list<string>  $lines
     */
    private function proxyLineIndex(array $lines): ?int
    {
        return array_find_key($lines, fn (string $line) => preg_match('/^proxy:\s*(#.*)?$/', $line) === 1);
    }

    /**
     * @param  list<string>  $lines
     */
    private function childIndent(array $lines, int $parentLine): string
    {
        foreach (array_slice($lines, $parentLine + 1) as $line) {
            if (trim($line) === '' || str_starts_with(trim($line), '#')) {
                continue;
            }

            preg_match('/^(\s*)/', $line, $matches);

            return $matches[1] === '' ? $this->defaultIndent() : $matches[1];
        }

        return $this->defaultIndent();
    }

    /**
     * @param  list<string>  $lines
     */
    private function childLineIndex(array $lines, int $parentLine, string $indent, string $key): ?int
    {
        for ($index = $parentLine + 1; $index < count($lines); $index++) {
            $line = $lines[$index];

            if ($line !== '' && ! str_starts_with($line, ' ') && ! str_starts_with($line, '#')) {
                return null;
            }

            if (preg_match('/^' . preg_quote($indent, '/') . preg_quote($key, '/') . ':(\s|$)/', $line) === 1) {
                return $index;
            }
        }

        return null;
    }

    private function isOnlyTheProxyChange(string $original, string $changed, string $domain): bool
    {
        if (! $this->parses($changed)) {
            return false;
        }

        $before = Yaml::parse($original) ?? [];
        $after = Yaml::parse($changed);

        $proxy = $after['proxy'] ?? [];

        $hostsBefore = $this->hostsIn($before['proxy'] ?? []);

        return
            ($proxy['ssl'] ?? null) === true
            && $this->hostsIn($proxy) === [...$hostsBefore, ...array_diff([$domain], $hostsBefore)]
            && Arr::except($after, 'proxy') === Arr::except($before, 'proxy')
            && Arr::except($proxy, ['host', 'hosts', 'ssl']) === Arr::except(
                $before['proxy'] ?? [],
                [
                    'host',
                    'hosts',
                    'ssl',
                ],
            );
    }

    /**
     * @param  array<string, mixed>  $proxy
     * @return list<string>
     */
    private function hostsIn(array $proxy): array
    {
        return array_values([...((array) ($proxy['host'] ?? [])), ...($proxy['hosts'] ?? [])]);
    }

    /**
     * @return array<string, mixed>
     */
    private function settings(): array
    {
        if (! $this->canBeEdited()) {
            return [];
        }

        return Yaml::parse($this->contents()) ?? [];
    }

    private function parses(string $contents): bool
    {
        try {
            Yaml::parse($contents);

            return true;
        } catch (ParseException) {
            return false;
        }
    }

    private function defaultIndent(): string
    {
        return '  ';
    }
}
