<?php

declare(strict_types=1);

use App\Data\Project;
use App\Exceptions\InvalidProjectSettingsException;
use App\Services\ScaffoldService;
use App\Services\SshKeyService;
use App\Settings\ServerSettings;
use App\Settings\UserSettings;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;

beforeEach(function () {
    $project = useProjectOnDisk(exampleSettings());

    writeSecrets($project, ['HCLOUD_TOKEN' => 'hetzner-token', 'CLOUDFLARE_TUNNEL_TOKEN' => 'tunnel-token']);

    Sleep::fake();
});

function hetznerServer(string $status = 'running'): array
{
    return [
        'id' => 42,
        'name' => 'app',
        'status' => $status,
        'public_net' => ['ipv4' => ['ip' => '203.0.113.10'], 'ipv6' => ['ip' => '2001:db8::/64']],
        'labels' => ['managed-by' => 'guppi'],
    ];
}

function fakeHetznerCatalogue(): array
{
    return [
        'api.hetzner.cloud/v1/locations' => Http::response([
            'locations' => [
                ['name' => 'fsn1', 'city' => 'Falkenstein', 'country' => 'DE'],
                ['name' => 'hel1', 'city' => 'Helsinki', 'country' => 'FI'],
            ],
        ]),
        'api.hetzner.cloud/v1/server_types?per_page=50&page=1' => Http::response([
            'server_types' => [
                hetznerServerType('cx53', 16, 32, 320, '35.49', ['fsn1']),
                hetznerServerType('cx23', 2, 4, 40, '3.99', ['fsn1', 'hel1']),
                hetznerServerType('cpx31', 4, 8, 160, '15.59', ['hel1']),
                hetznerServerType('cax21', 4, 8, 80, '7.49', ['hel1'], architecture: 'arm'),
                [
                    ...hetznerServerType('cpx22', 2, 4, 80, '5.99', ['fsn1']),
                    'locations' => [['name' => 'fsn1', 'deprecation' => ['announced' => '2026-01-01T00:00:00+00:00']]],
                ],
                hetznerServerType('cx32', 4, 8, 80, '6.80', ['fsn1'], deprecated: true),
            ],
        ]),
        'api.hetzner.cloud/v1/ssh_keys?per_page=50&page=1' => Http::response([
            'ssh_keys' => [['name' => 'laptop'], ['name' => 'desktop']],
        ]),
        'api.hetzner.cloud/v1/firewalls?name=*' => Http::response(['firewalls' => []]),
        'api.hetzner.cloud/v1/firewalls' => Http::response(['firewall' => ['id' => 7, 'applied_to' => []]], 201),
        '1.1.1.1/cdn-cgi/trace' => Http::response("fl=1\nip=198.51.100.20\nts=1\n"),
        '[2606:4700:4700::1111]/cdn-cgi/trace' => Http::response("ip=2001:db8:5:6:a:b:c:d\n"),
    ];
}

/**
 * @param  list<string>  $locations
 * @return array<string, mixed>
 */
function hetznerServerType(
    string $name,
    int $cores,
    int $memory,
    int $disk,
    string $price,
    array $locations,
    bool $deprecated = false,
    string $architecture = 'x86',
): array {
    return [
        'name' => $name,
        'cores' => $cores,
        'cpu_type' => 'shared',
        'memory' => $memory,
        'disk' => $disk,
        'architecture' => $architecture,
        'deprecation' => $deprecated ? ['announced' => '2025-10-16T00:00:00+00:00'] : null,
        'prices' => array_map(fn (string $location) => [
            'location' => $location,
            'price_monthly' => ['gross' => $price],
        ], $locations),
    ];
}

