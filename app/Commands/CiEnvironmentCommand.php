<?php

declare(strict_types=1);

namespace App\Commands;

use App\Console\GuppiCommand;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

#[Signature('ci:environment {branch : The branch that was pushed}')]
#[Description('Print the environment that a branch deploys to, or nothing when it deploys nowhere.')]
class CiEnvironmentCommand extends GuppiCommand
{
    public function handle(): int
    {
        $environment = $this->project()->environmentForBranch($this->argument('branch'));

        if ($environment !== null) {
            $this->output->writeln($environment->name);
        }

        return self::SUCCESS;
    }
}
