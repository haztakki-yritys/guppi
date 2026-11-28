<?php

declare(strict_types=1);

namespace App\Commands;

use App\Console\EnvironmentCommand;
use App\Services\GitService;
use App\Services\KamalService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

use function Laravel\Prompts\info;

#[Signature('deploy {--force : Skip the confirmation for protected environments}')]
#[Description('Deploy the current commit to an environment.')]
class DeployCommand extends EnvironmentCommand
{
    public function handle(KamalService $kamal, GitService $git): int
    {
        $git->ensureSomethingIsCommitted();

        $this->ensureEnvironmentChangeIsConfirmed('deploy');

        $exitCode = $kamal->deploy($this->environment(), $this->outputWriter());

        if ($exitCode === self::SUCCESS) {
            info("Deployed to “{$this->environment()->name}”.");
        }

        return $exitCode;
    }
}
