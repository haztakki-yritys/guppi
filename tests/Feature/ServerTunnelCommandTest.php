<?php

declare(strict_types=1);

use App\Data\Project;
use Carbon\CarbonInterval;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use Symfony\Component\Yaml\Yaml;

beforeEach(function () {
    $this->project = useProjectOnDisk(exampleSettings());

    writeSecrets($this->project, [
        'CLOUDFLARE_API_TOKEN' => 'cloudflare-token',
        'CLOUDFLARE_ACCOUNT_ID' => 'account',
        'HCLOUD_TOKEN' => 'hetzner-token',
    ]);

    $this->token = base64_encode(json_encode(['a' => 'account', 't' => 't1', 's' => 'secret']));

    $this->sshConfig = getenv('HOME') . '/.ssh/config';

    Sleep::fake();
});

/**
 * @param  array<string, mixed>  $overrides
 */
function fakeCloudflareTunnel(array $overrides = []): void
{
    $cloudflare = 'api.cloudflare.com/client/v4';

    Http::fake($overrides + [
        "{$cloudflare}/zones?name=example.com" => Http::response(['result' => [['id' => 'z1', 'name' => 'example.com']]]),
        "{$cloudflare}/zones?name=*" => Http::response(['result' => []]),
        "{$cloudflare}/zones/z1/dns_records?name.exact=*" => Http::response(['result' => []]),
        "{$cloudflare}/accounts/account/cfd_tunnel?name=*" => Http::response(['result' => []]),
        "{$cloudflare}/accounts/account/cfd_tunnel/t1/token" => Http::response([
            'result' => base64_encode(json_encode(['a' => 'account', 't' => 't1', 's' => 'secret'])),
        ]),
        "{$cloudflare}/accounts/account/cfd_tunnel/t1/configurations" => Http::response([
            'result' => ['config' => ['ingress' => [['service' => 'http_status:404']]]],
        ]),
        "{$cloudflare}/accounts/account/cfd_tunnel/t1" => Http::response([
            'result' => ['id' => 't1', 'name' => 'guppi-203-0-113-10', 'status' => 'healthy'],
        ]),
        "{$cloudflare}/accounts/account/cfd_tunnel" => Http::response([
            'result' => ['id' => 't1', 'name' => 'guppi-203-0-113-10'],
        ]),
        "{$cloudflare}/accounts/account/access/apps?per_page=100&page=1" => Http::response(['result' => []]),
        "{$cloudflare}/accounts/account/access/policies?per_page=100&page=1" => Http::response(['result' => []]),
        "{$cloudflare}/accounts/account/access/policies" => Http::response(['result' => ['id' => 'p1']]),
        '*' => Http::response(['success' => true, 'result' => []]),
    ]);
}

/**
 * @param  array<string, mixed>  $fakes
 */
function fakeTunnelServer(array $fakes = [], ?string $tokenOnServer = null): void
{
    $knownHosts = App::make(Project::class)->knownHostsPath();

    fakeServer($fakes + [
        '*cat*/etc/guppi/cloudflared.env*' => $tokenOnServer === null ? '' : "TUNNEL_TOKEN={$tokenOnServer}\n",
        '*umask 077*' => '',
        '*bash*' => streamedOutput("==> Connecting the server to Cloudflare Tunnel\n"),
        '*cloudflared*--version*' => 'cloudflared version 2026.11.0',
        '*ProxyCommand=cloudflared access ssh*' => '',
        '*ssh*-G*' => implode("\n", [
            'hostname 203.0.113.10',
            'user guppi',
            "userknownhostsfile {$knownHosts}",
            'proxycommand cloudflared access ssh --hostname ssh.example.com',
        ]),
    ]);
}

