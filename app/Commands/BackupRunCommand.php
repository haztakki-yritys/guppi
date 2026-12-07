<?php

declare(strict_types=1);

namespace App\Commands;

use App\Concerns\ChoosesBackupContent;
use App\Console\GuppiCommand;
use App\Services\ServerBackupService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

use function Laravel\Prompts\info;
use function Laravel\Prompts\spin;

#[Signature('backup:run {what? : What to back up, such as database or files}')]
#[Description('Take a backup now.')]
class BackupRunCommand extends GuppiCommand
{
    use ChoosesBackupContent;

    public function handle(ServerBackupService $serverBackupService): int
    {
        $content = $this->chooseBackupContent('Back up the database or the files?');

        $exitCode = spin(fn () => $serverBackupService->run($content, $this->outputWriter()), "Backing up the {$content->value}…");

        if ($exitCode === self::SUCCESS) {
            info("The {$content->value} backup is done.");
        }

        return $exitCode;
    }
}
