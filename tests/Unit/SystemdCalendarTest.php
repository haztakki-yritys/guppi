<?php

declare(strict_types=1);

use App\Support\SystemdCalendar;

it('reads the times of day a schedule runs at in UTC', function (string $schedule, ?array $minutes) {
    expect(SystemdCalendar::minutesOfDayInUtc($schedule))->toBe($minutes);
})->with([
    'a daily time' => ['*-*-* 03:00:00', [180]],
    'a weekday and two times' => ['Mon *-*-* 03,15:30', [210, 930]],
    'a time zone with summer time' => ['*-*-* 04:00:00 Europe/London', [240, 180]],
    'a shorthand for midnight' => ['daily', [0]],
    'hourly' => ['hourly', null],
    'every hour' => ['*-*-* *:00:00', null],
    'something unusual' => ['*-*-* 03/2:00', null],
]);

it('measures the minutes until a later time of day across midnight', function () {
    expect(SystemdCalendar::minutesUntil(23 * 60 + 30, 20))
        ->toBe(50)
        ->and(SystemdCalendar::minutesUntil(20, 23 * 60 + 30))
        ->toBe(1390);
});