it('asks where, which type and which keys, then creates the server and remembers the choice', function () {
    $settings = exampleSettings();

    unset($settings['server']['ssh_keys']);

    $project = useProjectOnDisk($settings);

    writeSecrets($project, ['HCLOUD_TOKEN' => 'hetzner-token']);

    Http::fake([
        'api.hetzner.cloud/v1/servers?name=app' => Http::response(['servers' => []]),
        ...fakeHetznerCatalogue(),
        'api.hetzner.cloud/v1/servers' => Http::response(['server' => hetznerServer('initializing')], 201),
        'api.hetzner.cloud/v1/servers/42' => Http::response(['server' => hetznerServer()]),
    ]);

    $this
        ->artisan('server:create')
        ->expectsChoice('Where should the server be?', 'fsn1', ['fsn1' => 'Falkenstein, DE', 'hel1' => 'Helsinki, FI'])
        ->expectsChoice('Which server type?', 'cx23', [
            'cx23' => 'cx23 · 2 shared vCPU, 4 GB memory, 40 GB disk, x86 · €3.99 a month',
            'cx53' => 'cx53 · 16 shared vCPU, 32 GB memory, 320 GB disk, x86 · €35.49 a month',
        ])
        ->expectsChoice('Which SSH keys may sign in?', ['laptop'], ['laptop', 'desktop'])
        ->expectsOutputToContain('“app-firewall” lets only 198.51.100.20/32 and 2001:db8:5:6::/64 reach SSH.')
        ->expectsOutputToContain('Created “app” at 203.0.113.10')
        ->expectsOutputToContain('guppi server:provision --host=203.0.113.10 --user=root')
        ->assertSuccessful();

    Http::assertSent(
        fn (Request $request) => (
            $request->url() === 'https://api.hetzner.cloud/v1/servers'
            && $request['server_type'] === 'cx23'
            && $request['location'] === 'fsn1'
            && $request['ssh_keys'] === ['laptop']
            && $request['firewalls'] === [['firewall' => 7]]
            && str_contains($request['user_data'], 'ed25519_private: |')
            && $request->hasHeader('Authorization', 'Bearer hetzner-token')
        ),
    );

    Http::assertSent(
        fn (Request $request) => (
            $request->url() === 'https://api.hetzner.cloud/v1/firewalls'
            && collect($request['rules'])->firstWhere('port', '22')['source_ips'] === [
                '198.51.100.20/32',
                '2001:db8:5:6::/64',
            ]
            && collect($request['rules'])->firstWhere('port', '443')['source_ips'] === ['0.0.0.0/0', '::/0']
        ),
    );

    expect(file_get_contents($project->knownHostsPath()))->toStartWith('203.0.113.10 ssh-ed25519 ');

    expect(Project::fromFile($project->settingsPath())->server())
        ->type->toBe('cx23')
        ->location->toBe('fsn1')
        ->sshKeyNames->toBe(['laptop']);
});

it('uses the type in guppi.yml without asking', function () {
    $settings = exampleSettings();

    $settings['server'] += ['location' => 'hel1', 'type' => 'cpx31'];

    writeSecrets(useProjectOnDisk($settings), ['HCLOUD_TOKEN' => 'hetzner-token']);

    Http::fake([
        'api.hetzner.cloud/v1/servers?name=app' => Http::response(['servers' => []]),
        ...fakeHetznerCatalogue(),
        'api.hetzner.cloud/v1/servers' => Http::response(['server' => hetznerServer()], 201),
    ]);

    $this->artisan('server:create', ['--no-interaction' => true])->assertSuccessful();

    Http::assertSent(
        fn (Request $request) => (
            $request->url() === 'https://api.hetzner.cloud/v1/servers'
            && $request['server_type'] === 'cpx31'
        ),
    );
});

it('explains when the chosen type cannot be ordered there', function () {
    $settings = exampleSettings();

    $settings['server'] += ['location' => 'fsn1', 'type' => 'cx32'];

    writeSecrets(useProjectOnDisk($settings), ['HCLOUD_TOKEN' => 'hetzner-token']);

    Http::fake([
        'api.hetzner.cloud/v1/servers?name=app' => Http::response(['servers' => []]),
        ...fakeHetznerCatalogue(),
    ]);

    $this
        ->artisan('server:create', ['--no-interaction' => true])
        ->expectsOutputToContain('Hetzner cannot create a cx32 in fsn1. You can choose from cx23, cx53.')
        ->assertFailed();

    Http::assertNotSent(fn (Request $request) => $request->method() === 'POST');
});

