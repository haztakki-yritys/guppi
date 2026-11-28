<?php

declare(strict_types=1);

use App\Data\Project;
use App\Exceptions\InvalidProjectSettingsException;
use App\Exceptions\ProjectNotFoundException;
use App\Exceptions\UnknownEnvironmentException;

it('finds guppi.yml in a folder above the current one', function () {
    $root = sys_get_temp_dir() . '/guppi-project-' . uniqid();

    TemporaryFolders::remember($root);

    mkdir("{$root}/app/Models", recursive: true);

    file_put_contents("{$root}/guppi.yml", "environments:\n  production:\n    protected: true\n");

    $project = Project::discover("{$root}/app/Models");

    expect($project->root)->toBe($root)->and($project->environment('production')->isProtected())->toBeTrue();
});

it('explains when there is no guppi.yml', function () {
    Project::discover(sys_get_temp_dir());
})
    ->throws(ProjectNotFoundException::class);

it('needs at least one environment', function () {
    Project::fromSettings('/projects/app', []);
})
    ->throws(InvalidProjectSettingsException::class);

it('rejects a default that is not an environment', function () {
    Project::fromSettings('/projects/app', ['default' => 'staging', 'environments' => ['production' => null]]);
})
    ->throws(InvalidProjectSettingsException::class);

it('names the known environments when one is missing', function () {
    useProject()->environment('staging');
})
    ->throws(UnknownEnvironmentException::class, 'This project has “production” and “qa”.');

it('uses the only environment as the default', function () {
    $project = Project::fromSettings('/projects/app', ['environments' => ['production' => null]]);

    expect($project->defaultEnvironment()->name)->toBe('production');
});

it('has no default when several environments are listed without one', function () {
    $project = Project::fromSettings('/projects/app', ['environments' => ['production' => null, 'qa' => null]]);

    expect($project->defaultEnvironment())->toBeNull();
});

it('falls back to the web role and the default queue', function () {
    $project = Project::fromSettings('/projects/app', ['environments' => ['production' => null]]);

    expect($project->laravelRole())->toBe('web')->and($project->queues())->toBe(['default']);
});

it('passes the destination to Kamal', function () {
    $project = useProject();

    expect($project->environment('qa')->kamalDestinationArguments())
        ->toBe(['--destination', 'qa'])
        ->and($project->environment('production')->kamalDestinationArguments())
        ->toBe([]);
});
