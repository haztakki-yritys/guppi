<?php

declare(strict_types=1);

use App\Data\Project;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Yaml\Yaml;

beforeEach(function () {
    $this->project = useProjectOnDisk(exampleSettings());

    writeSecrets($this->project, ['CLOUDFLARE_API_TOKEN' => 'cloudflare-token', 'CLOUDFLARE_ACCOUNT_ID' => 'account']);
});

it('adds, updates and removes Access applications to match guppi.yml', function () {
    $this->artisan('access:add', ['name' => 'Previews', 'address' => '*-preview.example.com'])->assertSuccessful();

    Http::fake([
        'api.cloudflare.com/client/v4/accounts/account/access/apps?per_page=100&page=1' => Http::response([
            'result' => [
                [
                    'id' => 'a1',
                    'name' => 'Guppi · example · Admin',
                    'domain' => 'example.com/admin',
                    'type' => 'self_hosted',
                ],
                [
                    'id' => 'a2',
                    'name' => 'Guppi · example · Old',
                    'domain' => 'old.example.com',
                    'type' => 'self_hosted',
                ],
                [
                    'id' => 'a4',
                    'name' => 'Guppi · other-project · Admin',
                    'domain' => 'other.example.com/admin',
                    'type' => 'self_hosted',
                ],
                [
                    'id' => 'a3',
                    'name' => 'Someone else’s app',
                    'domain' => 'other.example.com',
                    'type' => 'self_hosted',
                ],
            ],
        ]),
        'api.cloudflare.com/client/v4/accounts/account/access/policies?per_page=100&page=1' => Http::response([
            'result' => [
                ['id' => 'p1', 'name' => 'Guppi · example · People'],
            ],
        ]),
        'api.cloudflare.com/client/v4/accounts/account/access/policies' => Http::response(['result' => ['id' => 'p2']]),
        '*' => Http::response(['success' => true]),
    ]);

    $this
        ->artisan('access:apply')
        ->expectsOutputToContain('Cloudflare Access matches guppi.yml.')
        ->assertSuccessful();

    Http::assertSent(
        fn (Request $request) => (
            $request->method() === 'POST'
            && $request['name'] === 'Guppi · example · Previews'
            && $request['domain'] === '*-preview.example.com'
            && $request['type'] === 'self_hosted'
            && $request['policies'] === [['id' => 'p1', 'precedence' => 1]]
        ),
    );

    Http::assertSent(
        fn (Request $request) => (
            $request->method() === 'PUT'
            && str_ends_with($request->url(), '/access/policies/p1')
            && $request['include'] === [['email_domain' => ['domain' => 'example.com']]]
        ),
    );

    Http::assertSent(
        fn (Request $request) => (
            $request->method() === 'POST'
            && str_ends_with($request->url(), '/access/policies')
            && $request['decision'] === 'non_identity'
        ),
    );

    Http::assertSent(
        fn (Request $request) => $request->method() === 'PUT' && str_ends_with($request->url(), '/access/apps/a1'),
    );

    Http::assertSent(
        fn (Request $request) => $request->method() === 'DELETE' && str_ends_with($request->url(), '/access/apps/a2'),
    );

    Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/access/apps/a3'));

    Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/access/apps/a4'));
});

it('needs someone allowed before protecting anything', function () {
    $this
        ->artisan('access:people')
        ->expectsQuestion('Email addresses that may sign in', '')
        ->expectsQuestion('Email domains whose addresses may all sign in', '')
        ->assertSuccessful();

    Http::fake();

    $this
        ->artisan('access:apply')
        ->expectsOutputToContain('Choose who may sign in first')
        ->assertFailed();

    Http::assertNothingSent();
});

it('adds and removes people without touching the rest', function () {
    $this
        ->artisan('access:people', ['--email' => ['New@Example.com'], '--remove-domain' => ['example.com']])
        ->assertSuccessful();

    $access = Project::fromFile($this->project->settingsPath())->access();

    expect($access->emails)->toBe(['new@example.com']);
    expect($access->emailDomains)->toBe([]);
});

it('removes an address from guppi.yml', function () {
    $this->artisan('access:remove', ['name' => 'Admin'])->assertSuccessful();

    expect(Project::fromFile($this->project->settingsPath())->access()->applications)->toBe([]);
});

it('prints the environment a branch deploys to', function () {
    $this
        ->artisan('ci:environment', ['branch' => 'release/2026-12'])
        ->expectsOutput('qa')
        ->assertSuccessful();
});

it('prints nothing for a branch that deploys nowhere', function () {
    $this
        ->artisan('ci:environment', ['branch' => 'feature/checkout'])
        ->doesntExpectOutputToContain('qa')
        ->assertSuccessful();
});

it('creates the database, deploys and seeds a new preview', function () {
    fakeServer([
        '*SHOW TABLES FROM*' => '',
        '*guppi_seeded*' => '',
        '*docker*ps*--all*' => dockerContainers([dockerContainerLine([
            'name' => 'app-preview-feature-checkout-web-abc',
            'destination' => 'preview',
        ])]),
        '*printenv*MYSQL_USER*' => 'app',
        '*CREATE DATABASE*' => '',
        '*GRANT ALL*' => '',
        '*kamal* *deploy*' => streamedOutput('Finished all in 40 seconds'),
        '*docker*exec*db:seed*' => streamedOutput('Seeding database'),
    ]);

    $this
        ->artisan('preview:deploy', ['name' => 'Feature/Checkout'])
        ->expectsOutputToContain('The preview is at https://feature-checkout-preview.example.com')
        ->assertSuccessful();

    Process::assertRan(
        fn ($process) => (
            $process->command === ['kamal', 'deploy', '--destination', 'preview']
            && $process->environment['GUPPI_PREVIEW_DATABASE'] === 'preview_feature_checkout'
        ),
    );

    Process::assertRan(fn ($process) => str_contains(end($process->command), 'CREATE TABLE IF NOT EXISTS'));

    Process::assertRan(fn ($process) => str_contains(
        end($process->command),
        "GRANT ALL PRIVILEGES ON `preview_feature_checkout`.* TO '\\''app'\\''@'\\''%'\\'';",
    ));

    Process::assertRan(fn ($process) => str_contains(
        end($process->command),
        "'db:seed' '--class=DevelopmentSeeder' '--force'",
    ));
});

