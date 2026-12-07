<?php

declare(strict_types=1);

namespace App\Support;

use Carbon\CarbonImmutable;
use DateTimeZone;

/**
 * Reads the times of day a systemd calendar expression runs at, for the
 * daily and weekly kinds of schedule a reboot can clash with. A time
 * zone at the end moves with summer time, so both offsets count.
 */
class SystemdCalendar
{
    /**
     * Minutes past midnight UTC, or null for a schedule that runs every
     * hour or more often, or one too unusual to read.
     *
     * @return list<int>|null
     */
    public static function minutesOfDayInUtc(string $expression): ?array
    {
        $words = preg_split('/\s+/', trim($expression)) ?: [];

        $timezone = count($words) > 1 && in_array(end($words), DateTimeZone::listIdentifiers(), true)
            ? array_pop($words)
            : 'UTC';

        if (count($words) === 1 && in_array($words[0], self::midnightShorthands(), true)) {
            return [0];
        }

        $time = end($words);

        if ($time === false || preg_match('/^(\d{1,2}(?:,\d{1,2})*):(\d{1,2}(?:,\d{1,2})*)(?::[\d.]+)?$/D', $time, $matches) !== 1) {
            return null;
        }

        $minutes = [];

        foreach (explode(',', $matches[1]) as $hour) {
            foreach (explode(',', $matches[2]) as $minute) {
                foreach (self::offsetsInMinutes($timezone) as $offset) {
                    $minutes[] = ((int) $hour * 60 + (int) $minute - $offset + 1440) % 1440;
                }
            }
        }

        return array_values(array_unique($minutes));
    }

    /**
     * How long after the first time of day the next one comes, across midnight.
     */
    public static function minutesUntil(int $from, int $to): int
    {
        return ($to - $from + 1440) % 1440;
    }

    /**
     * @return list<int>
     */
    private static function offsetsInMinutes(string $timezone): array
    {
        $year = CarbonImmutable::now()->year;

        return array_values(array_unique(array_map(
            fn (string $day) => intdiv(CarbonImmutable::parse("{$year}-{$day} 12:00", $timezone)->getOffset(), 60),
            ['01-15', '07-15'],
        )));
    }

    /**
     * @return list<string>
     */
    private static function midnightShorthands(): array
    {
        return ['annually', 'daily', 'monthly', 'quarterly', 'semiannually', 'weekly', 'yearly'];
    }
}
