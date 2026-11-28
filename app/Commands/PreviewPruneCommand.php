<?php

declare(strict_types=1);

namespace App\Commands;

use App\Attributes\LaravelOnly;
use App\Console\GuppiCommand;
use App\Data\RunningPreview;
use App\Services\PreviewService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Support\Str;

use function Laravel\Prompts\error;
use function Laravel\Prompts\info;

#[LaravelOnly]
#[Signature('preview:prune {--days=14 : Remove previews that have not been deployed for this many days}')]
#[Description('Remove previews that have not been deployed for a while.')]
class PreviewPruneCommand extends GuppiCommand
{
    public function handle(PreviewService $previews): int
    {
        $days = (string) $this->option('days');

        if (! ctype_digit($days) || (int) $days < 1) {
            error('Use --days with a whole number of days, at least 1.');

            return self::FAILURE;
        }

        $cutOff = CarbonImmutable::now()->subDays((int) $days);

        $stale = $previews->running()->filter(fn (RunningPreview $preview) => $preview->deployedAt->isBefore($cutOff));

        $failed = 0;

        foreach ($stale as $preview) {
            $removed = $previews->destroy($previews->named($preview->name), $this->outputWriter()) === self::SUCCESS;

            $failed += $removed ? 0 : 1;

            $this->components->twoColumnDetail(
                $preview->name,
                $removed ? '<fg=yellow>Removed</>' : '<fg=red>Could not remove</>',
            );
        }

        if ($failed > 0) {
            error(Str::plural('preview', $failed, prependCount: true) . ' could not be removed.');

            return self::FAILURE;
        }

        info(
            $stale->isEmpty()
                ? 'No previews needed removing.'
                : 'Removed ' . Str::plural('stale preview', $stale->count(), prependCount: true) . '.',
        );

        return self::SUCCESS;
    }
}
