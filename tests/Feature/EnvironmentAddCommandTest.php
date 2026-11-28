<?php

declare(strict_types=1);

use App\Data\Project;
use Illuminate\Support\Facades\File;
use Symfony\Component\Yaml\Yaml;

beforeEach(function () {
    $this->project = useProjectOnDisk(exampleSettings());

    File::ensureDirectoryExists("{$this->project->root}/config");

    File::put("{$this->project->root}/config/deploy.yml", implode("\n", [
        'service: app',
        'volumes:',
        '  - app-storage:/app/storage/app',
        '  - /var/log/app:/app/logs',
        'env:',
        '  clear:',
        '    DB_HOST: app-mysql',
        '    APP_NAME: app',
        'accessories:',
        '  mysql:',
        '    port: "127.0.0.1:3306:3306"',
        '',
    ]));
});

it('adds an environment with its own Kamal destination', function () {
    File::ensureDirectoryExists("{$this->project->root}/.kamal");
    File::put("{$this->project->root}/.kamal/secrets", "APP_KEY=\$APP_KEY\n");

    $this
        ->artisan('environment:add')
        ->expectsQuestion('Environment name', 'staging')
        ->expectsQuestion('Branches that deploy to it', 'staging, hotfix/*')
        ->expectsConfirmation('Ask before anything changes “staging”?', 'no')
        ->expectsOutputToContain('Created config/deploy.staging.yml.')
        ->expectsOutputToContain('Copied .kamal/secrets to .kamal/secrets.staging')
        ->expectsOutputToContain('Give the mysql accessory its own port in config/deploy.staging.yml')
        ->expectsQuestion('Domain it answers on', '')
        ->expectsOutputToContain('Run guppi domain:add -e staging before you deploy it')
        ->assertSuccessful();

    $environment = Project::fromFile($this->project->settingsPath())->environment('staging');

    expect($environment->destination)
        ->toBe('staging')
        ->and($environment->isProtected())
        ->toBeFalse()
        ->and($environment->deploysFromBranch('hotfix/basket'))
        ->toBeTrue();

    expect(Yaml::parseFile("{$this->project->root}/config/deploy.staging.yml"))->toBe([
        'service' => 'app-staging',
        'volumes' => ['app-storage-staging:/app/storage/app', '/var/log/app:/app/logs'],
        'env' => ['clear' => ['DB_HOST' => 'app-staging-mysql']],
    ]);

    expect(File::get("{$this->project->root}/.kamal/secrets.staging"))->toBe("APP_KEY=\$APP_KEY\n");
});

it('adds a protected environment without asking', function () {
    $this
        ->artisan('environment:add', [
            'name' => 'demo',
            '--branch' => ['demo'],
            '--protected' => true,
            '--no-interaction' => true,
        ])
        ->assertSuccessful();

    expect(Yaml::parseFile($this->project->settingsPath())['environments']['demo'])->toBe([
        'destination' => 'demo',
        'protected' => true,
        'branch' => 'demo',
    ]);
});

it('keeps a destination file that already exists', function () {
    File::put("{$this->project->root}/config/deploy.demo.yml", "service: mine\n");

    $this->artisan('environment:add', ['name' => 'demo', '--no-interaction' => true])->assertSuccessful();

    expect(File::get("{$this->project->root}/config/deploy.demo.yml"))->toBe("service: mine\n");
});

it('refuses a name that is taken', function () {
    $this
        ->artisan('environment:add', ['name' => 'qa', '--no-interaction' => true])
        ->expectsOutputToContain('“qa” already exists.')
        ->assertFailed();
});

it('reads a deploy.yml that uses ERB and rewrites accessory hosts inside URLs', function () {
    File::put("{$this->project->root}/config/deploy.yml", implode("\n", [
        'service: app',
        '<% server = ENV.fetch("KAMAL_SERVER") %>',
        'servers:',
        '  web:',
        '    hosts:',
        '      - <%= server %>',
        'env:',
        '  clear:',
        '    REDIS_URL: redis://app-redis:6379',
        '    OTHER: app-redis-replica',
        'accessories:',
        '  redis:',
        '    image: redis',
        '  mysql:',
        '    volumes:',
        '      - app-mysql-data:/var/lib/mysql',
        '',
    ]));

    $this->artisan('environment:add', ['name' => 'demo', '--no-interaction' => true])->assertSuccessful();

    expect(Yaml::parseFile("{$this->project->root}/config/deploy.demo.yml"))->toBe([
        'service' => 'app-demo',
        'env' => ['clear' => ['REDIS_URL' => 'redis://app-demo-redis:6379']],
        'accessories' => ['mysql' => ['volumes' => ['app-mysql-data-demo:/var/lib/mysql']]],
    ]);
});

it('refuses to guess when deploy.yml cannot be read', function () {
    File::put("{$this->project->root}/config/deploy.yml", "service: [app\n");

    $this
        ->artisan('environment:add', ['name' => 'demo', '--no-interaction' => true])
        ->expectsOutputToContain('Guppi could not read config/deploy.yml')
        ->assertFailed();

    expect(File::exists("{$this->project->root}/config/deploy.demo.yml"))
        ->toBeFalse()
        ->and(Project::fromFile($this->project->settingsPath())->environments()->has('demo'))
        ->toBeFalse();
});
