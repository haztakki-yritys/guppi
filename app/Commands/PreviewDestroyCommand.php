<?php

declare(strict_types=1);

namespace App\Commands;

use App\Attributes\LaravelOnly;
use App\Console\GuppiCommand;
use App\Services\PreviewService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

use function Laravel\Prompts\info;

#[LaravelOnly]
#[Signature('preview:destroy {name : The preview to remove}')]
#[Description('Remove a preview with its containers, database and files.')]
class PreviewDestroyCommand extends GuppiCommand
{
    public function handle(PreviewService $previews): int
    {
        $preview = $previews->named($this->argument('name'));

        $exitCode = $previews->destroy($preview, $this->outputWriter());

        if ($exitCode === self::SUCCESS) {
            info("Removed the “{$preview->name}” preview.");
        }

        return $exitCode;
    }
}