it('creates the tunnel, its route, DNS and Access, then checks SSH through it', function () {
    fakeCloudflareTunnel();

    fakeTunnelServer();

    $this
        ->artisan('server:tunnel', ['hostname' => 'ssh.example.com', '--no-interaction' => true])
        ->expectsOutputToContain('Tunnel “guppi-203-0-113-10” sends ssh.example.com to SSH on the server.')
        ->expectsOutputToContain('SSH works through the tunnel.')
        ->expectsOutputToContain('Run guppi server:firewall to close port 22.')
        ->assertSuccessful();

    Http::assertSent(
        fn (Request $request) => (
            $request->method() === 'POST'
            && str_ends_with($request->url(), '/accounts/account/cfd_tunnel')
            && $request['name'] === 'guppi-203-0-113-10'
            && $request['config_src'] === 'cloudflare'
        ),
    );

    Http::assertSent(
        fn (Request $request) => (
            $request->method() === 'PUT'
            && str_ends_with($request->url(), '/cfd_tunnel/t1/configurations')
            && $request['config']['ingress'] === [
                ['hostname' => 'ssh.example.com', 'service' => 'ssh://localhost:2222'],
                ['service' => 'http_status:404'],
            ]
        ),
    );

    Http::assertSent(
        fn (Request $request) => (
            $request->method() === 'POST'
            && str_ends_with($request->url(), '/zones/z1/dns_records')
            && $request['type'] === 'CNAME'
            && $request['content'] === 't1.cfargotunnel.com'
            && $request['proxied'] === true
        ),
    );

    Http::assertSent(
        fn (Request $request) => (
            $request->method() === 'POST'
            && str_ends_with($request->url(), '/access/apps')
            && $request['name'] === 'Guppi · example · SSH'
            && $request['domain'] === 'ssh.example.com'
            && count($request['policies']) === 2
        ),
    );

    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'hetzner'));

    $requests = Http::recorded()->map(fn (array $pair) => $pair[0]);

    $accessApplication = $requests->search(
        fn (Request $request) => $request->method() === 'POST' && str_ends_with($request->url(), '/access/apps'),
    );
    $route = $requests->search(
        fn (Request $request) => $request->method() === 'PUT' && str_ends_with($request->url(), '/configurations'),
    );
    $dnsRecord = $requests->search(
        fn (Request $request) => $request->method() === 'POST' && str_ends_with($request->url(), '/dns_records'),
    );

    expect($accessApplication)->toBeInt()->toBeLessThan($route);
    expect($route)->toBeLessThan($dnsRecord);

    Process::assertRan(fn ($process) => (
        str_contains((string) $process->input, "CLOUDFLARED_TOKEN='{$this->token}'")
        && str_contains((string) $process->input, "CLOUDFLARED_REPLACE_TOKEN='yes'")
    ));

    Sleep::assertSlept(fn (CarbonInterval $duration) => (int) $duration->totalSeconds === 10);

    expect(Yaml::parseFile($this->project->settingsPath())['access']['applications']['SSH'])
        ->toBe(['domain' => 'ssh.example.com', 'service_tokens' => true]);

    expect(File::get($this->sshConfig))
        ->toContain("Host example\n")
        ->toContain("Host 203.0.113.10\n    ProxyCommand cloudflared access ssh --hostname ssh.example.com\n");
});

it('finds what an earlier run made instead of making it again', function () {
    fakeCloudflareTunnel([
        'api.cloudflare.com/client/v4/zones/z1/dns_records?name.exact=*' => Http::response(['result' => [[
            'id' => 'r1',
            'type' => 'CNAME',
            'name' => 'ssh.example.com',
            'content' => 't1.cfargotunnel.com',
            'proxied' => true,
        ]]]),
        'api.cloudflare.com/client/v4/accounts/account/cfd_tunnel/t1/configurations' => Http::response([
            'result' => ['config' => ['ingress' => [
                ['hostname' => 'ssh.example.com', 'service' => 'ssh://localhost:2222'],
                ['service' => 'http_status:404'],
            ]]],
        ]),
        'api.cloudflare.com/client/v4/accounts/account/access/apps?per_page=100&page=1' => Http::response(['result' => [[
            'id' => 'a1',
            'name' => 'Guppi · example · SSH',
            'domain' => 'ssh.example.com',
            'policies' => [['id' => 'p1'], ['id' => 'p2']],
        ]]]),
        'api.cloudflare.com/client/v4/accounts/account/access/policies?per_page=100&page=1' => Http::response(['result' => [
            ['id' => 'p1', 'name' => 'Guppi · example · People'],
            ['id' => 'p2', 'name' => 'Guppi · example · Service tokens'],
        ]]),
    ]);

    fakeTunnelServer(tokenOnServer: $this->token);

    $this
        ->artisan('server:tunnel', ['hostname' => 'ssh.example.com', '--no-interaction' => true])
        ->assertSuccessful();

    Http::assertNotSent(fn (Request $request) => (
        in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)
        && ! str_contains($request->url(), '/access/policies')
    ));

    Process::assertDidntRun(fn ($process) => str_contains((string) $process->input, 'CLOUDFLARED_TOKEN'));
});

