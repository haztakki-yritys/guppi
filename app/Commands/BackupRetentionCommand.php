<?php

declare(strict_types=1);

namespace App\Commands;

use App\Console\GuppiCommand;
use App\Contracts\ReportedToUser;
use App\Exceptions\InvalidProjectSettingsException;
use App\Files\SettingsFile;
use App\Services\BucketConnectionService;
use App\Services\ServerBackupService;
use App\Settings\BackupDestination;
use App\Settings\BackupRetention;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Support\Arr;

use function Laravel\Prompts\error;
use function Laravel\Prompts\info;
use function Laravel\Prompts\note;
use function Laravel\Prompts\spin;
use function Laravel\Prompts\text;
use function Laravel\Prompts\warning;

#[Signature('backup:retention {--hourly= : Days to keep hourly backups} {--daily= : Days to keep daily backups} {--monthly= : Days to keep monthly backups}')]
#[Description('Change how long backups are kept, and apply it to every bucket.')]
class BackupRetentionCommand extends GuppiCommand
{
    public function handle(BucketConnectionService $bucketConnectionService, ServerBackupService $serverBackupService): int
    {
        $current = $this->project()->backups()->retention;

        $retention = new BackupRetention(
            hourlyDays: $this->days('hourly', 'Days to keep hourly backups', $current->hourlyDays),
            dailyDays: $this->days('daily', 'Days to keep daily backups', $current->dailyDays),
            monthlyDays: $this->days('monthly', 'Days to keep monthly backups', $current->monthlyDays),
        );

        $installed = spin(fn () => $serverBackupService->retentionOnServer(), 'Reading the server’s retention…');

        $lockLimit = $current->orLonger($retention);

        $refused = $this->applyEverywhere(
            $bucketConnectionService,
            $retention,
            $installed === null ? $lockLimit : $lockLimit->orLonger($installed),
        );

        if ($refused !== []) {
            error(
                'Not saved, because '
                . Arr::join(array_map(fn (string $name) => "“{$name}”", $refused), ', ', ' and ')
                . ' refused the change. Destinations that accepted it already use the new times, so fix the problem and run this again.',
            );

            return self::FAILURE;
        }

        new SettingsFile($this->project())->update(function (array $settings) use ($retention) {
            $settings['backups']['retention'] = $retention->toSettings();

            return $settings;
        });

        note(
            'Each backup is locked for as long as it is kept, so nobody can delete it early. Backups already stored keep their old lock. Run guppi backup:install so new backups use the new times.',
        );

        return self::SUCCESS;
    }

    /**
     * @return list<string>
     */
    private function applyEverywhere(
        BucketConnectionService $bucketConnectionService,
        BackupRetention $retention,
        BackupRetention $lockLimit,
    ): array {
        $refused = [];

        foreach ($this->project()->backups()->configuredDestinations() as $destination) {
            try {
                $this->applyTo($bucketConnectionService, $destination, $retention, $lockLimit);
            } catch (ReportedToUser $problem) {
                warning("“{$destination->name}” refused. {$problem->getMessage()}");

                $refused[] = $destination->name;
            }
        }

        return $refused;
    }

    /**
     * The server keeps uploading with its old locks until backup:install
     * runs, so the upload key's limit allows the longer of the two.
     */
    private function applyTo(
        BucketConnectionService $bucketConnectionService,
        BackupDestination $destination,
        BackupRetention $retention,
        BackupRetention $lockLimit,
    ): void {
        $bucketService = $bucketConnectionService->asAdmin($destination);

        $locked = spin(function () use ($bucketService, $retention, $lockLimit) {
            $bucketService->limitLockLength($lockLimit);

            $bucketService->applyLifecycle($retention);

            return $bucketService->applyObjectLock($retention);
        }, "Updating “{$destination->name}”…");

        if (! $locked) {
            warning(
                "“{$destination->name}” keeps backups for the new times, but its bucket has no object lock, so uploads there fail. Run guppi backup:destination {$destination->name} with a new bucket.",
            );

            return;
        }

        info("“{$destination->name}” keeps backups for the new times.");
    }

    private function days(string $option, string $label, int $current): int
    {
        $value = $this->option($option);

        if ($value === null && ! $this->input->isInteractive()) {
            return $current;
        }

        $value ??= text(label: $label, default: (string) $current, validate: fn (string $answer) => $this->isWholeDays(
            $answer,
        )
                ? null
                : 'Enter a whole number of days, at least 1.');

        if (! $this->isWholeDays((string) $value)) {
            throw InvalidProjectSettingsException::invalid("--{$option}", 'a whole number of days, at least 1');
        }

        return (int) $value;
    }

    private function isWholeDays(string $value): bool
    {
        return ctype_digit($value) && (int) $value > 0;
    }
}