it('points Kamal at the new server and builds for its architecture', function () {
    $settings = exampleSettings();

    $settings['server'] += ['location' => 'hel1', 'type' => 'cax21'];

    $project = useProjectOnDisk($settings);

    writeSecrets($project, ['HCLOUD_TOKEN' => 'hetzner-token']);

    new ScaffoldService($project->root)->write('app', 'guppi');

    Http::fake([
        'api.hetzner.cloud/v1/servers?name=app' => Http::response(['servers' => []]),
        ...fakeHetznerCatalogue(),
        'api.hetzner.cloud/v1/servers' => Http::response(['server' => hetznerServer()], 201),
    ]);

    $this
        ->artisan('server:create', ['--no-interaction' => true])
        ->expectsOutputToContain('Kamal deploys to it, set in deploy.yml.')
        ->assertSuccessful();

    expect(file_get_contents("{$project->root}/config/deploy.yml"))
        ->toContain("      - 203.0.113.10\n")
        ->toContain("arch: arm64\n")
        ->not->toContain(ScaffoldService::placeholderHost());

    expect(Project::fromFile($project->settingsPath())->server()->address)->toBe('203.0.113.10');
});

it('moves Kamal from the server this one replaces', function () {
    $settings = exampleSettings();

    $settings['server'] += ['location' => 'fsn1', 'type' => 'cx23', 'address' => '198.51.100.7'];

    $project = useProjectOnDisk($settings);

    writeSecrets($project, ['HCLOUD_TOKEN' => 'hetzner-token']);

    file_put_contents(
        "{$project->root}/config/deploy.qa.yml",
        "servers:\n  web:\n    hosts:\n      - 198.51.100.7 # old\nbuilder:\n  arch: amd64\n",
    );

    Http::fake([
        'api.hetzner.cloud/v1/servers?name=app' => Http::response(['servers' => []]),
        ...fakeHetznerCatalogue(),
        'api.hetzner.cloud/v1/servers' => Http::response(['server' => hetznerServer()], 201),
    ]);

    $this->artisan('server:create', ['--no-interaction' => true])->assertSuccessful();

    expect(file_get_contents("{$project->root}/config/deploy.qa.yml"))
        ->toBe("servers:\n  web:\n    hosts:\n      - 203.0.113.10 # old\nbuilder:\n  arch: amd64\n");
});

it('says which setting is missing when it cannot ask', function () {
    Http::fake(['api.hetzner.cloud/v1/servers?name=app' => Http::response(['servers' => []])]);

    $this
        ->artisan('server:create', ['--no-interaction' => true])
        ->expectsOutputToContain('needs “server.location” for this command.')
        ->assertFailed();
});

it('leaves an existing server alone', function () {
    Http::fake(['api.hetzner.cloud/v1/servers?name=app' => Http::response(['servers' => [hetznerServer()]])]);

    $this
        ->artisan('server:create')
        ->expectsOutputToContain('“app” already exists at 203.0.113.10.')
        ->assertSuccessful();

    Http::assertSentCount(1);
});

it('explains a missing Hetzner token', function () {
    writeSecrets(
        Project::fromFile(
            App::make(Project::class)->settingsPath(),
        ),
        [],
    );

    $this
        ->artisan('server:create', ['--no-interaction' => true])
        ->expectsOutputToContain('HCLOUD_TOKEN is not set.')
        ->assertFailed();
});

