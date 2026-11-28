<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Process;

beforeEach(fn () => useProject());

it('shows log times in the display time zone', function () {
    fakeServer([
        '*docker*logs*' => streamedOutput(
            "2026-11-27T13:45:10.123456789Z Order placed\n2026-11-27T13:46:00.000000000Z Payment taken\n",
        ),
    ]);

    $this
        ->artisan('logs', ['--no-interaction' => true])
        ->expectsOutputToContain('27 Nov 13:45:10  Order placed')
        ->expectsOutputToContain('27 Nov 13:46:00  Payment taken')
        ->assertSuccessful();
});

it('only shows lines that match the search', function () {
    fakeServer([
        '*docker*logs*' => streamedOutput("2026-11-27T13:45:10Z Order placed\n2026-11-27T13:46:00Z Payment taken\n"),
    ]);

    $this
        ->artisan('logs', ['--grep' => 'payment', '--no-interaction' => true])
        ->expectsOutputToContain('Payment taken')
        ->doesntExpectOutputToContain('Order placed')
        ->assertSuccessful();
});

it('reads the chosen role with the chosen options', function () {
    fakeServer([
        '*docker*ps*--all*' => dockerContainers([
            dockerContainerLine(),
            dockerContainerLine(['name' => 'app-queue-qa-abc123def4567890', 'role' => 'queue']),
        ]),
        '*docker*logs*' => '',
    ]);

    $this->artisan('logs', [
        'role' => 'queue',
        '--follow' => true,
        '--since' => '1h',
        '--lines' => 20,
        '--no-interaction' => true,
    ])
        ->assertSuccessful();

    Process::assertRan(fn ($process) => str_ends_with(
        $process->command[array_key_last($process->command)],
        "'docker' 'logs' '--timestamps' '--tail' '20' '--since' '1h' '--follow' 'app-queue-qa-abc123def4567890'",
    ));
});

it('connects as the Kamal user on the Kamal port', function () {
    fakeServer(['*docker*logs*' => '']);

    $this->artisan('logs', ['--no-interaction' => true])->assertSuccessful();

    Process::assertRan(
        fn ($process) => (
            $process->command[0] === 'ssh'
            && in_array('guppi@203.0.113.10', $process->command, true)
            && in_array('2222', $process->command, true)
        ),
    );
});

it('explains when no container is running for the role', function () {
    fakeServer([
        '*docker*ps*--all*' => dockerContainers([dockerContainerLine([
            'state' => 'exited',
            'status' => 'Exited (1) 3 minutes ago',
        ])]),
    ]);

    $this
        ->artisan('logs', ['--no-interaction' => true])
        ->expectsOutputToContain('No web container is running in “qa”.')
        ->assertFailed();
});

it('ignores containers from other destinations', function () {
    fakeServer([
        '*docker*ps*--all*' => dockerContainers([dockerContainerLine(['destination' => ''])]),
    ]);

    $this
        ->artisan('logs', ['--no-interaction' => true])
        ->expectsOutputToContain('No web container is running in “qa”.')
        ->assertFailed();
});
