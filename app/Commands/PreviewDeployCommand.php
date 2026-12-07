<?php

declare(strict_types=1);

namespace App\Commands;

use App\Attributes\LaravelOnly;
use App\Console\GuppiCommand;
use App\Services\DockerService;
use App\Services\PreviewService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

use function Laravel\Prompts\info;

#[LaravelOnly]
#[Signature('preview:deploy {name : The preview’s name, such as a branch name or pr-123}')]
#[Description('Create or update a preview of your working copy, including changes you have not committed.')]
class PreviewDeployCommand extends GuppiCommand
{
    public function handle(DockerService $dockerService, PreviewService $previewService): int
    {
        $dockerService->ensureRunning();

        $preview = $previewService->named($this->argument('name'));

        $exitCode = $previewService->deploy($preview, $this->outputWriter());

        if ($exitCode === self::SUCCESS) {
            info("The preview is at https://{$preview->host()}");
        }

        return $exitCode;
    }
}
