<?php

declare(strict_types=1);

use App\Data\Project;
use App\Enums\AccountProvider;
use App\Services\ScaffoldService;
use App\Settings\UserSettings;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    $this->previousDirectory = getcwd();

    $this->root = temporaryProjectRoot();

    File::deleteDirectory("{$this->root}/config");

    chdir($this->root);

    Process::fake([
        '*check-ignore*' => Process::result(exitCode: 1),
        '*symbolic-ref*' => Process::result(output: "main\n"),
        '*' => Process::result(),
    ]);
});

afterEach(function () {
    chdir($this->previousDirectory);
});

it('sets up a static site with Kamal, and keeps the token for every project', function () {
    File::put("{$this->root}/index.html", '<h1>Hello</h1>');
    File::put("{$this->root}/.gitignore", "/vendor\n");

    $this
        ->artisan('init')
        ->expectsQuestion('Project name', 'Test Server')
        ->expectsQuestion('Name this Hetzner account', 'haztakki')
        ->expectsQuestion('Hetzner Cloud API token', 'hetzner-token')
        ->expectsOutputToContain('Created config/deploy.yml, Dockerfile, .dockerignore and guppi.yml.')
        ->expectsOutputToContain('Started a git repository')
        ->expectsOutputToContain('Next, run guppi server:create')
        ->assertSuccessful();

    $project = Project::fromFile("{$this->root}/guppi.yml");

    expect($project->name())->toBe('test-server');
    expect($project->server()->name)->toBeNull();
    expect($project->environment('production')->isProtected())->toBeTrue();

    expect(File::get("{$this->root}/config/deploy.yml"))
        ->toContain("service: test-server\n")
        ->toContain("image: test-server\n")
        ->toContain('- ' . ScaffoldService::placeholderHost())
        ->toContain("user: guppi\n")
        ->toContain("path: /\n");

    expect(File::get("{$this->root}/Dockerfile"))->toContain('nginx');
    expect(File::get("{$this->root}/.dockerignore"))->toContain(".env*\n")->not->toContain("config\n");

    $accountFile = UserSettings::accountsFolder() . '/hetzner/haztakki.env';

    expect(File::get($accountFile))->toBe("HCLOUD_TOKEN=\"hetzner-token\"\n");
    expect(fileperms($accountFile) & 0777)->toBe(0600);
    expect(Project::fromFile("{$this->root}/guppi.yml")->accountName(AccountProvider::Hetzner))
        ->toBe('haztakki');
    expect(File::exists("{$this->root}/.env.guppi"))->toBeFalse();
    expect(File::get("{$this->root}/.gitignore"))->toBe("/vendor\n.env.guppi\n");

    Process::assertRan(fn ($process) => $process->command === ['git', 'init', '--quiet', '--initial-branch=main']);
});

it('offers the account already saved on this machine', function () {
    saveAccount('hetzner', 'haztakki', ['HCLOUD_TOKEN' => 'saved']);

    $this
        ->artisan('init', ['--name' => 'example'])
        ->expectsChoice('Which Hetzner account does this project use?', 'haztakki', [
            'haztakki' => 'haztakki',
            ' new' => 'Add another account',
        ])
        ->expectsOutputToContain('This project uses the “haztakki” Hetzner account.')
        ->assertSuccessful();

    expect(File::get("{$this->root}/guppi.yml"))->toContain("accounts:\n  hetzner: haztakki");
});

it('asks which account to use when several are saved', function () {
    saveAccount('hetzner', 'haztakki', ['HCLOUD_TOKEN' => 'one']);
    saveAccount('hetzner', 'picture-perfect-print', ['HCLOUD_TOKEN' => 'two']);

    $this
        ->artisan('init', ['--name' => 'example'])
        ->expectsChoice('Which Hetzner account does this project use?', 'picture-perfect-print', [
            'haztakki' => 'haztakki',
            'picture-perfect-print' => 'picture-perfect-print',
            ' new' => 'Add another account',
        ])
        ->assertSuccessful();

    expect(Project::fromFile("{$this->root}/guppi.yml")->accountName(AccountProvider::Hetzner))
        ->toBe('picture-perfect-print');
});

it('adds another account when asked', function () {
    saveAccount('hetzner', 'haztakki', ['HCLOUD_TOKEN' => 'one']);
    saveAccount('hetzner', 'picture-perfect-print', ['HCLOUD_TOKEN' => 'two']);

    $this
        ->artisan('init', ['--name' => 'example'])
        ->expectsChoice('Which Hetzner account does this project use?', ' new', [
            'haztakki' => 'haztakki',
            'picture-perfect-print' => 'picture-perfect-print',
            ' new' => 'Add another account',
        ])
        ->expectsQuestion('Name this Hetzner account', 'other-company')
        ->expectsQuestion('Hetzner Cloud API token', 'three')
        ->assertSuccessful();

    expect(File::get(UserSettings::accountsFolder() . '/hetzner/other-company.env'))->toBe("HCLOUD_TOKEN=\"three\"\n");
});

it('keeps an existing Kamal setup and asks for a Dockerfile', function () {
    File::ensureDirectoryExists("{$this->root}/config");
    File::put("{$this->root}/config/deploy.yml", "service: mine\n");
    File::makeDirectory("{$this->root}/.git");

    $this
        ->artisan('init', ['--name' => 'example', '--no-interaction' => true])
        ->expectsOutputToContain('Created guppi.yml.')
        ->expectsOutputToContain('Add a Dockerfile')
        ->assertSuccessful();

    expect(File::get("{$this->root}/config/deploy.yml"))->toBe("service: mine\n");

    Process::assertDidntRun(fn ($process) => in_array('init', (array) $process->command, true));
});

it('does not ignore the secrets file twice', function () {
    File::put("{$this->root}/.gitignore", ".env.guppi\n");

    Process::fake(['*check-ignore*' => Process::result(), '*' => Process::result()]);

    $this->artisan('init', ['--name' => 'example', '--no-interaction' => true])->assertSuccessful();

    expect(File::get("{$this->root}/.gitignore"))->toBe(".env.guppi\n");
});

it('refuses to replace an existing guppi.yml', function () {
    File::put("{$this->root}/guppi.yml", 'name: mine');

    $this
        ->artisan('init', ['--name' => 'example'])
        ->expectsOutputToContain('already has a guppi.yml')
        ->assertFailed();

    expect(File::get("{$this->root}/guppi.yml"))->toBe('name: mine');
});

it('deploys production from the branch the repository already uses', function () {
    File::makeDirectory("{$this->root}/.git");

    Process::fake(['*symbolic-ref*' => Process::result(output: "master\n")]);

    $this->artisan('init', ['--name' => 'example', '--no-interaction' => true])->assertSuccessful();

    expect(Project::fromFile("{$this->root}/guppi.yml")->environment('production')->deploysFromBranch('master'))
        ->toBeTrue();
});
