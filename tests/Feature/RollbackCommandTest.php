<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Process;

beforeEach(fn () => useProject());

it('offers the earlier releases to go back to', function () {
    fakeServer([
        '*docker*ps*--all*' => dockerContainers([
            dockerContainerLine(),
            dockerContainerLine([
                'name' => 'app-web-qa-0ld0ld0ld0ld0ld0',
                'image' => 'ghcr.io/example/app:0ld0ld0ld0ld0ld0',
                'state' => 'exited',
                'status' => 'Exited (0) 2 hours ago',
                'created' => '2026-11-26 14:00:00 +0000 UTC',
            ]),
        ]),
        '*kamal* *rollback*' => '',
    ]);

    $this
        ->artisan('rollback')
        ->expectsChoice('Which environment?', 'qa', ['production', 'qa'])
        ->expectsChoice('Which release?', '0ld0ld0ld0ld0ld0', [
            '0ld0ld0ld0ld0ld0' => '0ld0ld0ld0ld, deployed 1 day ago (26 Nov, 16:00)',
        ])
        ->expectsOutputToContain('“qa” is back on 0ld0ld0ld0ld0ld0.')
        ->assertSuccessful();

    Process::assertRan(
        fn ($process) => $process->command === ['kamal', 'rollback', '0ld0ld0ld0ld0ld0', '--destination', 'qa'],
    );
});

it('says when there is nothing to go back to', function () {
    fakeServer();

    $this
        ->artisan('rollback', ['--no-interaction' => true])
        ->expectsOutputToContain('“qa” has no earlier releases to go back to.')
        ->assertFailed();
});
