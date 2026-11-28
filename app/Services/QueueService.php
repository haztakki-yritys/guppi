<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\Environment;
use App\Data\FailedJob;
use App\Data\Project;
use App\Data\QueueSize;
use Illuminate\Support\Collection;

readonly class QueueService
{
    public function __construct(
        private Project $project,
        private ArtisanService $artisan,
    ) {}

    /**
     * @return Collection<int, QueueSize>
     */
    public function sizes(Environment $environment): Collection
    {
        $sizes = $this->artisan->json($environment, [
            'queue:monitor',
            implode(',', $this->project->queues()),
            '--json',
        ]);

        return Collection::make($sizes)->map(QueueSize::fromMonitorDetails(...));
    }

    /**
     * @return Collection<int, FailedJob>
     */
    public function failedJobs(Environment $environment): Collection
    {
        $rows = $this->artisan->json($environment, ['queue:failed', '--json']);

        return Collection::make($rows)
            ->map(FailedJob::fromListedRow(...))
            ->sortByDesc(fn (FailedJob $job) => $job->failedAt->getTimestamp())
            ->values();
    }
}
