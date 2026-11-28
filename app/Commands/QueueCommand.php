<?php

declare(strict_types=1);

namespace App\Commands;

use App\Attributes\LaravelOnly;
use App\Console\EnvironmentCommand;
use App\Data\FailedJob;
use App\Data\QueueSize;
use App\Services\DateFormatService;
use App\Services\QueueService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

use function Laravel\Prompts\info;
use function Laravel\Prompts\spin;
use function Laravel\Prompts\table;
use function Laravel\Prompts\warning;

#[LaravelOnly]
#[Signature('queue')]
#[Description('Show the queues and recent failed jobs of an environment.')]
class QueueCommand extends EnvironmentCommand
{
    public function handle(QueueService $queues, DateFormatService $dates): int
    {
        [$sizes, $failedJobs] = spin(fn () => [
            $queues->sizes($this->environment()),
            $queues->failedJobs($this->environment()),
        ], 'Checking the queues…');

        $this->showSizes($sizes, $dates);

        $this->showFailedJobs($failedJobs, $dates);

        return self::SUCCESS;
    }

    /**
     * @param  Collection<int, QueueSize>  $sizes
     */
    private function showSizes(Collection $sizes, DateFormatService $dates): void
    {
        table(
            headers: ['Queue', 'Waiting', 'Delayed', 'Running', 'Oldest waiting'],
            rows: $sizes
                ->map(fn (QueueSize $size) => [
                    $size->queue,
                    $size->pending,
                    $size->delayed,
                    $size->reserved,
                    $size->oldestPendingAt ? $dates->relative($size->oldestPendingAt) : 'None',
                ])
                ->all(),
        );
    }

    /**
     * @param  Collection<int, FailedJob>  $failedJobs
     */
    private function showFailedJobs(Collection $failedJobs, DateFormatService $dates): void
    {
        if ($failedJobs->isEmpty()) {
            info('No failed jobs.');

            return;
        }

        warning(Str::plural('failed job', $failedJobs->count(), prependCount: true) . '. The latest are below.');

        table(
            headers: ['Job', 'Queue', 'Failed', 'ID'],
            rows: $failedJobs
                ->take($this->failedJobsShown())
                ->map(fn (FailedJob $job) => [
                    $job->job,
                    $job->queue,
                    $dates->relativeWithExact($job->failedAt),
                    $job->id,
                ])
                ->all(),
        );
    }

    private function failedJobsShown(): int
    {
        return 10;
    }
}
