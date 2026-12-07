<?php

declare(strict_types=1);

namespace App\Commands;

use App\Concerns\ChoosesBackupDestination;
use App\Console\GuppiCommand;
use App\Data\StoredBackup;
use App\Enums\BackupContent;
use App\Exceptions\BackupException;
use App\Services\DateFormatService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

use function Laravel\Prompts\info;
use function Laravel\Prompts\spin;
use function Laravel\Prompts\table;

#[Signature('backup:list {what? : Only list these backups, such as database or files} {--destination= : The destination to list} {--limit=20 : How many backups to show}')]
#[Description('List the backups stored in a destination.')]
class BackupListCommand extends GuppiCommand
{
    use ChoosesBackupDestination;

    public function handle(DateFormatService $dateFormatService): int
    {
        $bucketService = $this->chooseStorage();

        $backups = spin(fn () => $bucketService->backups(), "Listing “{$bucketService->destination->name}”…")
            ->when($this->onlyOne(), fn ($backups, BackupContent $content) => $backups->filter(
                fn (StoredBackup $backup) => $backup->holds($content),
            ))
            ->take((int) $this->option('limit'));

        if ($backups->isEmpty()) {
            info("“{$bucketService->destination->name}” has no backups yet.");

            return self::SUCCESS;
        }

        table(
            headers: ['Backup', 'Kept as', 'Size', 'Stored'],
            rows: $backups
                ->map(fn (StoredBackup $backup) => [
                    $backup->fileName(),
                    $backup->keptAs(),
                    $backup->sizeForHumans(),
                    $dateFormatService->relativeWithExact($backup->storedAt),
                ])
                ->values()
                ->all(),
        );

        return self::SUCCESS;
    }

    private function onlyOne(): ?BackupContent
    {
        $named = $this->argument('what');

        if ($named === null) {
            return null;
        }

        return BackupContent::tryFrom((string) $named) ?? throw BackupException::unknownBackupContent((string) $named);
    }
}
