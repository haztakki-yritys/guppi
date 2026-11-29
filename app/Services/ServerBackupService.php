<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\BackupStatus;
use App\Data\Deployment;
use App\Data\Project;
use App\Enums\BackupContent;
use App\Exceptions\BackupException;
use App\Settings\BackupDestination;
use App\Settings\BackupRetention;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Fluent;

readonly class ServerBackupService
{
    public function __construct(
        private Project $project,
        private SecretService $secrets,
        private DeploymentService $deployments,
        private ScriptService $scripts,
    ) {}

    public function install(): void
    {
        $deployment = $this->deployment();

        $server = $deployment->server;

        $environmentFile = $this->scripts->environmentFile($this->settings($deployment));

        $server->upload($environmentFile, '/etc/guppi/backup.env', '0600');

        $server->upload($this->scripts->file('backup.sh'), '/usr/local/bin/guppi-backup', '0755');

        foreach ($this->scheduled() as $content) {
            $server->upload(
                $this->scripts->template('backup.service', ['backed_up' => $content->value]),
                $content->serviceFile(),
                '0644',
            );

            $server->upload(
                $this->scripts->template('backup.timer', [
                    'backed_up' => $content->value,
                    'schedule' => $content->schedule($this->project->backups()),
                ]),
                $content->timerFile(),
                '0644',
            );
        }

        $server->output($server->withPrivileges(['systemctl', 'daemon-reload']));

        foreach ($this->scheduled() as $content) {
            $server->output($server->withPrivileges(['systemctl', 'enable', '--now', $content->timerName()]));
        }

        $this->removeUnscheduledTimers($server);
    }

    /**
     * The retention the server uploads with now, so the upload key's lock limit
     * can cover both it and the retention about to be installed. Grep exits
     * with 1 or 2 when backups were never installed, and anything else
     * means the server couldn't be asked, which must not be guessed.
     */
    public function retentionOnServer(): ?BackupRetention
    {
        $server = $this->deployment()->server;

        $result = $server->run($server->withPrivileges(['grep', '^BACKUP_KEEP_', '/etc/guppi/backup.env']));

        if (! in_array($result->exitCode(), [0, 1, 2], true)) {
            throw BackupException::retentionUnreadable(trim($result->errorOutput()));
        }

        preg_match_all("/^BACKUP_KEEP_(HOURLY|DAILY|MONTHLY)_DAYS='?(\d+)'?$/m", $result->output(), $matches);

        $days = array_combine(array_map(strtolower(...), $matches[1]), array_map(intval(...), $matches[2]));

        if (! $result->successful() || count($days) !== 3) {
            return null;
        }

        return BackupRetention::fromSettings($days);
    }

    /**
     * @param  Closure(string): void  $writeOutput
     */
    public function run(BackupContent $content, Closure $writeOutput): int
    {
        $server = $this->deployment()->server;

        $result = $server->runWithoutTimeout($server->withPrivileges([
            'systemctl',
            'start',
            '--wait',
            $content->serviceName(),
        ]));

        if ($result->failed()) {
            $writeOutput(
                $server->run($server->withPrivileges([
                    'journalctl',
                    '--unit',
                    $content->serviceName(),
                    '--lines',
                    '30',
                    '--no-pager',
                ]))->output(),
            );
        }

        return $result->exitCode();
    }

    /**
     * @return Collection<string, BackupStatus>
     */
    public function statuses(): Collection
    {
        $server = $this->deployment()->server;

        return Collection::make(BackupContent::cases())
            ->mapWithKeys(fn (BackupContent $content) => [
                $content->value => $server->output([
                    'sh',
                    '-c',
                    'if [ -f "$1" ]; then cat "$1"; fi',
                    'status',
                    $content->statusFile(),
                ]),
            ])
            ->filter(fn (string $output) => trim($output) !== '')
            ->map(fn (string $output, string $name) => BackupStatus::fromStatusFile(
                BackupContent::from($name),
                new Fluent(json_decode($output, true, flags: JSON_THROW_ON_ERROR)),
            ));
    }

    public function deployment(): Deployment
    {
        return $this->deployments->for($this->project->environment($this->project->backups()->environmentName()));
    }

    /**
     * A backup that is no longer scheduled, such
     * as files once its volumes are removed,
     * would otherwise keep firing and leave
     * an old status that never updates.
     */
    private function removeUnscheduledTimers(SshService $server): void
    {
        $unscheduled = array_values(array_filter(
            BackupContent::cases(),
            fn (BackupContent $content) => ! in_array($content, $this->scheduled(), true),
        ));

        foreach ($unscheduled as $content) {
            $server->run($server->withPrivileges(['systemctl', 'disable', '--now', $content->timerName()]));

            $server->run($server->withPrivileges([
                'rm',
                '-f',
                $content->timerFile(),
                $content->serviceFile(),
                $content->statusFile(),
            ]));
        }

        if ($unscheduled !== []) {
            $server->run($server->withPrivileges(['systemctl', 'daemon-reload']));
        }
    }

    /**
     * @return list<BackupContent>
     */
    private function scheduled(): array
    {
        return BackupContent::setUpIn($this->project->backups());
    }

    /**
     * @return array<string, string>
     */
    private function settings(Deployment $deployment): array
    {
        $backups = $this->project->backups();

        $destinations = $backups->configuredDestinations();

        return [
            'BACKUP_NAME' => $deployment->configuration->service,
            'BACKUP_LOCAL_DIR' => '/var/backups/guppi',
            'BACKUP_KEEP_ON_SERVER' => (string) $backups->keepOnServer,
            'BACKUP_MINIMUM_FREE_MEGABYTES' => (string) $this->minimumFreeMegabytes(),
            'BACKUP_KEEP_HOURLY_DAYS' => (string) $backups->retention->hourlyDays,
            'BACKUP_KEEP_DAILY_DAYS' => (string) $backups->retention->dailyDays,
            'BACKUP_KEEP_MONTHLY_DAYS' => (string) $backups->retention->monthlyDays,
            'MYSQL_CONTAINER' => $deployment->configuration->accessoryContainer($backups->mysqlAccessory),
            'BACKUP_VOLUMES' => implode(' ', $backups->volumes),
            'BACKUP_PUBLIC_KEY' => $backups->publicKey(),
            'BACKUP_DESTINATIONS' => $destinations->map(
                fn (BackupDestination $destination) => $destination->rcloneRemoteName(),
            )->implode(' '),
            ...$destinations->flatMap($this->destinationSettings(...))->all(),
            ...$this->alertSettings(),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function destinationSettings(BackupDestination $destination): array
    {
        $remote = $destination->rcloneRemoteName();

        return [
            "BACKUP_{$remote}_BUCKET" => $destination->bucket,
            "RCLONE_CONFIG_{$remote}_TYPE" => 's3',
            "RCLONE_CONFIG_{$remote}_PROVIDER" => $destination->isHetzner() ? 'Hetzner' : 'Other',
            "RCLONE_CONFIG_{$remote}_FORCE_PATH_STYLE" => $destination->pathStyle ? 'true' : 'false',
            "RCLONE_CONFIG_{$remote}_ENDPOINT" => $destination->endpoint,
            "RCLONE_CONFIG_{$remote}_REGION" => $destination->region,
            "RCLONE_CONFIG_{$remote}_ACCESS_KEY_ID" => $this->secrets->get($destination->uploadAccessKeySecretName()),
            "RCLONE_CONFIG_{$remote}_SECRET_ACCESS_KEY" => $this->secrets->get(
                $destination->uploadSecretKeySecretName(),
            ),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function alertSettings(): array
    {
        $recipients = $this->project->backups()->alertRecipients;

        if ($recipients === []) {
            return $this->heartbeatSettings();
        }

        return [
            ...$this->heartbeatSettings(),
            'ALERT_RECIPIENTS' => implode(' ', $recipients),
            'ALERT_FROM' => $this->secrets->get('ALERT_FROM'),
            'ALERT_SMTP_URL' => $this->secrets->get('ALERT_SMTP_URL'),
            'ALERT_SMTP_USERNAME' => $this->secrets->get('ALERT_SMTP_USERNAME'),
            'ALERT_SMTP_PASSWORD' => $this->secrets->get('ALERT_SMTP_PASSWORD'),
        ];
    }

    /**
     * The database and files backups ping their own checks, so hourly
     * database backups can't hide files backups that stopped.
     *
     * @return array<string, string>
     */
    private function heartbeatSettings(): array
    {
        return [
            'HEARTBEAT_URL_DATABASE' => $this->secrets->find('BACKUP_HEARTBEAT_URL') ?? '',
            'HEARTBEAT_URL_FILES' => $this->secrets->find('BACKUP_FILES_HEARTBEAT_URL') ?? '',
        ];
    }

    private function minimumFreeMegabytes(): int
    {
        return 2048;
    }
}