it('never offers the firewall when SSH fails through the tunnel', function () {
    fakeCloudflareTunnel();

    fakeTunnelServer(['*ProxyCommand=cloudflared access ssh*' => Process::result(exitCode: 255)]);

    $this
        ->artisan('server:tunnel', ['hostname' => 'ssh.example.com', '-e' => 'qa'])
        ->expectsOutputToContain('SSH did not work through ssh.example.com, so port 22 stays open.')
        ->assertFailed();

    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'hetzner'));

    expect(File::exists($this->sshConfig))->toBeFalse();
});

it('never offers the firewall when the server does not connect to the tunnel', function () {
    fakeCloudflareTunnel([
        'api.cloudflare.com/client/v4/accounts/account/cfd_tunnel/t1' => Http::response([
            'result' => ['id' => 't1', 'name' => 'guppi-203-0-113-10', 'status' => 'inactive'],
        ]),
    ]);

    fakeTunnelServer();

    $this
        ->artisan('server:tunnel', ['hostname' => 'ssh.example.com', '-e' => 'qa'])
        ->expectsOutputToContain('The server did not connect to the tunnel.')
        ->assertFailed();

    Process::assertDidntRun(fn ($process) => str_contains(implode(' ', (array) $process->command), 'ProxyCommand='));

    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'hetzner'));
});

it('offers the firewall once SSH works through the tunnel', function () {
    fakeCloudflareTunnel();

    fakeTunnelServer();

    $this
        ->artisan('server:tunnel', ['hostname' => 'ssh.example.com', '-e' => 'qa'])
        ->expectsOutputToContain('SSH works through the tunnel.')
        ->expectsConfirmation('Have you checked that SSH through the tunnel works?', 'no')
        ->assertSuccessful();

    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'hetzner'));
});

it('names the permissions the Cloudflare token is missing before changing anything', function () {
    fakeCloudflareTunnel([
        'api.cloudflare.com/client/v4/accounts/account/cfd_tunnel?per_page=1' => Http::response(
            ['errors' => [['code' => 10000, 'message' => 'Authentication error']]],
            403,
        ),
    ]);

    fakeTunnelServer();

    $this
        ->artisan('server:tunnel', ['hostname' => 'ssh.example.com', '--no-interaction' => true])
        ->expectsOutputToContain('also needs Cloudflare Tunnel Edit. Add it to the token')
        ->assertFailed();

    Http::assertNotSent(fn (Request $request) => $request->method() !== 'GET');
});

it('asks before replacing a record that points somewhere else', function () {
    fakeCloudflareTunnel([
        'api.cloudflare.com/client/v4/zones/z1/dns_records?name.exact=*' => Http::response(['result' => [[
            'id' => 'r1',
            'type' => 'A',
            'name' => 'ssh.example.com',
            'content' => '198.51.100.1',
            'proxied' => false,
        ]]]),
    ]);

    fakeTunnelServer();

    $this
        ->artisan('server:tunnel', ['hostname' => 'ssh.example.com', '--no-interaction' => true])
        ->expectsOutputToContain('ssh.example.com (A 198.51.100.1) already exist.')
        ->assertFailed();

    Http::assertNotSent(fn (Request $request) => $request->method() !== 'GET');

    Process::assertDidntRun(fn ($process) => str_contains((string) $process->input, 'CLOUDFLARED_TOKEN'));
});

