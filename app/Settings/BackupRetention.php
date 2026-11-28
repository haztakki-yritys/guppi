<?php

declare(strict_types=1);

namespace App\Settings;

use App\Exceptions\InvalidProjectSettingsException;

readonly class BackupRetention
{
    public function __construct(
        public int $hourlyDays,
        public int $dailyDays,
        public int $monthlyDays,
    ) {
        $this->ensureEveryPeriodIsAtLeastADay();
    }

    /**
     * @param  array<string, int|string>  $settings
     */
    public static function fromSettings(array $settings): self
    {
        return new self(
            hourlyDays: (int) ($settings['hourly'] ?? 2),
            dailyDays: (int) ($settings['daily'] ?? 14),
            monthlyDays: (int) ($settings['monthly'] ?? 365),
        );
    }

    /**
     * @return array<string, int>
     */
    public function toSettings(): array
    {
        return $this->daysToKeep();
    }

    /**
     * @return array<string, int>
     */
    public function daysToKeep(): array
    {
        return ['hourly' => $this->hourlyDays, 'daily' => $this->dailyDays, 'monthly' => $this->monthlyDays];
    }

    /**
     * Each backup is locked for as long as it is kept. The bucket's own
     * default lock is the shortest of these, so a backup uploaded
     * without its own lock is still protected for a while.
     */
    public function shortestDays(): int
    {
        return min($this->daysToKeep());
    }

    public function orLonger(self $other): self
    {
        return new self(
            hourlyDays: max($this->hourlyDays, $other->hourlyDays),
            dailyDays: max($this->dailyDays, $other->dailyDays),
            monthlyDays: max($this->monthlyDays, $other->monthlyDays),
        );
    }

    private function ensureEveryPeriodIsAtLeastADay(): void
    {
        foreach ($this->daysToKeep() as $copy => $days) {
            if ($days < 1) {
                throw InvalidProjectSettingsException::invalid(
                    "backups.retention.{$copy}",
                    'a whole number of days, at least 1',
                );
            }
        }
    }
}
