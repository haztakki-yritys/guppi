<?php

declare(strict_types=1);

namespace App\Commands;

use App\Attributes\LaravelOnly;
use App\Console\GuppiCommand;
use App\Data\RunningPreview;
use App\Services\DateFormatService;
use App\Services\PreviewService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

use function Laravel\Prompts\info;
use function Laravel\Prompts\spin;
use function Laravel\Prompts\table;

#[LaravelOnly]
#[Signature('preview:list')]
#[Description('List the previews on the server.')]
class PreviewListCommand extends GuppiCommand
{
    public function handle(PreviewService $previews, DateFormatService $dates): int
    {
        $running = spin(fn () => $previews->running(), 'Finding previews…');

        if ($running->isEmpty()) {
            info('There are no previews.');

            return self::SUCCESS;
        }

        table(
            headers: ['Preview', 'Address', 'State', 'Deployed'],
            rows: $running
                ->map(fn (RunningPreview $preview) => [
                    $preview->name,
                    'https://' . $previews->named($preview->name)->host(),
                    $preview->isRunning() ? '<fg=green>Running</>' : '<fg=red>Stopped</>',
                    $dates->relativeWithExact($preview->deployedAt),
                ])
                ->all(),
        );

        return self::SUCCESS;
    }
}
