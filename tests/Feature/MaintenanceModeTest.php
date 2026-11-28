<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Process;

beforeEach(fn () => useProject());

it('goes down and prints a link that bypasses maintenance mode', function () {
    fakeServer([
        '*app.maintenance.driver*' => 'cache',
        '*app.url*' => 'https://qa.example.com',
        "*'down'*" => '',
    ]);

    $this
        ->artisan('down', ['--no-interaction' => true])
        ->expectsOutputToContain('“qa” is down for maintenance.')
        ->expectsOutputToContain('You can still browse it at https://qa.example.com/')
        ->doesntExpectOutputToContain('file maintenance driver')
        ->assertSuccessful();

    Process::assertRan(
        fn ($process) => preg_match("/'down' '--secret=[A-Za-z0-9]{32}'/", end($process->command)) === 1,
    );
});

it('warns when the file driver only takes one container down', function () {
    fakeServer([
        '*app.maintenance.driver*' => 'file',
        '*app.url*' => 'https://qa.example.com',
        "*'down'*" => '',
    ]);

    $this
        ->artisan('down', ['--no-interaction' => true])
        ->expectsOutputToContain('only one container goes down')
        ->assertSuccessful();
});

it('brings an environment back up', function () {
    fakeServer(["*'up'*" => '']);

    $this
        ->artisan('up', ['--no-interaction' => true])
        ->expectsOutputToContain('“qa” is up.')
        ->assertSuccessful();
});