it('limits the web ports to Cloudflare in a new firewall', function () {
    Http::fake([
        'api.cloudflare.com/client/v4/ips' => Http::response([
            'result' => ['ipv4_cidrs' => ['173.245.48.0/20'], 'ipv6_cidrs' => ['2400:cb00::/32']],
        ]),
        'api.hetzner.cloud/v1/servers?name=app' => Http::response(['servers' => [hetznerServer()]]),
        'api.hetzner.cloud/v1/firewalls?name=app-firewall' => Http::response(['firewalls' => []]),
        'api.hetzner.cloud/v1/firewalls' => Http::response(['firewall' => ['id' => 7]], 201),
    ]);

    $this
        ->artisan('server:firewall', ['--force' => true])
        ->expectsOutputToContain('“app-firewall” now lets only Cloudflare reach ports 80 and 443 on “app”.')
        ->assertSuccessful();

    Http::assertSent(
        fn (Request $request) => (
            $request->url() === 'https://api.hetzner.cloud/v1/firewalls'
            && $request['rules'][0]['source_ips'] === ['173.245.48.0/20', '2400:cb00::/32']
            && $request['apply_to'] === [['type' => 'server', 'server' => ['id' => 42]]]
        ),
    );
});

it('asks before closing SSH to everything but the tunnel', function () {
    Http::fake();

    $this
        ->artisan('server:firewall')
        ->expectsConfirmation('Have you checked that SSH through the tunnel works?', 'no')
        ->assertFailed();

    Http::assertNothingSent();
});

it('provisions a new server as root and then turns root sign-in off', function () {
    fakeServer([
        '*sudo*--non-interactive*true*' => '',
        '*umask 077*' => '',
        '*bash*' => streamedOutput("==> The server is ready\n"),
    ]);

    $this
        ->artisan('server:provision', [
            '--host' => '203.0.113.10',
            '--user' => 'root',
            '-e' => 'qa',
            '--no-interaction' => true,
        ])
        ->expectsOutputToContain(
            '203.0.113.10 is ready. Root can no longer sign in, so use ssh guppi@203.0.113.10 from now on.',
        )
        ->assertSuccessful();

    Process::assertRan(
        fn ($process) => (
            in_array('root@203.0.113.10', $process->command, true)
            && str_contains($process->input, "GUPPI_USER='guppi'")
            && str_contains($process->input, "CLOUDFLARED_TOKEN='tunnel-token'")
        ),
    );

    Process::assertRan(
        fn ($process) => (
            in_array('guppi@203.0.113.10', $process->command, true)
            && str_contains((string) $process->input, 'PermitRootLogin no')
        ),
    );
});

it('gives Kamal the host key Guppi checked', function () {
    $project = App::make(Project::class);

    mkdir(dirname($project->knownHostsPath()));
    file_put_contents($project->knownHostsPath(), "203.0.113.10 ssh-ed25519 AAAAchecked\n");

    fakeServer([
        '*ssh-keygen*-F*' => "# Host 203.0.113.10 found: line 1\n203.0.113.10 ssh-ed25519 AAAAchecked\n",
        '*sudo*--non-interactive*true*' => '',
        '*umask 077*' => '',
        '*bash*' => streamedOutput(''),
    ]);

    $this
        ->artisan('server:provision', ['--host' => '203.0.113.10', '--user' => 'root', '-e' => 'qa'])
        ->assertSuccessful();

    expect(file_get_contents(getenv('HOME') . '/.ssh/known_hosts'))->toBe("203.0.113.10 ssh-ed25519 AAAAchecked\n");
});

