<?php

declare(strict_types=1);

namespace App\Files;

use App\Exceptions\SshConfigException;
use Illuminate\Support\Facades\File;

readonly class SshConfigFile
{
    public function __construct(
        private string $path,
    ) {}

    public static function forThisUser(): self
    {
        return new self(getenv('HOME') . '/.ssh/config');
    }

    /**
     * SSH uses the first value it finds for each setting, so a Host * block
     * near the top would win over the alias. The alias goes above the
     * first Host or Match line, below any Include at the top.
     *
     * @param  array<string, string>  $settings
     */
    public function put(string $alias, array $settings): void
    {
        $this->ensureAliasIsGuppis($alias);

        $lines = $this->withoutBlock($this->lines(), $alias);

        $position = $this->firstHostLine($lines) ?? count($lines);

        array_splice($lines, $position, 0, [...$this->block($alias, $settings), '']);

        $this->write($lines);
    }

    public function remove(string $alias): bool
    {
        $lines = $this->lines();

        $remaining = $this->withoutBlock($lines, $alias);

        if ($remaining === $lines) {
            return false;
        }

        $this->write($remaining);

        return true;
    }

    public function hasAlias(string $alias): bool
    {
        return $this->blockRange($this->lines(), $alias) !== null;
    }

    private function ensureAliasIsGuppis(string $alias): void
    {
        $outsideGuppisBlocks = $this->withoutBlock($this->lines(), $alias);

        foreach ($outsideGuppisBlocks as $line) {
            if (preg_match('/^\s*Host(?:\s*=\s*|\s+)(.+)$/i', $line, $matches) === 1) {
                if (in_array($alias, preg_split('/\s+/', trim($matches[1])) ?: [], true)) {
                    throw SshConfigException::aliasTaken($alias, $this->path);
                }
            }
        }
    }

    /**
     * @param  array<string, string>  $settings
     * @return list<string>
     */
    private function block(string $alias, array $settings): array
    {
        $lines = [$this->beginMarker($alias), "Host {$alias}"];

        foreach ($settings as $name => $value) {
            if (preg_match('/[\r\n]/', $value) === 1) {
                throw SshConfigException::multiLineValue($name);
            }

            $lines[] = '    ' . $name . ' ' . ($name === 'ProxyCommand' ? $value : $this->quoted($value));
        }

        $lines[] = $this->endMarker($alias);

        return $lines;
    }

    private function quoted(string $value): string
    {
        return preg_match('/\s/', $value) === 1 && ! str_contains($value, '"') ? '"' . $value . '"' : $value;
    }

    /**
     * @param  list<string>  $lines
     * @return list<string>
     */
    private function withoutBlock(array $lines, string $alias): array
    {
        $range = $this->blockRange($lines, $alias);

        if ($range === null) {
            return $lines;
        }

        [$start, $end] = $range;

        $after = ($lines[$end + 1] ?? null) === '' ? $end + 2 : $end + 1;

        return [...array_slice($lines, 0, $start), ...array_slice($lines, $after)];
    }

    /**
     * @param  list<string>  $lines
     * @return array{int, int}|null
     */
    private function blockRange(array $lines, string $alias): ?array
    {
        $start = array_search($this->beginMarker($alias), $lines, true);

        $end = array_search($this->endMarker($alias), $lines, true);

        return $start === false || $end === false || $end < $start ? null : [$start, $end];
    }

    /**
     * @param  list<string>  $lines
     */
    private function firstHostLine(array $lines): ?int
    {
        foreach ($lines as $index => $line) {
            if (preg_match('/^\s*(Host|Match)(\s|=)/i', $line) === 1 || str_starts_with($line, '# Guppi begins ')) {
                return $index;
            }
        }

        return null;
    }

    private function beginMarker(string $alias): string
    {
        return "# Guppi begins {$alias}";
    }

    private function endMarker(string $alias): string
    {
        return "# Guppi ends {$alias}";
    }

    private function usesWindowsLineEndings(): bool
    {
        return is_file($this->path) && str_contains(File::get($this->path), "\r\n");
    }

    /**
     * @return list<string>
     */
    private function lines(): array
    {
        if (! is_file($this->path)) {
            return [];
        }

        return explode("\n", rtrim(str_replace("\r\n", "\n", File::get($this->path)), "\n"));
    }

    /**
     * Dotfiles often link ~/.ssh/config into a repository, so the link is
     * kept and its target is written. SSH refuses a config that others
     * can write, so the file is only ever readable by you.
     *
     * @param  list<string>  $lines
     */
    private function write(array $lines): void
    {
        File::ensureDirectoryExists(dirname($this->path), 0700);

        $target = realpath($this->path) ?: $this->path;

        $temporary = "{$target}.guppi-" . bin2hex(random_bytes(4));

        $contents = ltrim(rtrim(implode("\n", $lines), "\n"), "\n") . "\n";

        File::put($temporary, $this->usesWindowsLineEndings() ? str_replace("\n", "\r\n", $contents) : $contents);

        chmod($temporary, 0600);

        if (! rename($temporary, $target)) {
            File::delete($temporary);

            throw SshConfigException::unwritable($this->path);
        }
    }
}
