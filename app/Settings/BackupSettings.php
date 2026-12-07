<?php

declare(strict_types=1);

namespace App\Settings;

use App\Exceptions\InvalidProjectSettingsException;
use Illuminate\Support\Collection;

readonly class BackupSettings
{
    /**
     * @param  list<string>  $volumes
     * @param  list<string>  $excludedVolumes
     * @param  list<string>  $alertRecipients
     * @param  list<string>  $verifyTables
     * @param  Collection<string, BackupDestination>  $destinations
     */
    public function __construct(
        private string $source,
        private ?string $environmentName,
        public string $mysqlAccessory,
        public string $databaseSchedule,
        public array $volumes,
        public array $excludedVolumes,
        public string $filesSchedule,
        public BackupRetention $retention,
        public int $keepOnServer,
        private ?string $publicKey,
        public array $alertRecipients,
        public array $verifyTables,
        public Collection $destinations,
    ) {
        $this->ensureValuesAreSafeForTheServer();
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    public static function fromSettings(array $settings, string $source): self
    {
        return new self(
            source: $source,
            environmentName: $settings['environment'] ?? null,
            mysqlAccessory: $settings['database']['accessory'] ?? 'mysql',
            databaseSchedule: $settings['database']['schedule'] ?? 'hourly',
            volumes: $settings['files']['volumes'] ?? [],
            excludedVolumes: $settings['files']['excluded_volumes'] ?? [],
            filesSchedule: $settings['files']['schedule'] ?? '*-*-* 03:00:00',
            retention: BackupRetention::fromSettings($settings['retention'] ?? []),
            keepOnServer: (int) ($settings['keep_on_server'] ?? 3),
            publicKey: $settings['public_key'] ?? null,
            alertRecipients: $settings['alerts'] ?? [],
            verifyTables: $settings['verify_tables'] ?? [],
            destinations: Collection::make($settings['destinations'] ?? [])->map(
                fn (array $destination, string $name) => BackupDestination::fromSettings($name, $destination),
            ),
        );
    }

    public function environmentName(): string
    {
        return $this->environmentName ?? throw InvalidProjectSettingsException::missing($this->source, 'backups.environment');
    }

    public function publicKey(): string
    {
        return $this->publicKey ?? throw InvalidProjectSettingsException::missing($this->source, 'backups.public_key');
    }

    public function hasPublicKey(): bool
    {
        return $this->publicKey !== null;
    }

    public function destination(string $name): BackupDestination
    {
        return
            $this->destinations->get($name) ?? throw InvalidProjectSettingsException::missing(
                $this->source,
                "backups.destinations.{$name}",
            );
    }

    /**
     * @return Collection<string, BackupDestination>
     */
    public function configuredDestinations(): Collection
    {
        if ($this->destinations->isEmpty()) {
            throw InvalidProjectSettingsException::missing($this->source, 'backups.destinations');
        }

        return $this->destinations;
    }

    /**
     * These values end up in a systemd unit and a file that the server's root user
     * reads, so anything that could add a line or a shell command is refused.
     */
    private function ensureValuesAreSafeForTheServer(): void
    {
        $this->ensureKeepOnServerIsPositive();

        $this->ensureDestinationNamesAreDistinct();

        $this->ensureMatches(
            'backups.database.schedule',
            $this->databaseSchedule,
            '/^[A-Za-z0-9*:,\/ .~-]+$/D',
            'a systemd calendar time, such as hourly',
        );
        $this->ensureMatches(
            'backups.files.schedule',
            $this->filesSchedule,
            '/^[A-Za-z0-9*:,\/ .~-]+$/D',
            'a systemd calendar time, such as daily',
        );
        $this->ensureMatches(
            'backups.database.accessory',
            $this->mysqlAccessory,
            '/^[A-Za-z0-9][A-Za-z0-9_.-]*$/D',
            'a Kamal accessory name',
        );

        foreach (['volumes' => $this->volumes, 'excluded_volumes' => $this->excludedVolumes] as $key => $volumes) {
            foreach ($volumes as $volume) {
                $this->ensureMatches(
                    "backups.files.{$key}",
                    $volume,
                    '/^[A-Za-z0-9][A-Za-z0-9_.-]*$/D',
                    'a list of Docker volume names',
                );
            }
        }

        if ($this->publicKey !== null) {
            $this->ensureMatches(
                'backups.public_key',
                $this->publicKey,
                '/^age1[0-9a-z]+$/D',
                'an age public key, which starts with age1',
            );
        }

        foreach ($this->alertRecipients as $email) {
            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                throw InvalidProjectSettingsException::invalid('backups.alerts', 'a list of email addresses');
            }
        }
    }

    /**
     * The server keeps this many backups and deletes older
     * ones, so zero would delete the one it just made.
     */
    private function ensureKeepOnServerIsPositive(): void
    {
        if ($this->keepOnServer < 1) {
            throw InvalidProjectSettingsException::invalid('backups.keep_on_server', 'at least 1');
        }
    }

    /**
     * Destinations share settings on the server by a name made
     * of their own, so eu-west and eu_west would end up
     * as one destination and one never gets backups.
     */
    private function ensureDestinationNamesAreDistinct(): void
    {
        $variableNames = $this->destinations->map(fn (BackupDestination $destination) => $destination->variableName());

        if ($variableNames->unique()->count() !== $variableNames->count()) {
            throw InvalidProjectSettingsException::invalid(
                'backups.destinations',
                'names that differ by more than dashes, underscores and capitals',
            );
        }
    }

    private function ensureMatches(string $key, string $value, string $pattern, string $expected): void
    {
        if (preg_match($pattern, $value) !== 1) {
            throw InvalidProjectSettingsException::invalid($key, $expected);
        }
    }
}