it('forgets an old server’s host key everywhere when a new server takes its address', function () {
    $project = App::make(Project::class);

    mkdir(dirname($project->knownHostsPath()));
    file_put_contents($project->knownHostsPath(), "203.0.113.10 ssh-ed25519 AAAAold\n");
    mkdir(getenv('HOME') . '/.ssh', recursive: true);
    file_put_contents(getenv('HOME') . '/.ssh/known_hosts', "203.0.113.10 ssh-ed25519 AAAAold\n");

    fakeServer([
        '*ssh-keygen*-R*' => '',
        '*ssh-keygen*-F*' => '',
        '*sudo*--non-interactive*true*' => '',
        '*umask 077*' => '',
        '*bash*' => streamedOutput(''),
    ]);

    $this
        ->artisan('server:provision', [
            '--host' => '203.0.113.10',
            '--user' => 'root',
            '--new-server' => true,
            '-e' => 'qa',
        ])
        ->assertSuccessful();

    Process::assertRan(
        fn ($process) => $process->command === ['ssh-keygen', '-R', '203.0.113.10', '-f', $project->knownHostsPath()],
    );
    Process::assertRan(
        fn ($process) => (
            $process->command === ['ssh-keygen', '-R', '203.0.113.10', '-f', getenv('HOME') . '/.ssh/known_hosts']
        ),
    );
});

it('keeps root sign-in when the new user cannot sign in', function () {
    fakeServer([
        '*sudo*--non-interactive*true*' => Process::result(exitCode: 255),
        '*umask 077*' => '',
        '*bash*' => streamedOutput(''),
    ]);

    $this
        ->artisan('server:provision', [
            '--host' => '203.0.113.10',
            '--user' => 'root',
            '-e' => 'qa',
            '--no-interaction' => true,
        ])
        ->expectsOutputToContain('Could not sign in as guppi, so root sign-in stays on.')
        ->assertFailed();

    Process::assertNotRan(fn ($process) => str_contains((string) $process->input, 'PermitRootLogin no'));
});

it('asks for a missing Hetzner token once and keeps it in a named account', function () {
    writeSecrets(
        Project::fromFile(
            App::make(Project::class)->settingsPath(),
        ),
        [],
    );

    Http::fake(['api.hetzner.cloud/v1/servers?name=app' => Http::response(['servers' => [hetznerServer()]])]);

    $this
        ->artisan('server:create')
        ->expectsQuestion('Name this Hetzner account', 'haztakki')
        ->expectsQuestion('Hetzner Cloud API token', 'machine-token')
        ->expectsOutputToContain('Saved the Hetzner Cloud API token in the “haztakki” account on this machine.')
        ->assertSuccessful();

    Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer machine-token'));

    expect(file_get_contents(UserSettings::accountsFolder() . '/hetzner/haztakki.env'))
        ->toBe("HCLOUD_TOKEN=\"machine-token\"\n");
});

it('deletes the server once its name is typed and forgets its host key', function () {
    $project = App::make(Project::class);

    mkdir(dirname($project->knownHostsPath()));
    file_put_contents($project->knownHostsPath(), "203.0.113.10 ssh-ed25519 AAAAold\n");

    Process::fake(['*ssh-keygen*-R*' => '']);

    Http::fake([
        'api.hetzner.cloud/v1/servers?name=app' => Http::response(['servers' => [hetznerServer()]]),
        'api.hetzner.cloud/v1/servers/42' => Http::response(['action' => ['id' => 1]]),
    ]);

    $this
        ->artisan('server:destroy')
        ->expectsQuestion('Type “app” to delete it forever', 'app')
        ->expectsOutputToContain('Deleted “app”.')
        ->assertSuccessful();

    Http::assertSent(
        fn (Request $request) => $request->method() === 'DELETE' && str_ends_with($request->url(), '/servers/42'),
    );

    Process::assertRan(
        fn ($process) => $process->command === ['ssh-keygen', '-R', '203.0.113.10', '-f', $project->knownHostsPath()],
    );
});

it('never deletes a server without confirmation when it cannot ask', function () {
    Http::fake(['api.hetzner.cloud/v1/servers?name=app' => Http::response(['servers' => [hetznerServer()]])]);

    $this
        ->artisan('server:destroy', ['--no-interaction' => true])
        ->expectsOutputToContain('Pass --force to delete it without a prompt.')
        ->assertFailed();

    Http::assertNotSent(fn (Request $request) => $request->method() === 'DELETE');
});