it('does not seed a preview again', function () {
    fakeServer([
        '*SHOW TABLES FROM*' => 'guppi_seeded',
        '*CREATE DATABASE*' => '',
        '*printenv*MYSQL_USER*' => 'app',
        '*GRANT ALL*' => '',
        '*kamal* *deploy*' => streamedOutput(''),
    ]);

    $this->artisan('preview:deploy', ['name' => 'feature-checkout'])->assertSuccessful();

    Process::assertNotRan(fn ($process) => str_contains(implode(' ', $process->command), 'db:seed'));
});

it('lists previews by when they were deployed', function () {
    fakeServer([
        '*label=guppi-preview*' => implode("\n", [
            'checkout|running|2026-11-27 12:00:00 +0000 UTC',
            'checkout|running|2026-11-27 12:00:05 +0000 UTC',
            'old-idea|exited|2026-11-01 09:00:00 +0000 UTC',
        ]),
    ]);

    $this
        ->artisan('preview:list')
        ->expectsOutputToContain(
            '│ checkout │ https://checkout-preview.example.com │ Running │ 1 hour ago (27 Nov, 14:00) │',
        )
        ->assertSuccessful();
});

it('removes previews that have not been deployed for a while', function () {
    fakeServer([
        '*label=guppi-preview*' => 'old-idea|exited|2026-11-01 09:00:00 +0000 UTC',
        '*kamal* *app* *remove*' => streamedOutput(''),
        '*DROP DATABASE*' => '',
        '*volume*rm*' => '',
    ]);

    $this
        ->artisan('preview:prune')
        ->expectsOutputToContain('Removed 1 stale preview.')
        ->assertSuccessful();

    Process::assertRan(
        fn ($process) => (
            $process->command === ['kamal', 'app', 'remove', '--destination', 'preview']
            && $process->environment['GUPPI_PREVIEW_NAME'] === 'old-idea'
        ),
    );

    Process::assertRan(fn ($process) => str_contains(end($process->command), "'guppi-preview-old-idea-storage'"));
});

it('keeps a preview’s database when Kamal could not remove its containers', function () {
    fakeServer([
        '*label=guppi-preview*' => 'old-idea|exited|2026-11-01 09:00:00 +0000 UTC',
        '*kamal* *app* *remove*' => Process::describe()->exitCode(1),
    ]);

    $this
        ->artisan('preview:prune')
        ->expectsOutputToContain('1 preview could not be removed.')
        ->assertFailed();

    Process::assertNotRan(fn ($process) => str_contains(implode(' ', $process->command), 'DROP DATABASE'));
});

it('removes a preview with its containers, database and files', function () {
    fakeServer([
        '*kamal* *app* *remove*' => streamedOutput(''),
        '*DROP DATABASE*' => '',
        '*volume*rm*' => '',
    ]);

    $this
        ->artisan('preview:destroy', ['name' => 'Feature/Checkout'])
        ->expectsOutputToContain('Removed the “feature-checkout” preview.')
        ->assertSuccessful();

    Process::assertRan(
        fn ($process) => (
            $process->command === ['kamal', 'app', 'remove', '--destination', 'preview']
            && $process->environment['GUPPI_PREVIEW_NAME'] === 'feature-checkout'
        ),
    );

    Process::assertRan(fn ($process) => str_contains(
        end($process->command),
        'DROP DATABASE IF EXISTS `preview_feature_checkout`;',
    ));

    Process::assertRan(fn ($process) => str_contains(
        end($process->command),
        "'docker' 'volume' 'rm' '--force' 'guppi-preview-feature-checkout-storage'",
    ));
});

it('keeps a preview’s database and files when Kamal could not remove its containers', function () {
    fakeServer([
        '*kamal* *app* *remove*' => Process::describe()->exitCode(1),
    ]);

    $this
        ->artisan('preview:destroy', ['name' => 'checkout'])
        ->doesntExpectOutputToContain('Removed the')
        ->assertFailed();

    Process::assertNotRan(fn ($process) => str_contains(implode(' ', $process->command), 'DROP DATABASE'));
    Process::assertNotRan(fn ($process) => str_contains(implode(' ', $process->command), 'volume'));
});

it('refuses a preview name with nothing usable in it', function () {
    $this
        ->artisan('preview:deploy', ['name' => '---'])
        ->expectsOutputToContain('“---” cannot be a preview name.')
        ->assertFailed();
});

it('refuses a number of days that would remove every preview', function () {
    fakeServer();

    $this
        ->artisan('preview:prune', ['--days' => 'two'])
        ->expectsOutputToContain('Use --days with a whole number of days, at least 1.')
        ->assertFailed();

    Process::assertNothingRan();
});

it('lets service tokens through when asked', function () {
    $this->artisan('access:add', [
        'name' => 'Ssh',
        'address' => 'ssh.example.com',
        '--service-tokens' => true,
    ])->assertSuccessful();

    expect(Yaml::parseFile($this->project->settingsPath())['access']['applications']['Ssh'])
        ->toBe(['domain' => 'ssh.example.com', 'service_tokens' => true]);
});
