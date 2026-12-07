<?php

declare(strict_types=1);

namespace App\Commands;

use App\Console\GuppiCommand;
use App\Contracts\ReportedToUser;
use App\Data\BackupStatus;
use App\Data\Environment;
use App\Enums\BackupContent;
use App\Files\DeployFileVolumes;
use App\Files\SettingsFile;
use App\Services\BucketConnectionService;
use App\Services\ServerBackupService;
use App\Settings\BackupRetention;
use App\Support\SystemdCalendar;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Support\Facades\App;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\error;
use function Laravel\Prompts\info;
use function Laravel\Prompts\multiselect;
use function Laravel\Prompts\select;
use function Laravel\Prompts\spin;
use function Laravel\Prompts\warning;

#[Signature('backup:install')]
#[Description('Install or update the backup script, its settings and its timers on the server.')]
class BackupInstallCommand extends GuppiCommand
{
    public function handle(BucketConnectionService $bucketConnectionService): int
    {
        $this->askForBackupsEnvironment();

        $this->offerVolumes();

        $serverBackupService = App::make(ServerBackupService::class);

        $this->warnAboutReboots($serverBackupService);

        if (! $this->keepLockLimitsInStep($bucketConnectionService, $serverBackupService)) {
            error(
                'Nothing was installed, because new backups would be locked for longer than a bucket allows. Fix the problem above and run this again.',
            );

            return self::FAILURE;
        }

        spin(fn () => $serverBackupService->install(), 'Installing backups on the server…');

        info('Backups are installed and scheduled. Run guppi backup:run to take one now.');

        return self::SUCCESS;
    }

    /**
     * Retention edited by hand, or by a teammate, would otherwise
     * lock new backups for longer than the upload key may, and
     * every upload would be refused until someone noticed.
     */
    private function keepLockLimitsInStep(
        BucketConnectionService $bucketConnectionService,
        ServerBackupService $serverBackupService,
    ): bool {
        $updated = true;

        $retention = $this->project()->backups()->retention;

        $lockLimit = $this->longerOf($retention, spin(
            fn () => $serverBackupService->retentionOnServer(),
            'Reading the server’s retention…',
        ));

        foreach ($this->project()->backups()->configuredDestinations() as $destination) {
            try {
                spin(fn () => $bucketConnectionService
                    ->asAdmin($destination)
                    ->limitLockLength($lockLimit), "Updating the lock limit for “{$destination->name}”…");
            } catch (ReportedToUser $problem) {
                warning("Could not update the lock limit for “{$destination->name}”. {$problem->getMessage()}");

                $updated = false;
            }
        }

        return $updated;
    }

    private function longerOf(BackupRetention $retention, ?BackupRetention $installed): BackupRetention
    {
        return $installed === null ? $retention : $retention->orLonger($installed);
    }

    /**
     * Volumes left out on purpose are remembered, so they
     * aren’t ticked again or warned about forever.
     */
    private function offerVolumes(): void
    {
        $backups = $this->project()->backups();

        $environment = $this->project()->environment($backups->environmentName());

        $mounted = new DeployFileVolumes($this->project())->for($environment);

        if ($mounted === null) {
            return;
        }

        $missing = array_values(array_diff($mounted, $backups->volumes, $backups->excludedVolumes));

        if ($missing === []) {
            return;
        }

        if (! $this->input->isInteractive()) {
            foreach ($missing as $volume) {
                warning(
                    "“{$volume}” isn’t backed up. Add it to backups.files.volumes in guppi.yml to back it up, or to backups.files.excluded_volumes to leave it out.",
                );
            }

            return;
        }

        $chosen = multiselect(
            'Which volumes should the files backup include?',
            array_values(array_unique([...$backups->volumes, ...$missing, ...array_intersect($backups->excludedVolumes, $mounted)])),
            default: [...$backups->volumes, ...$missing],
            hint: "The volumes “{$environment->name}” mounts in its deploy file.",
        );

        if ($chosen === [] && $backups->volumes !== [] && ! confirm('Stop backing up files?', default: false)) {
            return;
        }

        $leftOut = array_values(array_diff(array_unique([...$backups->excludedVolumes, ...$mounted]), $chosen));

        new SettingsFile($this->project())->update(function (array $settings) use ($chosen, $leftOut) {
            $settings['backups']['files']['volumes'] = array_values($chosen);

            if ($leftOut === []) {
                unset($settings['backups']['files']['excluded_volumes']);
            } else {
                $settings['backups']['files']['excluded_volumes'] = $leftOut;
            }

            return $settings;
        });
    }

    /**
     * Unattended upgrades restart the server at its reboot time when an update
     * needs it, which would stop a backup that is still running part way.
     */
    private function warnAboutReboots(ServerBackupService $serverBackupService): void
    {
        $backups = $this->project()->backups();

        $rebootTime = $this->project()->server()->rebootTime;

        [$hour, $minute] = array_map(intval(...), explode(':', $rebootTime));

        $durations = null;

        foreach (BackupContent::setUpIn($backups) as $content) {
            $runs = SystemdCalendar::minutesOfDayInUtc($content->schedule($backups)) ?? [];

            if ($runs === []) {
                continue;
            }

            $durations ??= $this->durationsInMinutes($serverBackupService);

            $clashes = array_filter(
                $runs,
                fn (int $run) => SystemdCalendar::minutesUntil($run, $hour * 60 + $minute) <= max(60, $durations[$content->value] ?? 0),
            );

            if ($clashes !== []) {
                warning(
                    "The {$content->value} backup could still be running when the server restarts for updates at {$rebootTime} UTC, which would stop it part way. Change backups.{$content->value}.schedule or server.reboot_time in guppi.yml.",
                );
            }
        }
    }

    /**
     * How long each kind of backup took last time, when the server knows.
     *
     * @return array<string, int>
     */
    private function durationsInMinutes(ServerBackupService $serverBackupService): array
    {
        return spin(fn () => $serverBackupService->statuses(), 'Reading how long backups take…')
            ->filter(fn (BackupStatus $status) => $status->startedAt !== null)
            ->map(fn (BackupStatus $status) => (int) ceil($status->startedAt->diffInMinutes($status->finishedAt)))
            ->all();
    }

    private function askForBackupsEnvironment(): void
    {
        if (
            ($this->project()->settings()['backups']['environment'] ?? null) !== null
            || ! $this->input->isInteractive()
        ) {
            return;
        }

        $protected = $this
            ->project()
            ->environments()
            ->first(fn (Environment $environment) => $environment->isProtected());

        $name = select(
            'Which environment’s database and files should be backed up?',
            $this->project()->environments()->keys()->all(),
            default: $protected?->name ?? $this->project()->defaultEnvironment()?->name,
        );

        new SettingsFile($this->project())->update(function (array $settings) use ($name) {
            $settings['backups']['environment'] = $name;

            return $settings;
        });
    }
}
