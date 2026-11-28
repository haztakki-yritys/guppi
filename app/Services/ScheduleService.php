<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\Environment;
use App\Data\ScheduledTask;
use Illuminate\Support\Collection;

readonly class ScheduleService
{
    public function __construct(
        private ArtisanService $artisan,
    ) {}

    /**
     * @return Collection<int, ScheduledTask>
     */
    public function tasks(Environment $environment): Collection
    {
        $tasks = $this->artisan->json($environment, ['schedule:list', '--json', '--timezone=UTC']);

        return Collection::make($tasks)
            ->map(ScheduledTask::fromScheduleDetails(...))
            ->sortBy(fn (ScheduledTask $task) => $task->nextDueAt->getTimestamp())
            ->values();
    }
}
