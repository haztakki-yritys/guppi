<?php

declare(strict_types=1);

namespace App\Commands;

use App\Concerns\ChoosesBackupContent;
use App\Concerns\ChoosesBackupDestination;
use App\Console\GuppiCommand;
use App\Data\StoredBackup;
use App\Data\VolumeArchive;
use App\Enums\BackupContent;
use App\Services\BackupCheckService;
use App\Services\BucketService;
use App\Services\ServerBackupService;
use App\Services\VolumeRestoreService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

use function Laravel\Prompts\error;
use function Laravel\Prompts\info;
use function Laravel\Prompts\spin;
use function Laravel\Prompts\table;

#[Signature('backup:verify {what? : What to check, such as database or files} {--destination= : The destination to test} {--backup= : The backup file to test, the latest when left out}')]
#[Description('Prove a backup works, by restoring it into a throwaway MySQL or reading files to the end.')]
class BackupVerifyCommand extends GuppiCommand
{
    use ChoosesBackupContent;
    use ChoosesBackupDestination;

    public function handle(
        BackupCheckService $backupCheck,
        ServerBackupService $serverBackups,
        VolumeRestoreService $filesRestore,
    ): int {
        $content = $this->chooseBackupContent('Check the database or the files?');

        $storage = $this->chooseStorage();

        if ($content === BackupContent::Files) {
            return $this->verifyFiles($filesRestore, $storage);
        }

        $backups = $this->project()->backups();

        $image = $serverBackups->deployment()->configuration->accessoryImage($backups->mysqlAccessory) ?? 'mysql:9.7';

        $backup = $this->latestOrNamed($storage, BackupContent::Database);

        $result = spin(fn () => $backupCheck->check(
            $storage,
            $backup,
            $image,
            $backups->verifyTables,
        ), "Restoring {$backup->fileName()} into a throwaway MySQL…");

        $missingTables = array_keys(array_filter($result['rows'], fn (?int $rows) => $rows === null));

        if ($result['rows'] !== []) {
            table(
                headers: ['Table', 'Rows'],
                rows: array_map(
                    fn (string $table, ?int $rows) => [$table, $rows === null ? '<fg=red>Missing</>' : (string) $rows],
                    array_keys($result['rows']),
                    $result['rows'],
                ),
            );
        }

        if ($result['tables'] === 0 || $missingTables !== []) {
            error("{$backup->fileName()} restored, but it is missing tables.");

            return self::FAILURE;
        }

        info("{$backup->fileName()} restored with {$result['tables']} tables.");

        return self::SUCCESS;
    }

    private function verifyFiles(VolumeRestoreService $restore, BucketService $storage): int
    {
        $backup = $this->latestOrNamed($storage, BackupContent::Files);

        $archive = spin(fn () => $restore->usingDownloadedBackup(
            $storage,
            $backup,
            fn (VolumeArchive $archive) => $archive,
        ), "Reading {$backup->fileName()} to its end…");

        $volumes = implode(', ', array_map(fn (string $volume) => "“{$volume}”", $archive->volumes()));

        if ($archive->volumes() === []) {
            error("{$backup->fileName()} is whole, but it holds no volumes.");

            return self::FAILURE;
        }

        info("{$backup->fileName()} is whole and holds {$archive->fileCount()} files from {$volumes}.");

        return self::SUCCESS;
    }

    private function latestOrNamed(BucketService $storage, BackupContent $content): StoredBackup
    {
        $backups = $this->backupsOf($storage, $content);

        return $this->namedBackup($backups, $storage, $content) ?? $backups->first();
    }
}
