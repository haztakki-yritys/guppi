<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Process;

function projectWithKamalConfig(): string
{
    $root = sys_get_temp_dir() . '/guppi-doctor-' . uniqid();

    TemporaryFolders::remember($root);

    mkdir("{$root}/config", recursive: true);

    touch("{$root}/config/deploy.yml");

    touch("{$root}/config/deploy.qa.yml");

    return $root;
}

it('passes when everything is in place', function () {
    useProject(root: projectWithKamalConfig());

    fakeServer([
        "'kamal' 'version'" => '2.12.0',
        "'ssh' '-V'" => '',
        "'git' '--version'" => 'git version 2.49.0',
        "'age' '--version'" => 'v1.2.1',
        "'zstd' '--version'" => 'v1.5.6',
        '*command -v ssh-keygen*' => '/usr/bin/ssh-keygen',
        '*git*fetch*' => '',
        '*rev-list*--count*' => '0',
        '*gh*release*view*' => 'v1.0.0',
        '*docker*version*' => '28.0.1',
    ]);

    $this
        ->artisan('doctor')
        ->expectsOutputToContain('Guppi is up to date')
        ->expectsOutputToContain('qa can be reached and runs Docker')
        ->assertSuccessful();
});

it('fails when a server cannot be reached', function () {
    useProject(root: projectWithKamalConfig());

    fakeServer([
        "'kamal' 'version'" => '2.12.0',
        "'ssh' '-V'" => '',
        "'git' '--version'" => 'git version 2.49.0',
        "'age' '--version'" => 'v1.2.1',
        "'zstd' '--version'" => 'v1.5.6',
        '*command -v ssh-keygen*' => '/usr/bin/ssh-keygen',
        '*git*fetch*' => '',
        '*rev-list*--count*' => '0',
        '*gh*release*view*' => 'v1.0.0',
        '*docker*version*' => Process::result(errorOutput: 'Connection timed out', exitCode: 255),
    ]);

    $this->artisan('doctor')->assertFailed();
});

it('fails when the project has no Kamal config', function () {
    $root = sys_get_temp_dir() . '/guppi-without-kamal-' . uniqid();

    TemporaryFolders::remember($root);

    mkdir($root);

    useProject(root: $root);

    fakeServer([
        "'kamal' 'version'" => '2.12.0',
        "'ssh' '-V'" => '',
        "'git' '--version'" => 'git version 2.49.0',
        "'age' '--version'" => 'v1.2.1',
        "'zstd' '--version'" => 'v1.5.6',
        '*command -v ssh-keygen*' => '/usr/bin/ssh-keygen',
        '*git*fetch*' => '',
        '*rev-list*--count*' => '0',
        '*gh*release*view*' => 'v1.0.0',
        '*docker*version*' => '28.0.1',
    ]);

    $this->artisan('doctor')->assertFailed();
});
