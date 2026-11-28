<?php

declare(strict_types=1);

namespace App\Commands;

use App\Console\EnvironmentCommand;
use App\Data\ScheduledTask;
use App\Data\ServerTimer;
use App\Services\DateFormatService;
use App\Services\DeploymentService;
use App\Services\ScheduleService;
use App\Services\TimerService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Support\Collection;

use function Laravel\Prompts\info;
use function Laravel\Prompts\spin;
use function Laravel\Prompts\table;

#[Signature('schedule')]
#[Description('List the scheduled tasks and server timers of an environment and when they next run.')]
class ScheduleCommand extends EnvironmentCommand
{
    public function handle(
        ScheduleService $schedule,
        DeploymentService $deployments,
        TimerService $timers,
        DateFormatService $dates,
    ): int {
        [$tasks, $serverTimers] = spin(fn () => [
            $this->project()->isLaravel() ? $schedule->tasks($this->environment()) : Collection::make(),
            $timers->for($deployments->for($this->environment())->server),
        ], 'Reading the schedule…');

        if ($tasks->isEmpty() && $serverTimers->isEmpty()) {
            info('Nothing is scheduled.');

            return self::SUCCESS;
        }

        table(headers: ['Task', 'From', 'Schedule', 'Next run', 'Last run'], rows: [
            ...$this->taskRows($tasks, $dates),
            ...$this->timerRows($serverTimers, $dates),
        ]);

        return self::SUCCESS;
    }

    /**
     * @param  Collection<int, ScheduledTask>  $tasks
     * @return list<list<string>>
     */
    private function taskRows(Collection $tasks, DateFormatService $dates): array
    {
        return $tasks
            ->map(fn (ScheduledTask $task) => [
                $task->name(),
                'Laravel',
                $task->expression,
                $dates->relativeWithExact($task->nextDueAt),
                '',
            ])
            ->all();
    }

    /**
     * @param  Collection<int, ServerTimer>  $timers
     * @return list<list<string>>
     */
    private function timerRows(Collection $timers, DateFormatService $dates): array
    {
        return $timers
            ->map(fn (ServerTimer $timer) => [
                $timer->name(),
                'Server',
                '',
                $timer->nextRunAt ? $dates->relativeWithExact($timer->nextRunAt) : 'Not scheduled',
                $timer->lastRunAt ? $dates->relativeWithExact($timer->lastRunAt) : 'Never',
            ])
            ->all();
    }
}
