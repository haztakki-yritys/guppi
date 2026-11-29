<?php

declare(strict_types=1);

namespace App\Commands;

use App\Console\GuppiCommand;
use App\Contracts\ReportedToUser;
use App\Data\Environment;
use App\Files\SettingsFile;
use App\Services\BucketConnectionService;
use App\Services\ServerBackupService;
use App\Settings\BackupRetention;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Support\Facades\App;

use function Laravel\Prompts\error;
use function Laravel\Prompts\info;
use function Laravel\Prompts\select;
use function Laravel\Prompts\spin;
use function Laravel\Prompts\warning;

#[Signature('backup:install')]
#[Description('Install or update the backup script, its settings and its timers on the server.')]
class BackupInstallCommand extends GuppiCommand
{
    public function handle(BucketConnectionService $storages): int
    {
        $this->askForBackupsEnvironment();

        $backups = App::make(ServerBackupService::class);

        if (! $this->keepLockLimitsInStep($backups, $storages)) {
            error(
                'Nothing was installed, because new backups would be locked for longer than a bucket allows. Fix the problem above and run this again.',
            );

            return self::FAILURE;
        }

        spin(fn () => $backups->install(), 'Installing backups on the server…');

        info('Backups are installed and scheduled. Run guppi backup:run to take one now.');

        return self::SUCCESS;
    }

    /**
     * Retention edited by hand, or by a teammate, would otherwise
     * lock new backups for longer than the upload key may, and
     * every upload would be refused until someone noticed.
     */
    private function keepLockLimitsInStep(ServerBackupService $backups, BucketConnectionService $storages): bool
    {
        $updated = true;

        $retention = $this->project()->backups()->retention;

        $lockLimit = $this->longerOf($retention, spin(
            fn () => $backups->retentionOnServer(),
            'Reading the server’s retention…',
        ));

        foreach ($this->project()->backups()->configuredDestinations() as $destination) {
            try {
                spin(fn () => $storages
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
