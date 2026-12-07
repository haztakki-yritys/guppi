<?php

declare(strict_types=1);

namespace App\Files;

use App\Data\Environment;
use App\Data\Project;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * The named Docker volumes an environment's app mounts. Kamal lets a
 * destination's file replace the list in deploy.yml, and bind mounts
 * such as /data:/data are folders on the server, not volumes.
 */
readonly class DeployFileVolumes
{
    public function __construct(
        private Project $project,
    ) {}

    /**
     * Null when a file Kamal reads can’t be read here, such as
     * one whose volumes come from ERB, so nothing is guessed.
     *
     * @return list<string>|null
     */
    public function for(Environment $environment): ?array
    {
        $paths = array_filter([
            $environment->destination === null ? null : "{$this->configPath()}/deploy.{$environment->destination}.yml",
            "{$this->configPath()}/deploy.yml",
        ]);

        foreach ($paths as $path) {
            if (! File::exists($path)) {
                continue;
            }

            $settings = $this->settingsIn($path);

            if ($settings === null) {
                return null;
            }

            if (array_key_exists('volumes', $settings)) {
                return $this->volumeNames($settings['volumes']);
            }
        }

        return [];
    }

    /**
     * Read the way Kamal’s ERB leaves it, as far as Guppi can tell.
     * Volumes with any ERB among them, printed or deciding which
     * lines apply, can’t be read, so nothing is guessed.
     *
     * @return array<string, mixed>|null
     */
    private function settingsIn(string $path): ?array
    {
        $contents = File::get($path);

        if ($this->volumesUseErb($contents)) {
            return null;
        }

        try {
            $settings = Yaml::parse(DestinationFile::withoutErb($contents)) ?? [];
        } catch (ParseException) {
            return null;
        }

        return is_array($settings) ? $settings : null;
    }

    private function volumesUseErb(string $contents): bool
    {
        return preg_match('/^volumes:.*?(?=^[^\s#<]|\z)/ms', $contents, $matches) === 1 && str_contains($matches[0], '<%');
    }

    /**
     * @return list<string>
     */
    private function volumeNames(mixed $volumes): array
    {
        if (! is_array($volumes)) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map($this->volumeName(...), $volumes))));
    }

    private function volumeName(mixed $volume): ?string
    {
        if (! is_string($volume) || ! str_contains($volume, ':')) {
            return null;
        }

        $source = Str::before($volume, ':');

        return preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]*$/D', $source) === 1 ? $source : null;
    }

    private function configPath(): string
    {
        return "{$this->project->root}/config";
    }
}
