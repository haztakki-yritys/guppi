<?php

declare(strict_types=1);

namespace App\Files;

use App\Exceptions\KamalException;
use Illuminate\Support\Facades\File;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Kamal merges a destination's file over deploy.yml, so the
 * new environment gets its own service name and volumes,
 * and with them its own containers, accessories and
 * files, instead of taking over production's.
 */
readonly class DestinationFile
{
    private const string ERB_PLACEHOLDER = 'erb-value';

    public function __construct(
        private string $root,
        private string $destination,
    ) {}

    /**
     * Kamal runs its deploy files through ERB first. Lines that only hold ERB
     * code are dropped and printed values become a placeholder, which is
     * enough to read settings such as the service, volumes and servers.
     */
    public static function withoutErb(string $contents): string
    {
        return (string) preg_replace(['/^\s*<%(?!=).*%>\s*$/m', '/<%=.*?%>/'], ['', self::ERB_PLACEHOLDER], $contents);
    }

    public function path(): string
    {
        return "{$this->root}/config/deploy.{$this->destination}.yml";
    }

    public function exists(): bool
    {
        return File::exists($this->path());
    }

    public function write(): void
    {
        $base = $this->readableBaseSettings();

        $service = $base['service'] ?? basename($this->root);

        $settings = array_filter([
            'service' => "{$service}-{$this->destination}",
            'volumes' => $this->ownVolumes($base['volumes'] ?? []),
            'env' => array_filter(['clear' => $this->ownAccessoryHosts($base, $service)]),
            'accessories' => $this->ownAccessoryVolumes($base['accessories'] ?? []),
        ]);

        File::put(
            $this->path(),
            "# Kamal merges this file over deploy.yml, and lists here replace the ones there.\n\n"
                . Yaml::dump($settings, 6, 2),
        );
    }

    /**
     * Kamal reads only .kamal/secrets-common and the destination's
     * own file for a destination, never .kamal/secrets, so the
     * new environment starts with a copy of production's.
     */
    public function copySecrets(): bool
    {
        $production = "{$this->root}/.kamal/secrets";

        $own = "{$this->root}/.kamal/secrets.{$this->destination}";

        if (! File::exists($production) || File::exists($own)) {
            return false;
        }

        File::copy($production, $own);

        chmod($own, fileperms($production) & 0777);

        return true;
    }

    /**
     * @return list<string>
     */
    public function accessoryNames(): array
    {
        try {
            return array_keys($this->baseSettings()['accessories'] ?? []);
        } catch (ParseException) {
            return [];
        }
    }

    /**
     * @param  list<string>  $volumes
     * @return list<string>
     */
    private function ownVolumes(array $volumes): array
    {
        return array_map(function (string $volume) {
            [$source, $rest] = array_pad(explode(':', $volume, 2), 2, null);

            if ($rest === null || str_starts_with($source, '/') || str_starts_with($source, '.')) {
                return $volume;
            }

            return "{$source}-{$this->destination}:{$rest}";
        }, $volumes);
    }

    /**
     * Kamal names an accessory's container after the service, so a setting such as
     * DB_HOST: app-mysql, or a URL such as redis://app-redis:6379, would
     * point the new environment at production's own accessory.
     *
     * @param  array<string, mixed>  $base
     * @return array<string, string>
     */
    private function ownAccessoryHosts(array $base, string $service): array
    {
        $replacements = [];

        foreach (array_keys($base['accessories'] ?? []) as $accessory) {
            $replacements["{$service}-{$accessory}"] = "{$service}-{$this->destination}-{$accessory}";
        }

        $changed = [];

        foreach ($base['env']['clear'] ?? [] as $name => $value) {
            if (! is_string($value)) {
                continue;
            }

            $replaced = $this->replaceHosts($value, $replacements);

            if ($replaced !== $value) {
                $changed[$name] = $replaced;
            }
        }

        return $changed;
    }

    /**
     * @param  array<string, string>  $replacements
     */
    private function replaceHosts(string $value, array $replacements): string
    {
        foreach ($replacements as $from => $to) {
            $value = (string) preg_replace(
                '/(?<![A-Za-z0-9.-])' . preg_quote($from, '/') . '(?![A-Za-z0-9-])/',
                $to,
                $value,
            );
        }

        return $value;
    }

    /**
     * Two MySQL containers writing to one data volume corrupt it, so each
     * accessory's named volumes get the environment's name too.
     *
     * @param  array<string, mixed>  $accessories
     * @return array<string, array{volumes: list<string>}>
     */
    private function ownAccessoryVolumes(array $accessories): array
    {
        $own = [];

        foreach ($accessories as $name => $accessory) {
            $volumes = is_array($accessory) ? $accessory['volumes'] ?? [] : [];

            $renamed = $this->ownVolumes($volumes);

            if ($renamed !== $volumes) {
                $own[$name] = ['volumes' => $renamed];
            }
        }

        return $own;
    }

    /**
     * @return array<string, mixed>
     */
    private function baseSettings(): array
    {
        $path = "{$this->root}/config/deploy.yml";

        if (! File::exists($path)) {
            return [];
        }

        return (array) Yaml::parse(self::withoutErb(File::get($path)));
    }

    /**
     * Writing the file from a deploy.yml Guppi can't read would leave the
     * new environment on production's volumes and database, so it stops.
     *
     * @return array<string, mixed>
     */
    private function readableBaseSettings(): array
    {
        try {
            return $this->baseSettings();
        } catch (ParseException $problem) {
            throw KamalException::deployFileUnreadable($problem->getMessage());
        }
    }
}
