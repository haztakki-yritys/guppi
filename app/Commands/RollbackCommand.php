<?php

declare(strict_types=1);

namespace App\Commands;

use App\Console\EnvironmentCommand;
use App\Data\Container;
use App\Services\DateFormatService;
use App\Services\DeploymentService;
use App\Services\KamalService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Support\Collection;

use function Laravel\Prompts\info;
use function Laravel\Prompts\select;
use function Laravel\Prompts\spin;
use function Laravel\Prompts\warning;

#[Signature('rollback {version? : The release to go back to} {--force : Skip the confirmation for protected environments}')]
#[Description('Go back to an earlier release.')]
class RollbackCommand extends EnvironmentCommand
{
    public function handle(KamalService $kamal, DeploymentService $deployments, DateFormatService $dates): int
    {
        $version = $this->argument('version') ?? $this->chooseRelease($deployments, $dates);

        if ($version === null) {
            warning("“{$this->environment()->name}” has no earlier releases to go back to.");

            return self::FAILURE;
        }

        $this->ensureEnvironmentChangeIsConfirmed("roll back to {$version}");

        $exitCode = $kamal->rollback($this->environment(), $version, $this->outputWriter());

        if ($exitCode === self::SUCCESS) {
            info("“{$this->environment()->name}” is back on {$version}.");
        }

        return $exitCode;
    }

    private function chooseRelease(DeploymentService $deployments, DateFormatService $dates): ?string
    {
        $earlierReleases = spin(fn () => $this->earlierReleases($deployments), 'Finding earlier releases…');

        if ($earlierReleases->isEmpty()) {
            return null;
        }

        return select(
            label: 'Which release?',
            options: $earlierReleases
                ->mapWithKeys(fn (Container $container) => [
                    $container->version => "{$container->shortVersion()}, deployed {$dates->relativeWithExact($container->createdAt)}",
                ])
                ->all(),
        );
    }

    /**
     * @return Collection<int, Container>
     */
    private function earlierReleases(DeploymentService $deployments): Collection
    {
        $deployment = $deployments->for($this->environment());

        $role = $this->project()->laravelRole();

        $containers = $deployment->containers()->filter(fn (Container $container) => $container->role === $role);

        $currentVersion = $containers->first(fn (Container $container) => $container->isRunning())?->version;

        return $containers
            ->reject(fn (Container $container) => $container->version === $currentVersion)
            ->unique(fn (Container $container) => $container->version)
            ->values();
    }
}
