<?php

declare(strict_types=1);

namespace App\Commands;

use App\Attributes\LaravelOnly;
use App\Console\EnvironmentCommand;
use App\Services\MaintenanceService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

use function Laravel\Prompts\info;
use function Laravel\Prompts\spin;

#[LaravelOnly]
#[Signature('up {--force : Skip the confirmation for protected environments}')]
#[Description('Bring an environment out of maintenance mode.')]
class UpCommand extends EnvironmentCommand
{
    public function handle(MaintenanceService $maintenance): int
    {
        $this->ensureEnvironmentChangeIsConfirmed('bring it back up');

        spin(fn () => $maintenance->comeUp($this->environment()), 'Coming back up…');

        info("“{$this->environment()->name}” is up.");

        return self::SUCCESS;
    }
}