it('asks which Cloudflare records pointing at the deleted server to delete', function () {
    writeSecrets(App::make(Project::class), [
        'HCLOUD_TOKEN' => 'hetzner-token',
        'CLOUDFLARE_API_TOKEN' => 'cloudflare-token',
    ]);

    Http::fake([
        'api.hetzner.cloud/v1/servers?name=app' => Http::response(['servers' => [hetznerServer()]]),
        'api.hetzner.cloud/v1/servers/42' => Http::response(['action' => ['id' => 1]]),
        'api.cloudflare.com/client/v4/zones?per_page=50&page=1' => Http::response([
            'result' => [['id' => 'zone', 'name' => 'example.com']],
        ]),
        'api.cloudflare.com/client/v4/zones/zone/dns_records?content.exact=203.0.113.10*' => Http::response([
            'result' => [
                ['id' => 'shop', 'type' => 'A', 'name' => 'shop.example.com', 'content' => '203.0.113.10'],
                ['id' => 'www', 'type' => 'A', 'name' => 'www.example.com', 'content' => '203.0.113.10'],
            ],
        ]),
        'api.cloudflare.com/client/v4/zones/zone/dns_records?content.exact=2001%3Adb8%3A%3A1*' => Http::response([
            'result' => [
                ['id' => 'mail', 'type' => 'MX', 'name' => 'example.com', 'content' => '2001:db8::1'],
            ],
        ]),
        '*' => Http::response(['success' => true]),
    ]);

    $this
        ->artisan('server:destroy', ['--force' => true])
        ->expectsChoice(
            'These Cloudflare DNS records point at the deleted server. Which should Guppi delete?',
            ['shop'],
            ['shop' => 'shop.example.com (A 203.0.113.10)', 'www' => 'www.example.com (A 203.0.113.10)'],
        )
        ->expectsOutputToContain('Deleted 1 DNS record.')
        ->assertSuccessful();

    Http::assertSent(
        fn (Request $request) => $request->method() === 'DELETE'
        && str_ends_with($request->url(), '/zones/zone/dns_records/shop'),
    );
    Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/dns_records/www'));
});

it('keeps root sign-in when Kamal signs in as someone else', function () {
    fakeServer([
        '*kamal* *config*' => str_replace(':user: guppi', ':user: root', kamalConfigOutput()),
        '*ssh-keygen*' => '',
        '*sudo*--non-interactive*true*' => '',
        '*umask 077*' => '',
        '*bash*' => streamedOutput(''),
    ]);

    $this
        ->artisan('server:provision', [
            '--host' => '203.0.113.10',
            '--user' => 'root',
            '-e' => 'qa',
            '--no-interaction' => true,
        ])
        ->expectsOutputToContain('Kamal signs in as root, so root sign-in stays on.')
        ->assertFailed();

    Process::assertNotRan(fn ($process) => str_contains((string) $process->input, 'PermitRootLogin no'));
});

it('refuses root as the server user', function () {
    expect(fn () => ServerSettings::fromSettings(['user' => 'root']))
        ->toThrow(InvalidProjectSettingsException::class, 'a Linux user name other than root');
});

it('says where to replace a refused Hetzner token', function () {
    Http::fake(['api.hetzner.cloud/*' => Http::response(['error' => ['message' => 'unable to authenticate']], 401)]);

    $this
        ->artisan('server:create', ['--no-interaction' => true])
        ->expectsOutputToContain('.env.guppi, or delete that file so Guppi asks for a new one.')
        ->assertFailed();
});

it('replaces the host key that came through cloud-init and trusts the new one', function () {
    $project = App::make(Project::class);

    mkdir(dirname($project->knownHostsPath()));
    file_put_contents($project->knownHostsPath(), "203.0.113.10 ssh-ed25519 AAAAfromcloudinit\n");

    fakeServer([
        '*replace-host-key*' => "ssh-ed25519 AAAAonlytheserverknows\n",
        '*host-key-from-cloud-init*' => '',
        '*ssh-keygen*-R*' => '',
        '*ssh-keygen*-F*' => '',
        '*sudo*--non-interactive*true*' => '',
        '*umask 077*' => '',
        '*bash*' => streamedOutput(''),
    ]);

    $this
        ->artisan('server:provision', ['--host' => '203.0.113.10', '--user' => 'root', '-e' => 'qa'])
        ->expectsOutputToContain('Replaced the server’s host key with one only the server knows.')
        ->assertSuccessful();

    expect(file_get_contents($project->knownHostsPath()))
        ->toContain("203.0.113.10 ssh-ed25519 AAAAonlytheserverknows\n");
});

