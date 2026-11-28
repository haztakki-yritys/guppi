<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Process;

beforeEach(fn () => useProject());

it('uses the default environment when none is given', function () {
    fakeServer(['*kamal* *deploy*' => 'Finished all in 42 seconds']);

    $this
        ->artisan('deploy', ['--no-interaction' => true])
        ->expectsOutputToContain('Deployed to “qa”.')
        ->assertSuccessful();

    Process::assertRan(fn ($process) => $process->command === ['kamal', 'deploy', '--destination', 'qa']);
});

it('asks for the environment when there are several', function () {
    fakeServer(['*kamal* *deploy*' => '']);

    $this
        ->artisan('deploy')
        ->expectsChoice('Which environment?', 'qa', ['production', 'qa'])
        ->assertSuccessful();
});

it('makes you type the name of a protected environment', function () {
    fakeServer(['*kamal* *deploy*' => '']);

    $this
        ->artisan('deploy', ['--environment' => 'production'])
        ->expectsQuestion('Type “production” to deploy', 'production')
        ->expectsOutputToContain('Deployed to “production”.')
        ->assertSuccessful();

    Process::assertRan(fn ($process) => $process->command === ['kamal', 'deploy']);
});

it('refuses a protected environment without a prompt unless forced', function () {
    fakeServer();

    $this
        ->artisan('deploy', ['-e' => 'production', '--no-interaction' => true])
        ->expectsOutputToContain('“production” is protected. Pass --force to deploy without a prompt.')
        ->assertFailed();

    Process::assertNotRan(fn ($process) => in_array('deploy', (array) $process->command, true));
});

it('deploys a protected environment when forced', function () {
    fakeServer(['*kamal* *deploy*' => '']);

    $this->artisan('deploy', ['-e' => 'production', '--force' => true, '--no-interaction' => true])
        ->assertSuccessful();
});

it('points out that --env belongs to Laravel Zero', function () {
    fakeServer();

    $this
        ->artisan('deploy', ['--env' => 'qa'])
        ->expectsOutputToContain('Use --environment or -e to choose an environment.')
        ->assertFailed();
});

it('explains an unknown environment', function () {
    fakeServer();

    $this
        ->artisan('deploy', ['-e' => 'staging'])
        ->expectsOutputToContain('There is no environment called “staging”.')
        ->assertFailed();
});

it('passes on a failed deploy', function () {
    fakeServer(['*kamal* *deploy*' => Process::result(errorOutput: 'Health check failed', exitCode: 1)]);

    $this
        ->artisan('deploy', ['--no-interaction' => true])
        ->doesntExpectOutputToContain('Deployed to')
        ->assertFailed();
});

it('asks for a commit before deploying', function () {
    fakeServer(['*git*rev-parse*' => Process::describe()->exitCode(1)]);

    $this
        ->artisan('deploy', ['-e' => 'qa'])
        ->expectsOutputToContain('Kamal labels each release with a git commit')
        ->assertFailed();

    Process::assertNotRan(fn ($process) => $process->command === ['kamal', 'deploy', '--destination', 'qa']);
});
