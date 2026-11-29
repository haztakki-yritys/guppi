<?php

declare(strict_types=1);

beforeEach(fn () => useProject());

it('lists tasks by when they next run', function () {
    fakeServer([
        '*list-timers*' => '[]',
        '*schedule:list*' => json_encode([
            [
                'expression' => '0 0 * * *',
                'command' => 'php artisan prune-baskets',
                'description' => null,
                'next_due_date' => '2026-11-28 00:00:00 +00:00',
            ],
            [
                'expression' => '* * * * *',
                'command' => 'php artisan cancel-abandoned-orders',
                'description' => null,
                'next_due_date' => '2026-11-27 14:01:00 +00:00',
            ],
        ]),
    ]);

    $this
        ->artisan('schedule', ['--no-interaction' => true])
        ->expectsOutputToContain('1 minute from now (27 Nov, 16:01)')
        ->assertSuccessful();
});

it('says when nothing is scheduled', function () {
    fakeServer(['*schedule:list*' => '[]', '*list-timers*' => '[]']);

    $this
        ->artisan('schedule', ['--no-interaction' => true])
        ->expectsOutputToContain('Nothing is scheduled.')
        ->assertSuccessful();
});

it('lists the server timers next to the Laravel tasks', function () {
    fakeServer([
        '*schedule:list*' => '[]',
        '*list-timers*' => json_encode([
            [
                'unit' => 'guppi-backup-database.timer',
                'next' => 1_795_791_600_000_000,
                'last' => 1_795_784_400_000_000,
                'activates' => 'guppi-backup-database.service',
            ],
        ]),
    ]);

    $this
        ->artisan('schedule', ['--no-interaction' => true])
        ->expectsOutputToContain(
            '│ Backup database │ Server │          │ 1 hour from now (27 Nov, 17:00) │ 1 hour ago (27 Nov, 15:00) │',
        )
        ->assertSuccessful();
});
