<?php

declare(strict_types=1);

namespace App\Concerns;

use App\Services\BucketConnectionService;
use App\Services\BucketService;
use Illuminate\Support\Facades\App;

use function Laravel\Prompts\select;

trait ChoosesBackupDestination
{
    protected function chooseStorage(): BucketService
    {
        $backups = $this->project()->backups();

        $destinations = $backups->configuredDestinations();

        $name = $this->option('destination') ?? $this->askForDestination($destinations->keys()->all());

        return App::make(BucketConnectionService::class)->asAdmin($backups->destination($name));
    }

    /**
     * @param  list<string>  $names
     */
    private function askForDestination(array $names): string
    {
        if (count($names) === 1 || ! $this->input->isInteractive()) {
            return $names[0];
        }

        return select('Which destination?', $names);
    }
}
