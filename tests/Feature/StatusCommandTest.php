<?php

declare(strict_types=1);

beforeEach(fn () => useProject());

it('shows the roles, the server and the queues', function () {
    fakeServer([
        '*docker*ps*--all*' => dockerContainers([
            dockerContainerLine(),
            dockerContainerLine([
                'name' => 'app-queue-qa-abc123def4567890',
                'role' => 'queue',
                'state' => 'restarting',
                'status' => 'Restarting (1) 5 seconds ago',
            ]),
        ]),
        '*df -Pk*' => implode("\n", [
            '/dev/sda1 78425224 32938594 41477800 45% /',
            'Mem:      8000000     5000000     500000     1000     2500000     2000000',
            '0.42 0.38 0.30 1/412 12345',
        ]),
        '*queue:monitor*' => json_encode([
            [
                'connection' => 'redis',
                'queue' => 'default',
                'size' => 2,
                'pending' => 2,
                'delayed' => 0,
                'reserved' => 0,
                'oldest_pending' => null,
            ],
        ]),
        '*queue:failed*' => '[]',
    ]);

    $this
        ->artisan('status', ['--no-interaction' => true])
        ->expectsOutputToContain('qa · app on 203.0.113.10')
        ->expectsOutputToContain('│ queue │ Restarting │ abc123def456 │ 2 hours ago (27 Nov, 14:00) │')
        ->expectsOutputToContain('45% used, 39.6 GB free')
        ->expectsOutputToContain('2 jobs waiting')
        ->assertSuccessful();
});
