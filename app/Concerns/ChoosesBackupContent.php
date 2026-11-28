<?php

declare(strict_types=1);

namespace App\Concerns;

use App\Data\StoredBackup;
use App\Enums\BackupContent;
use App\Exceptions\BackupException;
use App\Services\BucketService;
use App\Services\DateFormatService;
use Illuminate\Support\Collection;

use function Laravel\Prompts\select;
use function Laravel\Prompts\spin;

trait ChoosesBackupContent
{
    protected function chooseBackupContent(string $question): BackupContent
    {
        $named = $this->argument('what');

        if ($named !== null) {
            return BackupContent::tryFrom((string) $named) ?? throw BackupException::unknownBackupContent((string) $named);
        }

        $setUp = BackupContent::setUpIn($this->project()->backups());

        if (count($setUp) === 1 || ! $this->input->isInteractive()) {
            return $setUp[0];
        }

        return BackupContent::from((string) select($question, array_combine(
            array_map(fn (BackupContent $content) => $content->value, $setUp),
            array_map(fn (BackupContent $content) => $content->label(), $setUp),
        )));
    }

    /**
     * @return Collection<int, StoredBackup>
     */
    protected function backupsOf(BucketService $storage, BackupContent $content): Collection
    {
        $backups = spin(fn () => $storage
            ->backups()
            ->filter(fn (StoredBackup $backup) => $backup->holds($content))
            ->unique(fn (StoredBackup $backup) => $backup->fileName())
            ->values(), "Listing “{$storage->destination->name}”…");

        if ($backups->isEmpty()) {
            throw BackupException::noBackups($storage->destination->name, $content->value);
        }

        return $backups;
    }

    /**
     * @param  Collection<int, StoredBackup>  $backups
     */
    protected function namedBackup(Collection $backups, BucketService $storage, BackupContent $content): ?StoredBackup
    {
        if (! $this->option('backup')) {
            return null;
        }

        return
            $backups->first(
                fn (StoredBackup $backup) => $backup->fileName() === $this->option('backup'),
            ) ?? throw BackupException::backupNotFound(
                $this->option('backup'),
                $storage->destination->name,
                $content->value,
            );
    }

    /**
     * @param  Collection<int, StoredBackup>  $backups
     */
    protected function pickBackup(Collection $backups, DateFormatService $dates): StoredBackup
    {
        $key = select(
            label: 'Which backup?',
            options: $backups
                ->take(30)
                ->mapWithKeys(fn (StoredBackup $backup) => [
                    $backup->key => "{$backup->fileName()}, {$backup->sizeForHumans()}, {$dates->relativeWithExact($backup->storedAt)}",
                ])
                ->all(),
        );

        return $backups->firstWhere('key', $key);
    }
}