it('adds your own SSH key when the Hetzner project has none', function () {
    $settings = exampleSettings();

    unset($settings['server']['ssh_keys']);

    $settings['server'] += ['location' => 'fsn1', 'type' => 'cx23'];

    writeSecrets(useProjectOnDisk($settings), ['HCLOUD_TOKEN' => 'hetzner-token']);

    mkdir(getenv('HOME') . '/.ssh', recursive: true);
    file_put_contents(getenv('HOME') . '/.ssh/id_ed25519.pub', "ssh-ed25519 AAAAmine me@laptop\n");

    Http::fake([
        'api.hetzner.cloud/v1/servers?name=app' => Http::response(['servers' => []]),
        ...fakeHetznerCatalogue(),
        'api.hetzner.cloud/v1/ssh_keys?per_page=50&page=1' => Http::response(['ssh_keys' => []]),
        'api.hetzner.cloud/v1/ssh_keys' => Http::response(['ssh_key' => ['id' => 3]], 201),
        'api.hetzner.cloud/v1/servers' => Http::response(['server' => hetznerServer()], 201),
    ]);

    $this
        ->artisan('server:create')
        ->expectsConfirmation(
            'Your Hetzner project has no SSH keys. Add ' . getenv('HOME') . '/.ssh/id_ed25519.pub as “me@laptop”?',
            'yes',
        )
        ->assertSuccessful();

    Http::assertSent(
        fn (Request $request) => (
            $request->url() === 'https://api.hetzner.cloud/v1/ssh_keys'
            && $request['public_key'] === 'ssh-ed25519 AAAAmine me@laptop'
            && $request['name'] === 'me@laptop'
        ),
    );

    Http::assertSent(
        fn (Request $request) => (
            $request->url() === 'https://api.hetzner.cloud/v1/servers'
            && $request['ssh_keys'] === ['me@laptop']
        ),
    );
});

it('leaves SSH open with a warning when it cannot find this machine’s address', function () {
    $settings = exampleSettings();

    $settings['server'] += ['location' => 'fsn1', 'type' => 'cx23'];

    writeSecrets(useProjectOnDisk($settings), ['HCLOUD_TOKEN' => 'hetzner-token']);

    Http::fake([
        'api.hetzner.cloud/v1/servers?name=app' => Http::response(['servers' => []]),
        ...fakeHetznerCatalogue(),
        '1.1.1.1/cdn-cgi/trace' => Http::response('', 500),
        '[2606:4700:4700::1111]/cdn-cgi/trace' => Http::response('', 500),
        'api.hetzner.cloud/v1/servers' => Http::response(['server' => hetznerServer()], 201),
    ]);

    $this
        ->artisan('server:create', ['--no-interaction' => true])
        ->expectsOutputToContain('so SSH stays open to everyone until you run guppi server:firewall')
        ->assertSuccessful();
});

it('stops when the server could not replace its host key', function () {
    fakeServer([
        '*replace-host-key*' => Process::result(exitCode: 1),
        '*umask 077*' => '',
        '*bash*' => streamedOutput(''),
    ]);

    $this
        ->artisan('server:provision', ['--host' => '203.0.113.10', '--user' => 'root', '-e' => 'qa'])
        ->expectsOutputToContain('could not replace the host key')
        ->assertFailed();

    Process::assertNotRan(fn ($process) => str_contains((string) $process->input, 'PermitRootLogin no'));
});