it('needs someone allowed through Access first', function () {
    $this->project = useProjectOnDisk([...exampleSettings(), 'access' => []]);

    writeSecrets($this->project, ['CLOUDFLARE_API_TOKEN' => 'cloudflare-token', 'CLOUDFLARE_ACCOUNT_ID' => 'account']);

    Http::fake();

    $this
        ->artisan('server:tunnel', ['hostname' => 'ssh.example.com', '--no-interaction' => true])
        ->expectsOutputToContain('Choose who may sign in first with guppi access:people.')
        ->assertFailed();

    Http::assertNothingSent();
});

it('stops before changing Cloudflare when it cannot read the server’s token', function () {
    fakeCloudflareTunnel();

    fakeTunnelServer([
        '*cat*/etc/guppi/cloudflared.env*' => Process::result(errorOutput: 'Permission denied (publickey).', exitCode: 255),
    ]);

    $this
        ->artisan('server:tunnel', ['hostname' => 'ssh.example.com', '--no-interaction' => true])
        ->expectsOutputToContain('Permission denied (publickey).')
        ->assertFailed();

    Http::assertNotSent(fn (Request $request) => $request->method() !== 'GET');

    Process::assertDidntRun(fn ($process) => str_contains((string) $process->input, 'CLOUDFLARED_TOKEN'));
});

it('refuses without a terminal to replace a tunnel this account cannot see', function () {
    fakeCloudflareTunnel([
        'api.cloudflare.com/client/v4/accounts/account/cfd_tunnel/t9' => Http::response(
            ['success' => false, 'errors' => [['code' => 1003, 'message' => 'Tunnel not found']]],
            404,
        ),
    ]);

    fakeTunnelServer(tokenOnServer: base64_encode(json_encode(['a' => 'other', 't' => 't9', 's' => 'secret'])));

    $this
        ->artisan('server:tunnel', ['hostname' => 'ssh.example.com', '--no-interaction' => true])
        ->expectsOutputToContain('The server already runs a tunnel that this Cloudflare account can’t see')
        ->assertFailed();

    Http::assertNotSent(fn (Request $request) => $request->method() !== 'GET');

    Process::assertDidntRun(fn ($process) => str_contains((string) $process->input, 'CLOUDFLARED_TOKEN'));
});

it('asks before replacing a tunnel this account cannot see, and changes nothing when told no', function () {
    fakeCloudflareTunnel([
        'api.cloudflare.com/client/v4/accounts/account/cfd_tunnel/t9' => Http::response(
            ['success' => false, 'errors' => [['code' => 1003, 'message' => 'Tunnel not found']]],
            404,
        ),
    ]);

    fakeTunnelServer(tokenOnServer: base64_encode(json_encode(['a' => 'other', 't' => 't9', 's' => 'secret'])));

    $this
        ->artisan('server:tunnel', ['hostname' => 'ssh.example.com', '-e' => 'qa'])
        ->expectsConfirmation('Replace it with a tunnel in this account?', 'no')
        ->expectsOutputToContain('Nothing was changed.')
        ->assertFailed();

    Http::assertNotSent(fn (Request $request) => $request->method() !== 'GET');
});

it('replaces the token of a tunnel this account deleted without asking', function () {
    fakeCloudflareTunnel([
        'api.cloudflare.com/client/v4/accounts/account/cfd_tunnel/t9' => Http::response([
            'result' => ['id' => 't9', 'name' => 'guppi-203-0-113-10', 'deleted_at' => '2026-11-01T00:00:00Z'],
        ]),
    ]);

    fakeTunnelServer(tokenOnServer: base64_encode(json_encode(['a' => 'account', 't' => 't9', 's' => 'secret'])));

    $this
        ->artisan('server:tunnel', ['hostname' => 'ssh.example.com', '--no-interaction' => true])
        ->assertSuccessful();

    Http::assertSent(
        fn (Request $request) => $request->method() === 'POST' && str_ends_with($request->url(), '/accounts/account/cfd_tunnel'),
    );

    Process::assertRan(fn ($process) => str_contains((string) $process->input, "CLOUDFLARED_TOKEN='{$this->token}'"));
});
