<?php

declare(strict_types=1);

use App\Data\Project;
use App\Enums\AccountProvider;
use App\Services\AccountService;
use App\Settings\UserSettings;
use Illuminate\Support\Facades\Artisan;

it('lists saved accounts without showing their tokens', function () {
    useProjectOnDisk([...exampleSettings(), 'accounts' => ['cloudflare' => 'acme']]);

    saveAccount('hetzner', 'acme', ['HCLOUD_TOKEN' => 'hetzner-token-that-is-long-abcd']);
    saveAccount('cloudflare', 'acme', ['CLOUDFLARE_API_TOKEN' => 'short', 'CLOUDFLARE_ACCOUNT_ID' => 'account-1']);
    saveAccount('cloudflare', 'other', ['CLOUDFLARE_API_TOKEN' => 'cloudflare-token-long-wxyz']);

    expect(Artisan::call('account:list'))->toBe(0);

    expect(Artisan::output())
        ->toContain('Hetzner Cloud API token ending abcd')
        ->toContain('Cloudflare account ID account-1')
        ->toContain('Cloudflare account ID missing')
        ->toContain('Uses it')
        ->not->toContain('short')
        ->not->toContain('hetzner-token');
});

it('lists accounts outside a project', function () {
    saveAccount('hetzner', 'acme', ['HCLOUD_TOKEN' => 'token']);

    $this
        ->artisan('account:list')
        ->expectsOutputToContain('Hetzner Cloud API token saved')
        ->doesntExpectOutputToContain('Uses it')
        ->assertSuccessful();
});

it('says when no accounts are saved', function () {
    $this
        ->artisan('account:list')
        ->expectsOutputToContain('No accounts are saved on this machine yet.')
        ->assertSuccessful();
});

it('switches the project to another account', function () {
    $project = useProjectOnDisk(exampleSettings());

    saveAccount('hetzner', 'acme', ['HCLOUD_TOKEN' => 'one']);
    saveAccount('hetzner', 'other', ['HCLOUD_TOKEN' => 'two']);

    $this
        ->artisan('account:use', ['provider' => 'hetzner', 'name' => 'other'])
        ->expectsOutputToContain('This project uses the “other” Hetzner account.')
        ->assertSuccessful();

    expect(Project::fromFile($project->settingsPath())->settings()['accounts'])->toBe(['hetzner' => 'other']);
});

it('refuses an account that is not saved', function () {
    useProjectOnDisk(exampleSettings());

    saveAccount('hetzner', 'acme', ['HCLOUD_TOKEN' => 'one']);

    $this
        ->artisan('account:use', ['provider' => 'hetzner', 'name' => 'missing'])
        ->expectsOutputToContain('No Hetzner account is called “missing”. Saved ones are “acme”.')
        ->assertFailed();
});

it('refuses a provider it does not know', function () {
    $this
        ->artisan('account:forget', ['provider' => 'aws', 'name' => 'acme'])
        ->expectsOutputToContain('“aws” is not a provider Guppi knows.')
        ->assertFailed();
});

it('adds an account by asking for its tokens', function () {
    $this
        ->artisan('account:add', ['provider' => 'cloudflare'])
        ->expectsQuestion('Name this Cloudflare account', 'acme')
        ->expectsQuestion('Cloudflare API token', 'new-token')
        ->expectsQuestion('Cloudflare account ID', 'account-1')
        ->expectsOutputToContain('Saved the “acme” Cloudflare account on this machine.')
        ->assertSuccessful();

    $contents = file_get_contents(UserSettings::accountsFolder() . '/cloudflare/acme.env');

    expect($contents)->toContain('CLOUDFLARE_API_TOKEN="new-token"')->toContain('CLOUDFLARE_ACCOUNT_ID="account-1"');
});

it('refuses to add an account whose name is taken', function () {
    saveAccount('hetzner', 'acme', ['HCLOUD_TOKEN' => 'one']);

    $this
        ->artisan('account:add', ['provider' => 'hetzner', 'name' => 'acme'])
        ->expectsOutputToContain('A Hetzner account called “acme” already exists.')
        ->assertFailed();
});

it('needs the token in the environment without a terminal', function () {
    putenv('HCLOUD_TOKEN');

    $this
        ->artisan('account:add', ['provider' => 'hetzner', 'name' => 'acme', '--no-interaction' => true])
        ->expectsOutputToContain('Guppi reads the Hetzner Cloud API token from HCLOUD_TOKEN')
        ->assertFailed();
});