it('asks before using a server Guppi did not make', function () {
    Http::fake([
        'api.hetzner.cloud/v1/servers?name=app' => Http::response([
            'servers' => [[...hetznerServer(), 'labels' => []]],
        ]),
    ]);

    $this
        ->artisan('server:create')
        ->expectsConfirmation('Guppi didn’t make “app”. Use it for this project anyway?', 'no')
        ->assertFailed();

    expect(Project::fromFile(
        App::make(Project::class)->settingsPath(),
    )->server()->address)
        ->toBeNull();
});

it('refuses a firewall Guppi did not make', function () {
    $settings = exampleSettings();

    $settings['server'] += ['location' => 'fsn1', 'type' => 'cx23'];

    writeSecrets(useProjectOnDisk($settings), ['HCLOUD_TOKEN' => 'hetzner-token']);

    Http::fake([
        'api.hetzner.cloud/v1/servers?name=app' => Http::response(['servers' => []]),
        ...fakeHetznerCatalogue(),
        'api.hetzner.cloud/v1/firewalls?name=*' => Http::response(['firewalls' => [['id' => 9, 'labels' => []]]]),
    ]);

    $this
        ->artisan('server:create', ['--no-interaction' => true])
        ->expectsOutputToContain('already has a firewall called “app-firewall” that Guppi didn’t make')
        ->assertFailed();

    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'set_rules'));
});

it('explains a location Hetzner does not have', function () {
    $settings = exampleSettings();

    $settings['server'] += ['location' => 'fsn9', 'type' => 'cx23'];

    writeSecrets(useProjectOnDisk($settings), ['HCLOUD_TOKEN' => 'hetzner-token']);

    Http::fake([
        'api.hetzner.cloud/v1/servers?name=app' => Http::response(['servers' => []]),
        ...fakeHetznerCatalogue(),
    ]);

    $this
        ->artisan('server:create', ['--no-interaction' => true])
        ->expectsOutputToContain('Hetzner has no location called “fsn9”. You can choose from fsn1, hel1.')
        ->assertFailed();
});

it('lets this machine reach SSH when asked', function () {
    Http::fake([
        '1.1.1.1/cdn-cgi/trace' => Http::response("ip=198.51.100.20\n"),
        '[2606:4700:4700::1111]/cdn-cgi/trace' => Http::response('', 500),
        'api.cloudflare.com/client/v4/ips' => Http::response([
            'result' => ['ipv4_cidrs' => ['173.245.48.0/20'], 'ipv6_cidrs' => ['2400:cb00::/32']],
        ]),
        'api.hetzner.cloud/v1/servers?name=app' => Http::response(['servers' => [hetznerServer()]]),
        'api.hetzner.cloud/v1/firewalls?name=app-firewall' => Http::response([
            'firewalls' => [[
                'id' => 7,
                'labels' => ['managed-by' => 'guppi'],
                'applied_to' => [['type' => 'server', 'server' => ['id' => 42]]],
            ]],
        ]),
        '*' => Http::response(['action' => ['id' => 1]]),
    ]);

    $this->artisan('server:firewall', ['--allow-this-machine' => true])->assertSuccessful();

    Http::assertSent(
        fn (Request $request) => (
            str_ends_with($request->url(), '/firewalls/7/actions/set_rules')
            && collect($request['rules'])->firstWhere('port', '22')['source_ips'] === ['198.51.100.20/32']
        ),
    );
});

it('offers the keys in your SSH agent when ~/.ssh has none', function () {
    putenv('SSH_AUTH_SOCK=/tmp/agent.sock');

    Process::fake(['*ssh-add*-L*' => "ssh-ed25519 AAAAagent work@laptop\nThe agent has no identities.\n"]);

    expect(new SshKeyService()->publicKeys())->toBe([
        'your SSH agent’s key “work@laptop” ending AAAagent' => 'ssh-ed25519 AAAAagent work@laptop',
    ]);

    putenv('SSH_AUTH_SOCK');
});
