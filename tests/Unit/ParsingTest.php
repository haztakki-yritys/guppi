<?php

declare(strict_types=1);

use App\Data\Container;
use App\Data\FailedJob;
use App\Data\KamalConfiguration;
use App\Data\LogLine;
use App\Data\ServerHealth;
use App\Support\LineSplitter;

it('reads the settings Kamal prints', function () {
    $configuration = KamalConfiguration::fromKamalOutput(kamalConfigOutput('f00d'));

    expect($configuration->service)
        ->toBe('app')
        ->and($configuration->roles)
        ->toBe(['web', 'queue'])
        ->and($configuration->primaryHost)
        ->toBe('203.0.113.10')
        ->and($configuration->sshUser)
        ->toBe('guppi')
        ->and($configuration->sshPort)
        ->toBe(2222)
        ->and($configuration->version)
        ->toBe('f00d');
});

it('reads a container from Docker', function () {
    $container = Container::fromDockerDetails(json_decode(dockerContainerLine([
        'status' => 'Up 5 minutes (unhealthy)',
    ]), true));

    expect($container->role)
        ->toBe('web')
        ->and($container->version)
        ->toBe('abc123def4567890')
        ->and($container->shortVersion())
        ->toBe('abc123def456')
        ->and($container->createdAt->toIso8601String())
        ->toBe('2026-11-27T12:00:00+00:00')
        ->and($container->isRunning())
        ->toBeTrue()
        ->and($container->isHealthy())
        ->toBeFalse();
});

it('reads the timestamp Docker adds to log lines', function () {
    $line = LogLine::fromDockerLine('2026-11-27T13:45:10.123456789Z [info] Order placed');

    expect($line->loggedAt->toIso8601String())
        ->toBe('2026-11-27T13:45:10+00:00')
        ->and($line->message)
        ->toBe('[info] Order placed')
        ->and($line->contains('ORDER'))
        ->toBeTrue();
});

it('keeps log lines without a timestamp', function () {
    $line = LogLine::fromDockerLine('plain output');

    expect($line->loggedAt)->toBeNull()->and($line->message)->toBe('plain output');
});

it('joins lines that arrive in pieces', function () {
    $splitter = new LineSplitter;

    expect($splitter->push("first\nsec"))
        ->toBe(['first'])
        ->and($splitter->push("ond\nthi"))
        ->toBe(['second'])
        ->and($splitter->flush())
        ->toBe(['thi']);
});

it('reads failed jobs with and without a uuid column', function (array $row) {
    $job = FailedJob::fromListedRow($row);

    expect($job->id)
        ->toBe('7')
        ->and($job->connection)
        ->toBe('redis')
        ->and($job->job)
        ->toBe('App\\Jobs\\SendInvoice')
        ->and($job->queue)
        ->toBe('default')
        ->and($job->failedAt->toIso8601String())
        ->toBe('2026-11-27T13:00:00+00:00');
})
    ->with([
        'with uuid' => [[7, '0b3c', 'redis', 'App\\Jobs\\SendInvoice', 'default', '2026-11-27 13:00:00']],
        'without uuid' => [[7, 'redis', 'App\\Jobs\\SendInvoice', 'default', '2026-11-27 13:00:00']],
    ]);

it('reads disk, memory and load from the server', function () {
    $health = ServerHealth::fromOutput(implode("\n", [
        '/dev/sda1 78425224 32938594 41477800 45% /',
        'Mem:      8000000     5000000     500000     1000     2500000     2000000',
        '0.42 0.38 0.30 1/412 12345',
    ]));

    expect($health->diskUsedPercentage)
        ->toBe(45)
        ->and($health->diskFreeForHumans())
        ->toBe('39.6 GB')
        ->and($health->memoryUsedPercentage)
        ->toBe(75)
        ->and($health->loadAverage)
        ->toBe(0.42);
});
