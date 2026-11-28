<?php

declare(strict_types=1);

namespace App\Commands;

use App\Attributes\LaravelOnly;
use App\Console\EnvironmentCommand;
use App\Services\MaintenanceService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Support\Str;

use function Laravel\Prompts\info;
use function Laravel\Prompts\note;
use function Laravel\Prompts\spin;
use function Laravel\Prompts\warning;

#[LaravelOnly]
#[Signature('down {--force : Skip the confirmation for protected environments}')]
#[Description('Put an environment into maintenance mode.')]
class DownCommand extends EnvironmentCommand
{
    public function handle(MaintenanceService $maintenance): int
    {
        $environment = $this->environment();

        if (spin(fn () => $maintenance->onlyAffectsOneContainer($environment), 'Checking maintenance settings…')) {
            warning(
                'This app keeps maintenance mode in a file, so only one container goes down and the next deploy brings it back up. Set APP_MAINTENANCE_DRIVER=cache and APP_MAINTENANCE_STORE=redis to take every container down.',
            );
        }

        $this->ensureEnvironmentChangeIsConfirmed('put it into maintenance mode');

        $secret = Str::random($this->secretLength());

        spin(fn () => $maintenance->goDown($environment, $secret), 'Going down…');

        info("“{$environment->name}” is down for maintenance.");

        note("You can still browse it at {$maintenance->bypassUrl($environment, $secret)}");

        return self::SUCCESS;
    }

    private function secretLength(): int
    {
        return 32;
    }
}
