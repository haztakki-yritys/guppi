<?php

declare(strict_types=1);

namespace App\Commands;

use App\Console\EnvironmentCommand;
use App\Enums\ContainerState;
use App\Services\DockerService;
use App\Services\GitService;
use App\Services\KamalService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

use function Laravel\Prompts\info;
use function Laravel\Prompts\spin;
use function Laravel\Prompts\warning;

#[Signature('deploy {--force : Skip the confirmation for protected environments}')]
#[Description('Deploy the current commit to an environment.')]
class DeployCommand extends EnvironmentCommand
{
    public function handle(DockerService $dockerService, GitService $gitService, KamalService $kamalService): int
    {
        $gitService->ensureSomethingIsCommitted();

        $dockerService->ensureRunning();

        $this->ensureEnvironmentChangeIsConfirmed('deploy');

        $exitCode = $this->startAccessories($kamalService);

        if ($exitCode !== self::SUCCESS) {
            return $exitCode;
        }

        $exitCode = $kamalService->deploy($this->environment(), $this->outputWriter());

        if ($exitCode === self::SUCCESS) {
            info("Deployed to “{$this->environment()->name}”.");
        }

        return $exitCode;
    }

    private function startAccessories(KamalService $kamalService): int
    {
        $states = spin(
            fn () => $kamalService->accessoryStates($this->environment()),
            'Checking the accessories…',
        );

        foreach ($states as $accessory => $hostStates) {
            $exitCode = $this->startAccessory($kamalService, $accessory, $hostStates);

            if ($exitCode !== self::SUCCESS) {
                return $exitCode;
            }
        }

        return self::SUCCESS;
    }

    /**
     * @param  array<string, ContainerState|null>  $hostStates
     */
    private function startAccessory(KamalService $kamalService, string $accessory, array $hostStates): int
    {
        if (in_array(null, $hostStates, true)) {
            info("Booting “{$accessory}”, which the server does not have yet.");

            $exitCode = $kamalService->bootAccessory($this->environment(), $accessory, $this->outputWriter());

            if ($exitCode !== self::SUCCESS) {
                return $exitCode;
            }
        }

        foreach ($hostStates as $host => $state) {
            if ($state?->needsAttention()) {
                $logsCommand = implode(' ', ['kamal accessory logs', $accessory, ...$this->environment()->kamalDestinationArguments()]);

                warning("“{$accessory}” is {$state->value} on {$host}, so the app may not reach it. See why with {$logsCommand}.");
            }
        }

        $stopped = array_filter(
            $hostStates,
            fn (?ContainerState $state) => $state?->isStopped() ?? false,
        );

        if ($stopped === []) {
            return self::SUCCESS;
        }

        info("Starting “{$accessory}”, which is stopped.");

        return $kamalService->startAccessory($this->environment(), $accessory, $this->outputWriter());
    }
}
