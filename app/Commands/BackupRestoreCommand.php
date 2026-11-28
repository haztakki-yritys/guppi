<?php

declare(strict_types=1);

namespace App\Commands;

use App\Concerns\ChoosesBackupContent;
use App\Concerns\ChoosesBackupDestination;
use App\Console\EnvironmentCommand;
use App\Data\StoredBackup;
use App\Data\VolumeArchive;
use App\Enums\BackupContent;
use App\Exceptions\BackupException;
use App\Exceptions\ConfirmationRequiredException;
use App\Services\BucketService;
use App\Services\DatabaseRestoreService;
use App\Services\DateFormatService;
use App\Services\VolumeRestoreService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\info;
use function Laravel\Prompts\note;
use function Laravel\Prompts\spin;

#[Signature('backup:restore {what? : What to restore, such as database or files} {--destination= : The destination to restore from} {--backup= : The backup file to restore, the latest when left out} {--volume=* : For files, the volumes to restore, every one in the backup when left out} {--into-volume= : For files, the volume to restore into when its name differs} {--into-protected : Allow restoring into a protected environment} {--force : Skip the confirmation for protected environments}')]
#[Description('Restore a database or files backup into an environment.')]
class BackupRestoreCommand extends EnvironmentCommand
{
    use ChoosesBackupContent;
    use ChoosesBackupDestination;

    public function handle(
        DatabaseRestoreService $databaseRestore,
        VolumeRestoreService $filesRestore,
        DateFormatService $dates,
    ): int {
        $environment = $this->environment();

        if ($environment->isProtected() && ! $this->option('into-protected')) {
            throw BackupException::intoProductionWithoutPermission($environment->name);
        }

        $content = $this->chooseBackupContent('Restore the database or the files?');

        $storage = $this->chooseStorage();

        $backup = $this->chooseBackup($storage, $content, $dates);

        return $content === BackupContent::Database
            ? $this->restoreDatabase($databaseRestore, $storage, $backup)
            : $this->restoreFiles($filesRestore, $storage, $backup);
    }

    private function restoreDatabase(DatabaseRestoreService $restore, BucketService $storage, StoredBackup $backup): int
    {
        $environment = $this->environment();

        $this->ensureEnvironmentChangeIsConfirmed("replace its database with {$backup->fileName()}");

        if (! $this->restoreIsConfirmed("Replace the database of “{$environment->name}” with {$backup->fileName()}?")) {
            return self::FAILURE;
        }

        $copy = spin(fn () => $restore->restoreInto(
            $environment,
            $storage,
            $backup,
        ), "Restoring {$backup->fileName()}…");

        info("“{$environment->name}” now has the data from {$backup->fileName()}.");

        note("The database as it was before is kept on the server at {$copy}.");

        return self::SUCCESS;
    }

    private function restoreFiles(VolumeRestoreService $restore, BucketService $storage, StoredBackup $backup): int
    {
        return $restore->usingDownloadedBackup($storage, $backup, fn (
            VolumeArchive $archive,
            string $compressed,
        ) => $this->restoreFilesFrom($restore, $backup, $archive, $compressed));
    }

    private function restoreFilesFrom(
        VolumeRestoreService $restore,
        StoredBackup $backup,
        VolumeArchive $archive,
        string $compressed,
    ): int {
        $environment = $this->environment();

        $targets = $this->volumeTargets($restore, $archive);

        $names = implode(', ', array_map(fn (string $target) => "“{$target}”", $targets));

        $this->ensureEnvironmentChangeIsConfirmed("replace the files in {$names} with {$backup->fileName()}");

        if (! $this->restoreIsConfirmed(
            "Replace the files in {$names} on “{$environment->name}” with {$backup->fileName()}?",
        )) {
            return self::FAILURE;
        }

        $copies = $restore->restoreInto($environment, $archive, $compressed, $targets, $this->outputWriter());

        $verb = count($targets) === 1 ? 'holds' : 'hold';

        info("{$names} now {$verb} the files from {$backup->fileName()}.");

        foreach ($copies as $volume => $copy) {
            note("The files in “{$volume}” as they were before are kept on the server at {$copy}.");
        }

        return self::SUCCESS;
    }

    /**
     * @return array<string, string>
     */
    private function volumeTargets(VolumeRestoreService $restore, VolumeArchive $archive): array
    {
        $volumes = $this->option('volume') ?: $this->configuredVolumesIn($archive);

        if ($this->option('into-volume') !== null) {
            if (count($volumes) !== 1) {
                throw BackupException::intoVolumeNeedsOneVolume();
            }

            $this->ensureIntoVolumeIsAllowed($this->option('into-volume'));

            return [$volumes[0] => $this->option('into-volume')];
        }

        $targets = [];

        foreach ($volumes as $volume) {
            $targets[$volume] = $restore->targetVolumeFor(
                $this->environment(),
                $volume,
            ) ?? throw BackupException::targetVolumeUnknown($volume, $this->environment()->name);
        }

        return $targets;
    }

    /**
     * A volume named by hand may be one the backups environment uses, and
     * stopping this environment's app would not stop the app using it.
     */
    private function ensureIntoVolumeIsAllowed(string $volume): void
    {
        $backups = $this->project()->backups();

        $belongsToBackupsEnvironment =
            in_array($volume, $backups->volumes, true) && $this->environment()->name !== $backups->environmentName();

        if ($belongsToBackupsEnvironment) {
            throw BackupException::volumeBelongsToAnotherEnvironment($volume, $backups->environmentName());
        }
    }

    /**
     * @return list<string>
     */
    private function configuredVolumesIn(VolumeArchive $archive): array
    {
        $configured = $this->project()->backups()->volumes;

        $volumes = array_values(array_intersect($archive->volumes(), $configured));

        return $volumes === [] ? $archive->volumes() : $volumes;
    }

    private function restoreIsConfirmed(string $question): bool
    {
        if ($this->environment()->isProtected() || $this->option('force')) {
            return true;
        }

        if (! $this->input->isInteractive()) {
            throw ConfirmationRequiredException::forAnswer('--force');
        }

        return confirm($question, default: false);
    }

    private function chooseBackup(
        BucketService $storage,
        BackupContent $content,
        DateFormatService $dates,
    ): StoredBackup {
        $backups = $this->backupsOf($storage, $content);

        $named = $this->namedBackup($backups, $storage, $content);

        if ($named !== null) {
            return $named;
        }

        if (! $this->input->isInteractive()) {
            $this->ensureProtectedRestoreNamesItsBackup();

            return $backups->first();
        }

        return $this->pickBackup($backups, $dates);
    }

    /**
     * Anyone with the server's upload key can add a backup that looks
     * real, so the newest one is never picked for production unseen.
     */
    private function ensureProtectedRestoreNamesItsBackup(): void
    {
        if ($this->environment()->isProtected()) {
            throw BackupException::protectedRestoreNeedsBackup($this->environment()->name);
        }
    }
}
