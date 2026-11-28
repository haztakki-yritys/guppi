<?php

declare(strict_types=1);

namespace App\Commands;

use App\Attributes\LaravelOnly;
use App\Console\EnvironmentCommand;
use App\Services\ArtisanService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

#[LaravelOnly]
#[Signature('console {--force : Skip the confirmation for protected environments}')]
#[Description('Open Tinker in an environment.')]
class ConsoleCommand extends EnvironmentCommand
{
    public function handle(ArtisanService $artisan): int
    {
        $this->ensureEnvironmentChangeIsConfirmed('open Tinker');

        return $artisan->interactive($this->environment(), ['tinker'], $this->outputWriter());
    }
}
