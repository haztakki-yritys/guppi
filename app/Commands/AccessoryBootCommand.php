<?php

declare(strict_types=1);

namespace App\Commands;

use App\Console\EnvironmentCommand;
use App\Enums\ContainerState;
use App\Exceptions\UnknownAccessoryException;
use App\Services\KamalService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Support\Arr;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\info;
use function Laravel\Prompts\note;
use function Laravel\Prompts\spin;

#[Signature('accessory:boot {name : The accessory’s name in config/deploy.yml, such as mysql} {--force : Skip the confirmation for protected environments}')]
#[Description('Boot an accessory, such as a database, on an environment’s server.')]
class AccessoryBootCommand extends EnvironmentCommand
{
    public function handle(KamalService $kamalService): int
    {
        $accessory = $this->argument('name');

        $accessories = $kamalService->configuration($this->environment())->accessories();

        if (! in_array($accessory, $accessories, true)) {
            throw UnknownAccessoryException::named($accessory, $this->environment()->name, $accessories);
        }

        $this->ensureEnvironmentChangeIsConfirmed("boot “{$accessory}”");

        $hostStates = spin(
            fn () => $kamalService->accessoryHostStates($this->environment(), $accessory),
            "Checking “{$accessory}”…",
        );

        $hostsWithContainer = array_keys(array_filter($hostStates, fn (?ContainerState $state) => $state !== null));

        if (count($hostsWithContainer) === count($hostStates)) {
            return $this->offerToStart($kamalService, $accessory, $hostStates);
        }

        $exitCode = $kamalService->bootAccessory($this->environment(), $accessory, $this->outputWriter());

        if ($exitCode !== self::SUCCESS) {
            return $exitCode;
        }

        info("Booted “{$accessory}” on “{$this->environment()->name}”.");

        if ($hostsWithContainer !== []) {
            note('Kamal left it as it was on ' . Arr::join($hostsWithContainer, ', ', ' and ') . ', which already had a container.');
        }

        return self::SUCCESS;
    }

    /**
     * Kamal skips booting where a container already exists, even a stopped one.
     *
     * @param  array<string, ContainerState|null>  $hostStates
     */
    private function offerToStart(KamalService $kamalService, string $accessory, array $hostStates): int
    {
        $stopped = array_filter(
            $hostStates,
            fn (?ContainerState $state) => $state?->isStopped() ?? false,
        );

        if ($stopped === []) {
            info("“{$accessory}” already exists on “{$this->environment()->name}”, so there was nothing to boot.");

            return self::SUCCESS;
        }

        info("“{$accessory}” already exists on “{$this->environment()->name}”, but it is stopped.");

        if (! confirm('Start it?')) {
            return self::SUCCESS;
        }

        $exitCode = $kamalService->startAccessory($this->environment(), $accessory, $this->outputWriter());

        if ($exitCode === self::SUCCESS) {
            info("Started “{$accessory}” on “{$this->environment()->name}”.");
        }

        return $exitCode;
    }
}
