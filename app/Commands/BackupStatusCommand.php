<?php

declare(strict_types=1);

namespace App\Commands;

use App\Console\GuppiCommand;
use App\Data\BackupStatus;
use App\Data\ServerTimer;
use App\Enums\BackupContent;
use App\Enums\BackupResult;
use App\Files\DeployFileVolumes;
use App\Services\DateFormatService;
use App\Services\ServerBackupService;
use App\Services\TimerService;
use App\Support\FileSize;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Support\Collection;

use function Laravel\Prompts\spin;
use function Laravel\Prompts\table;
use function Laravel\Prompts\warning;

#[Signature('backup:status')]
#[Description('Show how the latest backups went and when the next ones run.')]
class BackupStatusCommand extends GuppiCommand
{
    public function handle(
        DateFormatService $dateFormatService,
        ServerBackupService $serverBackupService,
        TimerService $timerService,
    ): int {
        [$statuses, $serverTimers] = spin(fn () => [
            $serverBackupService->statuses(),
            $timerService->for($serverBackupService->deployment()->server)->keyBy(fn (ServerTimer $timer) => $timer->unit),
        ], 'Checking the backups…');

        if ($statuses->isEmpty()) {
            warning('No backups have run yet.');

            return self::FAILURE;
        }

        table(
            headers: ['Backup', 'Result', 'Finished', 'Size', 'Next run'],
            rows: $statuses
                ->map(fn (BackupStatus $status) => [
                    $status->content->label(),
                    $this->resultLabel($status, $serverTimers),
                    $dateFormatService->relativeWithExact($status->finishedAt),
                    FileSize::forHumans($status->sizeInBytes),
                    $this->nextRunLabel($serverTimers, $status->content, $dateFormatService),
                ])
                ->values()
                ->all(),
        );

        $this->warnAboutVolumesNotBackedUp();

        $healthy = $statuses->every(fn (BackupStatus $status) => $this->isHealthy($status, $serverTimers));

        return $healthy ? self::SUCCESS : self::FAILURE;
    }

    private function warnAboutVolumesNotBackedUp(): void
    {
        $backups = $this->project()->backups();

        $mounted = new DeployFileVolumes($this->project())->for(
            $this->project()->environment($backups->environmentName()),
        );

        foreach (array_diff($mounted ?? [], $backups->volumes, $backups->excludedVolumes) as $volume) {
            warning("“{$volume}” isn’t backed up. Run guppi backup:install to choose whether the files backup includes it.");
        }
    }

    /**
     * @param  Collection<string, ServerTimer>  $timers
     */
    private function isHealthy(BackupStatus $status, Collection $timers): bool
    {
        $timer = $timers->get($status->content->timerName());

        return $status->succeeded() && $timer?->nextRunAt !== null && ! $this->lastRunDidNotFinish($status, $timer);
    }

    /**
     * A run that started after the last result was written, has had longer than any
     * backup takes, and still hasn't written its own, stopped without reporting.
     */
    private function lastRunDidNotFinish(BackupStatus $status, ?ServerTimer $timer): bool
    {
        if ($timer?->lastRunAt === null) {
            return false;
        }

        $startedAfterTheLastResult = $timer->lastRunAt->isAfter($status->startedAt ?? $status->finishedAt);

        return $startedAfterTheLastResult && $timer->lastRunAt->addHours($this->longestRunInHours())->isPast();
    }

    private function longestRunInHours(): int
    {
        return 4;
    }

    /**
     * @param  Collection<string, ServerTimer>  $timers
     */
    private function nextRunLabel(Collection $timers, BackupContent $content, DateFormatService $dateFormatService): string
    {
        $nextRunAt = $timers->get($content->timerName())?->nextRunAt;

        return $nextRunAt ? $dateFormatService->exact($nextRunAt) : 'Not scheduled';
    }

    /**
     * @param  Collection<string, ServerTimer>  $timers
     */
    private function resultLabel(BackupStatus $status, Collection $timers): string
    {
        if ($this->lastRunDidNotFinish($status, $timers->get($status->content->timerName()))) {
            return '<fg=red>The last run did not finish</>';
        }

        return match ($status->result) {
            BackupResult::Succeeded => '<fg=green>Succeeded</>',
            BackupResult::Partial => '<fg=yellow>Not uploaded to ' . implode(', ', $status->failedDestinations) . '</>',
            BackupResult::Failed => '<fg=red>Failed</>',
        };
    }
}
