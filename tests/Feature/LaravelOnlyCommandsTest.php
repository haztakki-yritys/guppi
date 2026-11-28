<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;

beforeEach(function () {
    $settings = exampleSettings();

    unset($settings['laravel']);

    useProjectOnDisk($settings);
});

it('refuses Artisan commands in a project that is not Laravel', function (string $command) {
    $this
        ->artisan($command, ['-e' => 'qa'])
        ->expectsOutputToContain('“example” is not a Laravel app, so it has no Artisan.')
        ->assertFailed();
})
    ->with(['console', 'queue', 'down', 'up']);

it('hides Artisan commands from the list in a project that is not Laravel', function () {
    expect(Artisan::all()['console']->isHidden())->toBeTrue();
    expect(Artisan::all()['status']->isHidden())->toBeFalse();
});
