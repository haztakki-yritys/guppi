<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Process;

it('updates a git checkout and shows the new version', function () {
    Process::fake([
        '*git*describe*' => Process::sequence()->push(Process::result("v1.0.0\n"))->push(Process::result("v1.1.0\n")),
        '*git*pull*' => Process::result(),
        '*composer*install*' => Process::result(),
    ]);

    $this
        ->artisan('update')
        ->expectsOutputToContain('Updated Guppi from v1.0.0 to v1.1.0.')
        ->assertSuccessful();

    Process::assertRan(fn ($process) => $process->command === ['git', 'pull', '--ff-only']);
});

it('stops when the code cannot be pulled', function () {
    Process::fake([
        '*git*describe*' => Process::result("v1.0.0\n"),
        '*git*pull*' => Process::result(errorOutput: 'Not possible to fast-forward, aborting.', exitCode: 128),
    ]);

    $this
        ->artisan('update')
        ->expectsOutputToContain('The update stopped because git pull failed. Not possible to fast-forward, aborting.')
        ->assertFailed();

    Process::assertNotRan(fn ($process) => in_array('composer', (array) $process->command, true));
});
