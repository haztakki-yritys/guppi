<?php

declare(strict_types=1);

namespace App\Commands;

use App\Console\EnvironmentCommand;
use App\Services\DeploymentService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

#[Signature('shell {role? : The role to open a shell in} {--force : Skip the confirmation for protected environments}')]
#[Description('Open a shell in one of an environment’s containers.')]
class ShellCommand extends EnvironmentCommand
{
    public function handle(DeploymentService $deployments): int
    {
        $this->ensureEnvironmentChangeIsConfirmed('open a shell');

        $role = $this->argument('role') ?? $this->project()->laravelRole();

        return $deployments
            ->for($this->environment())
            ->executeInteractively($role, ['sh'], $this->outputWriter());
    }
}
