<?php

declare(strict_types=1);

use App\Commands\ArtisanCommand;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Console\Input\ArgvInput;

beforeEach(fn () => useProject());

it('runs Artisan in the running web container', function () {
    fakeServer(['*docker*exec*' => streamedOutput('Migrated')]);

    $this
        ->artisan('artisan', ['arguments' => ['migrate:status'], '--no-interaction' => true])
        ->expectsOutputToContain('Migrated')
        ->assertSuccessful();

    Process::assertRan(fn ($process) => str_ends_with(
        end($process->command),
        "'docker' 'exec' 'app-web-qa-abc123def4567890' 'php' 'artisan' 'migrate:status'",
    ));
});

it('opens Tinker for the console', function () {
    fakeServer(['*docker*exec*' => '']);

    $this->artisan('console', ['--no-interaction' => true])->assertSuccessful();

    Process::assertRan(fn ($process) => str_ends_with(end($process->command), "'php' 'artisan' 'tinker'"));
});

it('opens a shell in the chosen role', function () {
    fakeServer([
        '*docker*ps*--all*' => dockerContainers([
            dockerContainerLine(),
            dockerContainerLine(['name' => 'app-queue-qa-abc123def4567890', 'role' => 'queue']),
        ]),
        '*docker*exec*' => '',
    ]);

    $this->artisan('shell', ['role' => 'queue', '--no-interaction' => true])->assertSuccessful();

    Process::assertRan(fn ($process) => str_ends_with(
        end($process->command),
        "'docker' 'exec' 'app-queue-qa-abc123def4567890' 'sh'",
    ));
});

it('asks before running Artisan on a protected environment', function () {
    fakeServer();

    $this
        ->artisan('artisan', ['arguments' => ['migrate', '--force'], '-e' => 'production', '--no-interaction' => true])
        ->expectsOutputToContain('Pass --force to run Artisan without a prompt.')
        ->assertFailed();
});

it('reads only a --force that comes before the Artisan command as Guppi’s', function () {
    $command = new ArtisanCommand;

    $command->setLaravel(app());

    $input = new ArgvInput([
        'guppi',
        'artisan',
        '-e',
        'production',
        'migrate',
        '--force',
    ]);

    $input->bind($command->getDefinition());

    (fn () => $this->input = $input)->call($command);

    expect((fn () => $this->wasForced())->call($command))->toBeFalse();
});
