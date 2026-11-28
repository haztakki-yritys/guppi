<?php

declare(strict_types=1);

namespace App\Commands;

use App\Attributes\WorksWithoutProject;
use App\Console\GuppiCommand;
use App\Services\InstallationService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

use function Laravel\Prompts\info;
use function Laravel\Prompts\spin;

#[WorksWithoutProject]
#[Signature('update')]
#[Description('Update Guppi to its latest release.')]
class UpdateCommand extends GuppiCommand
{
    public function handle(InstallationService $installation): int
    {
        $before = $installation->version();

        $installation->isGitCheckout()
            ? spin(fn () => $installation->updateGitCheckout(), 'Pulling the latest code…')
            : spin(fn () => $installation->updateRelease(), 'Downloading the latest release…');

        $after = $installation->version();

        info(
            $before === $after
                ? "Guppi is already up to date at {$after}."
                : "Updated Guppi from {$before} to {$after}.",
        );

        return self::SUCCESS;
    }
}
