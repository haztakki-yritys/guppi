<?php

declare(strict_types=1);

namespace App\Data;

use App\Enums\AccountProvider;
use App\Exceptions\InvalidProjectSettingsException;
use App\Exceptions\ProjectNotFoundException;
use App\Exceptions\UnknownEnvironmentException;
use App\Services\AccountService;
use App\Settings\AccessSettings;
use App\Settings\BackupSettings;
use App\Settings\PreviewSettings;
use App\Settings\ServerSettings;
use DateTimeZone;
use Illuminate\Support\Collection;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

readonly class Project
{
    /**
     * @param  array<string, mixed>  $settings
     * @param  Collection<string, Environment>  $environments
     */
    public function __construct(
        public string $root,
        private array $settings,
        private Collection $environments,
    ) {}

    public static function settingsFileName(): string
    {
        return 'guppi.yml';
    }

    public static function secretsFileName(): string
    {
        return '.env.guppi';
    }

    public static function discover(string $directory): self
    {
        $current = $directory;

        while (! is_file($current . DIRECTORY_SEPARATOR . self::settingsFileName())) {
            $parent = dirname($current);

            if ($parent === $current) {
                throw ProjectNotFoundException::above($directory, self::settingsFileName());
            }

            $current = $parent;
        }

        return self::fromFile($current . DIRECTORY_SEPARATOR . self::settingsFileName());
    }

    public static function fromFile(string $path): self
    {
        try {
            $settings = Yaml::parseFile($path) ?? [];
        } catch (ParseException $problem) {
            throw InvalidProjectSettingsException::unreadable($path, $problem->getMessage());
        }

        if (! is_array($settings)) {
            throw InvalidProjectSettingsException::unreadable($path, 'It should hold settings such as environments.');
        }

        return self::fromSettings(dirname($path), $settings, $path);
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    public static function fromSettings(string $root, array $settings, string $source = 'guppi.yml'): self
    {
        $environments = Collection::make(self::ensureEnvironmentsAreNamed($settings['environments'] ?? []))->map(fn (
            ?array $environmentSettings,
            string $name,
        ) => Environment::fromSettings($name, $environmentSettings ?? []));

        self::ensureTimezoneExists($settings['timezone'] ?? null);

        if ($environments->isEmpty()) {
            throw InvalidProjectSettingsException::withoutEnvironments($source);
        }

        $defaultEnvironmentName = $settings['default'] ?? null;

        if ($defaultEnvironmentName !== null && ! $environments->has($defaultEnvironmentName)) {
            throw InvalidProjectSettingsException::unknownDefault($source, $defaultEnvironmentName);
        }

        return new self($root, $settings, $environments);
    }

    public function settingsPath(): string
    {
        return $this->root . DIRECTORY_SEPARATOR . self::settingsFileName();
    }

    public function secretsPath(): string
    {
        return $this->root . DIRECTORY_SEPARATOR . self::secretsFileName();
    }

    public function knownHostsPath(): string
    {
        return $this->root . DIRECTORY_SEPARATOR . '.guppi' . DIRECTORY_SEPARATOR . 'known_hosts';
    }

    public function name(): string
    {
        return $this->settings['name'] ?? basename($this->root);
    }

    /**
     * @return array<string, mixed>
     */
    public function settings(): array
    {
        return $this->settings;
    }

    /**
     * @return Collection<string, Environment>
     */
    public function environments(): Collection
    {
        return $this->environments;
    }

    public function environment(string $name): Environment
    {
        return
            $this->environments->get($name) ?? throw UnknownEnvironmentException::named(
                $name,
                $this->environments->keys()->all(),
            );
    }

    public function defaultEnvironment(): ?Environment
    {
        $defaultEnvironmentName = $this->settings['default'] ?? null;

        if ($defaultEnvironmentName !== null) {
            return $this->environment($defaultEnvironmentName);
        }

        if ($this->environments->count() === 1) {
            return $this->environments->first();
        }

        return null;
    }

    public function environmentForBranch(string $branch): ?Environment
    {
        return $this->environments->first(fn (Environment $environment) => $environment->deploysFromBranch($branch));
    }

    public function timezone(): ?string
    {
        return $this->settings['timezone'] ?? null;
    }

    /**
     * The name becomes part of a file path on this machine, so
     * a guppi.yml from someone else's repository must not
     * be able to point it outside Guppi's own folder.
     */
    public function accountName(AccountProvider $provider): ?string
    {
        $name = $this->settings['accounts'][$provider->value] ?? null;

        if ($name !== null && (! is_string($name) || ! new AccountService()->isValidName($name))) {
            throw InvalidProjectSettingsException::invalid(
                "accounts.{$provider->value}",
                'an account name made of lowercase letters, numbers and dashes, in quotes when it is only numbers',
            );
        }

        return $name;
    }

    public function isLaravel(): bool
    {
        return array_key_exists('laravel', $this->settings);
    }

    public function laravelRole(): string
    {
        return $this->settings['laravel']['role'] ?? 'web';
    }

    /**
     * @return list<string>
     */
    public function queues(): array
    {
        return $this->settings['laravel']['queues'] ?? ['default'];
    }

    public function server(): ServerSettings
    {
        return ServerSettings::fromSettings($this->settings['server'] ?? []);
    }

    public function backups(): BackupSettings
    {
        return BackupSettings::fromSettings($this->settings['backups'] ?? [], $this->settingsPath());
    }

    public function previews(): PreviewSettings
    {
        return PreviewSettings::fromSettings($this->settings['previews'] ?? [], $this->settingsPath());
    }

    public function access(): AccessSettings
    {
        return AccessSettings::fromSettings($this->settings['access'] ?? []);
    }

    /**
     * @return array<string, array<string, mixed>|null>
     */
    private static function ensureEnvironmentsAreNamed(mixed $environments): array
    {
        $valid =
            is_array($environments)
            && array_all(
                $environments,
                fn (mixed $environment, int|string $name) => (
                    is_string($name)
                    && ($environment === null || is_array($environment))
                ),
            );

        if (! $valid) {
            throw InvalidProjectSettingsException::invalid(
                'environments',
                'a list of named environments, such as production: {}',
            );
        }

        return $environments;
    }

    private static function ensureTimezoneExists(mixed $timezone): void
    {
        if ($timezone !== null && ! in_array($timezone, DateTimeZone::listIdentifiers(), true)) {
            throw InvalidProjectSettingsException::invalid('timezone', 'a time zone such as Europe/London');
        }
    }
}
