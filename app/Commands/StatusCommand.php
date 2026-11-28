<?php

declare(strict_types=1);

namespace App\Commands;

use App\Console\EnvironmentCommand;
use App\Data\Container;
use App\Data\Deployment;
use App\Data\QueueSize;
use App\Data\ServerHealth;
use App\Services\DateFormatService;
use App\Services\DeploymentService;
use App\Services\QueueService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

use function Laravel\Prompts\intro;
use function Laravel\Prompts\spin;
use function Laravel\Prompts\table;

#[Signature('status')]
#[Description('Show what is running in an environment and how its server is doing.')]
class StatusCommand extends EnvironmentCommand
{
    public function handle(DeploymentService $deployments, QueueService $queues, DateFormatService $dates): int
    {
        $deployment = $deployments->for($this->environment());

        $isLaravel = $this->project()->isLaravel();

        [$containers, $health, $sizes, $failedJobCount] = spin(fn () => [
            $this->currentContainers($deployment),
            $deployment->health(),
            $isLaravel ? $queues->sizes($this->environment()) : null,
            $isLaravel ? $queues->failedJobs($this->environment())->count() : null,
        ], 'Checking the environment…');

        intro("{$this->environment()->name} · {$deployment->configuration->service} on {$deployment->server->host}");

        $this->showRoles($containers, $dates);

        $this->showServer($health);

        if ($isLaravel) {
            $this->showQueues($sizes, $failedJobCount);
        }

        return self::SUCCESS;
    }

    /**
     * @return Collection<string, Container>
     */
    private function currentContainers(Deployment $deployment): Collection
    {
        return $deployment
            ->containers()
            ->unique(fn (Container $container) => $container->role)
            ->keyBy(fn (Container $container) => $container->role);
    }

    /**
     * @param  Collection<string, Container>  $containers
     */
    private function showRoles(Collection $containers, DateFormatService $dates): void
    {
        table(
            headers: ['Role', 'State', 'Release', 'Started'],
            rows: $containers
                ->map(fn (Container $container) => [
                    $container->role,
                    $this->stateLabel($container),
                    $container->shortVersion(),
                    $dates->relativeWithExact($container->createdAt),
                ])
                ->values()
                ->all(),
        );
    }

    private function showServer(ServerHealth $health): void
    {
        $this->components->twoColumnDetail(
            'Disk',
            "{$health->diskUsedPercentage}% used, {$health->diskFreeForHumans()} free",
        );

        $this->components->twoColumnDetail('Memory', "{$health->memoryUsedPercentage}% used");

        $this->components->twoColumnDetail('Load', (string) $health->loadAverage);
    }

    /**
     * @param  Collection<int, QueueSize>  $sizes
     */
    private function showQueues(Collection $sizes, int $failedJobCount): void
    {
        foreach ($sizes as $size) {
            $this->components->twoColumnDetail(
                "Queue {$size->queue}",
                Str::plural('job', $size->pending, prependCount: true) . ' waiting',
            );
        }

        $this->components->twoColumnDetail(
            'Failed jobs',
            $failedJobCount === 0 ? '<fg=green>None</>' : "<fg=red>{$failedJobCount}</>",
        );
    }

    private function stateLabel(Container $container): string
    {
        if (! $container->isRunning()) {
            return '<fg=red>' . ($container->state?->label() ?? 'Unknown') . '</>';
        }

        if (! $container->isHealthy()) {
            return '<fg=yellow>Unhealthy</>';
        }

        return '<fg=green>Running</>';
    }
}