it('saves a token from the environment without a terminal', function () {
    putenv('HCLOUD_TOKEN=from-the-environment');

    $this
        ->artisan('account:add', ['provider' => 'hetzner', 'name' => 'acme', '--no-interaction' => true])
        ->assertSuccessful();

    putenv('HCLOUD_TOKEN');

    expect(
        new AccountService()
            ->file(AccountProvider::Hetzner, 'acme')
            ->find('HCLOUD_TOKEN'),
    )
        ->toBe('from-the-environment');
});

it('replaces only the chosen tokens', function () {
    $path = saveAccount('cloudflare', 'acme', [
        'CLOUDFLARE_API_TOKEN' => 'old',
        'CLOUDFLARE_ACCOUNT_ID' => 'account-1',
    ]);

    $this
        ->artisan('account:token', ['provider' => 'cloudflare', 'name' => 'acme'])
        ->expectsQuestion('Which ones should be replaced?', ['CLOUDFLARE_API_TOKEN'])
        ->expectsQuestion('Cloudflare API token', 'new')
        ->assertSuccessful();

    expect(file_get_contents($path))->toContain('CLOUDFLARE_API_TOKEN="new"')->toContain('account-1');
});

it('renames an account and follows it in this project', function () {
    $project = useProjectOnDisk([...exampleSettings(), 'accounts' => ['hetzner' => 'acme']]);

    saveAccount('hetzner', 'acme', ['HCLOUD_TOKEN' => 'one']);

    $this
        ->artisan('account:rename', ['provider' => 'hetzner', 'from' => 'acme', 'to' => 'acme-oy'])
        ->expectsOutputToContain('Renamed the “acme” Hetzner account to “acme-oy”.')
        ->expectsOutputToContain('Updated guppi.yml to match.')
        ->expectsOutputToContain('Other projects that used “acme” need guppi account:use hetzner acme-oy.')
        ->assertSuccessful();

    expect(file_exists(UserSettings::accountsFolder() . '/hetzner/acme-oy.env'))->toBeTrue();
    expect(file_exists(UserSettings::accountsFolder() . '/hetzner/acme.env'))->toBeFalse();
    expect(Project::fromFile($project->settingsPath())->settings()['accounts'])->toBe(['hetzner' => 'acme-oy']);
});

it('refuses a new name Guppi cannot use', function () {
    saveAccount('hetzner', 'acme', ['HCLOUD_TOKEN' => 'one']);

    $this
        ->artisan('account:rename', ['provider' => 'hetzner', 'from' => 'acme', 'to' => '../elsewhere'])
        ->expectsOutputToContain('“../elsewhere” cannot be an account name.')
        ->assertFailed();

    expect(file_exists(UserSettings::accountsFolder() . '/hetzner/acme.env'))->toBeTrue();
});

it('forgets an account after asking', function () {
    useProjectOnDisk([...exampleSettings(), 'accounts' => ['hetzner' => 'acme']]);

    $path = saveAccount('hetzner', 'acme', ['HCLOUD_TOKEN' => 'one']);

    $this
        ->artisan('account:forget', ['provider' => 'hetzner', 'name' => 'acme'])
        ->expectsOutputToContain('This project uses it')
        ->expectsConfirmation('Forget the “acme” Hetzner account?', 'yes')
        ->expectsOutputToContain('Its tokens still work until you delete them in Hetzner.')
        ->assertSuccessful();

    expect(file_exists($path))->toBeFalse();
});

it('keeps an account when forgetting is declined', function () {
    $path = saveAccount('hetzner', 'acme', ['HCLOUD_TOKEN' => 'one']);

    $this
        ->artisan('account:forget', ['provider' => 'hetzner', 'name' => 'acme'])
        ->expectsConfirmation('Forget the “acme” Hetzner account?', 'no')
        ->assertFailed();

    expect(file_exists($path))->toBeTrue();
});

it('needs --force to forget an account without a terminal', function () {
    $path = saveAccount('hetzner', 'acme', ['HCLOUD_TOKEN' => 'one']);

    $this
        ->artisan('account:forget', ['provider' => 'hetzner', 'name' => 'acme', '--no-interaction' => true])
        ->expectsOutputToContain('Pass --force')
        ->assertFailed();

    $this
        ->artisan('account:forget', ['provider' => 'hetzner', 'name' => 'acme', '--force' => true])
        ->assertSuccessful();

    expect(file_exists($path))->toBeFalse();
});
