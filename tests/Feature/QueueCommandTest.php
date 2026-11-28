<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Process;

beforeEach(fn () => useProject());

function queueMonitorOutput(): string
{
    return json_encode([
        [
            'connection' => 'redis',
            'queue' => 'default',
            'size' => 3,
            'pending' => 2,
            'delayed' => 1,
            'reserved' => 0,
            'oldest_pending' => 1_795_784_400,
            'status' => 'OK',
        ],
        [
            'connection' => 'redis',
            'queue' => 'images',
            'size' => 0,
            'pending' => 0,
            'delayed' => 0,
            'reserved' => 0,
            'oldest_pending' => null,
            'status' => 'OK',
        ],
    ]);
}

it('shows each queue and the latest failed jobs', function () {
    fakeServer([
        '*queue:monitor*' => queueMonitorOutput(),
        '*queue:failed*' => json_encode([[
            7,
            '0b3c',
            'redis',
            'App\\Jobs\\SendInvoice',
            'default',
            '2026-11-27 13:00:00',
        ]]),
    ]);

    $this
        ->artisan('queue', ['--no-interaction' => true])
        ->expectsOutputToContain('│ default │ 2       │ 1       │ 0       │ 1 hour ago')
        ->expectsOutputToContain('1 failed job. The latest are below.')
        ->expectsOutputToContain('│ App\\Jobs\\SendInvoice │ default │ 1 hour ago (27 Nov, 13:00) │ 7  │')
        ->assertSuccessful();

    Process::assertRan(fn ($process) => str_contains(
        end($process->command),
        "'queue:monitor' 'default,images' '--json'",
    ));
});

it('says when nothing has failed', function () {
    fakeServer([
        '*queue:monitor*' => queueMonitorOutput(),
        '*queue:failed*' => '[]',
    ]);

    $this
        ->artisan('queue', ['--no-interaction' => true])
        ->expectsOutputToContain('No failed jobs.')
        ->assertSuccessful();
});
