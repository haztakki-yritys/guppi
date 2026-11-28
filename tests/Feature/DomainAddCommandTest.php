<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;

beforeEach(function () {
    $this->project = useProjectOnDisk([
        ...exampleSettings(),
        'default' => 'qa',
    ]);

    writeSecrets($this->project, ['CLOUDFLARE_API_TOKEN' => 'cloudflare-token']);

    File::put("{$this->project->root}/config/deploy.qa.yml", "service: app\n");

    fakeServer(['*kamal* *deploy*' => streamedOutput('Finished all in 20 seconds')]);

    Sleep::fake();
});

function fakeCloudflareZone(array $records = [], string $sslMode = 'full', array $recordsAfterwards = []): void
{
    Http::fake([
        'api.cloudflare.com/client/v4/zones?name=shop.example.com' => Http::response(['result' => []]),
        'api.cloudflare.com/client/v4/zones?name=example.com' => Http::response([
            'result' => [['id' => 'zone', 'name' => 'example.com']],
        ]),
        'api.cloudflare.com/client/v4/zones/zone/dns_records?*' => Http::sequence()
            ->push(['result' => $records])
            ->whenEmpty(Http::response(['result' => $recordsAfterwards ?: $records])),
        'api.cloudflare.com/client/v4/zones/zone/settings/ssl' => Http::response(['result' => ['value' => $sslMode]]),
        'https://shop.example.com/' => Http::response('Shop'),
        '*' => Http::response(['result' => ['id' => 'record']]),
    ]);
}

it('points the domain at the server, deploys, and puts Cloudflare in front', function () {
    fakeCloudflareZone(recordsAfterwards: [
        ['id' => 'new', 'type' => 'A', 'name' => 'shop.example.com', 'content' => '203.0.113.10', 'proxied' => false],
    ]);

    $this
        ->artisan('domain:add', ['domains' => ['Shop.Example.com'], '-e' => 'qa'])
        ->expectsConfirmation('Deploy now, so the site answers on the new addresses?', 'yes')
        ->expectsConfirmation('Send visitors through Cloudflare?', 'yes')
        ->expectsOutputToContain('https://shop.example.com works.')
        ->expectsOutputToContain('Visitors now reach shop.example.com through Cloudflare.')
        ->assertSuccessful();

    Http::assertSent(
        fn (Request $request) => (
            $request->method() === 'POST'
            && $request->url() === 'https://api.cloudflare.com/client/v4/zones/zone/dns_records'
            && $request['content'] === '203.0.113.10'
            && $request['proxied'] === false
        ),
    );

    Http::assertSent(
        fn (Request $request) => $request->method() === 'PATCH' && ($request->data()['proxied'] ?? null) === true,
    );

    Process::assertRan(fn ($process) => $process->command === ['kamal', 'deploy', '--destination', 'qa']);

    expect(File::get("{$this->project->root}/config/deploy.qa.yml"))
        ->toContain("ssl: true\n  hosts:\n    - shop.example.com");
});

it('asks before pointing a domain somewhere new', function () {
    fakeCloudflareZone([[
        'id' => 'old',
        'type' => 'A',
        'name' => 'shop.example.com',
        'content' => '198.51.100.7',
        'proxied' => true,
    ]]);

    $this
        ->artisan('domain:add', ['domains' => ['shop.example.com'], '-e' => 'qa'])
        ->expectsOutputToContain('shop.example.com (A 198.51.100.7)')
        ->expectsConfirmation('Replace them?', 'no')
        ->expectsOutputToContain('Nothing was changed.')
        ->assertFailed();

    Http::assertNotSent(fn (Request $request) => in_array($request->method(), ['POST', 'PATCH', 'DELETE'], true));
});

it('keeps the domain DNS only when the SSL mode would loop and may not change', function () {
    fakeCloudflareZone(sslMode: 'flexible');

    $this
        ->artisan('domain:add', ['domains' => ['shop.example.com'], '-e' => 'qa'])
        ->expectsConfirmation('Deploy now, so the site answers on the new addresses?', 'yes')
        ->expectsConfirmation('Send visitors through Cloudflare?', 'yes')
        ->expectsConfirmation(
            'Cloudflare’s SSL/TLS mode for example.com is Flexible, which would send visitors round in circles. Change it to Full (strict)?',
            'no',
        )
        ->expectsOutputToContain('The domains stay DNS only.')
        ->assertSuccessful();

    Http::assertNotSent(fn (Request $request) => ($request->data()['proxied'] ?? null) === true);
    Http::assertNotSent(
        fn (Request $request) => str_ends_with($request->url(), '/settings/ssl') && $request->method() === 'PATCH',
    );
});

it('uses the Hetzner server’s addresses, including IPv6', function () {
    writeSecrets($this->project, ['CLOUDFLARE_API_TOKEN' => 'cloudflare-token', 'HCLOUD_TOKEN' => 'hetzner-token']);

    Http::fake([
        'api.hetzner.cloud/v1/servers?name=app' => Http::response([
            'servers' => [[
                'id' => 42,
                'name' => 'app',
                'status' => 'running',
                'public_net' => ['ipv4' => ['ip' => '203.0.113.10'], 'ipv6' => ['ip' => '2001:db8::/64']],
            ]],
        ]),
        'api.cloudflare.com/client/v4/zones?name=shop.example.com' => Http::response([
            'result' => [['id' => 'zone', 'name' => 'shop.example.com']],
        ]),
        'api.cloudflare.com/client/v4/zones/zone/dns_records?*' => Http::response(['result' => []]),
        '*' => Http::response(['result' => ['id' => 'record']]),
    ]);

    $this
        ->artisan('domain:add', ['domains' => ['shop.example.com'], '-e' => 'qa'])
        ->expectsOutputToContain('shop.example.com points at 203.0.113.10 and 2001:db8::1.')
        ->expectsConfirmation('Deploy now, so the site answers on the new addresses?', 'no')
        ->assertSuccessful();

    Http::assertSent(
        fn (Request $request) => (
            $request->method() === 'POST'
            && $request['type'] === 'AAAA'
            && $request['content'] === '2001:db8::1'
        ),
    );
});

it('shows what to add when the deploy file cannot be changed safely', function () {
    fakeCloudflareZone();

    File::put("{$this->project->root}/config/deploy.qa.yml", "service: <%= ENV['NAME'] %>\n");

    $this
        ->artisan('domain:add', ['domains' => ['shop.example.com'], '-e' => 'qa'])
        ->expectsOutputToContain('Guppi could not change deploy.qa.yml safely')
        ->assertFailed();
});

it('offers www alongside a bare domain and points both at the server', function () {
    Http::fake([
        'api.cloudflare.com/client/v4/zones?name=example.com' => Http::response([
            'result' => [['id' => 'zone', 'name' => 'example.com']],
        ]),
        'api.cloudflare.com/client/v4/zones/zone/dns_records?*' => Http::response(['result' => []]),
        '*' => Http::response(['result' => ['id' => 'record']]),
    ]);

    $this
        ->artisan('domain:add', ['-e' => 'qa'])
        ->expectsQuestion('Which domain?', 'example.com')
        ->expectsConfirmation('Also serve www.example.com?', 'yes')
        ->expectsOutputToContain('example.com and www.example.com point at 203.0.113.10.')
        ->expectsConfirmation('Deploy now, so the site answers on the new addresses?', 'no')
        ->assertSuccessful();

    Http::assertSent(fn (Request $request) => $request->method() === 'POST' && $request['name'] === 'example.com');
    Http::assertSent(fn (Request $request) => $request->method() === 'POST' && $request['name'] === 'www.example.com');

    expect(File::get("{$this->project->root}/config/deploy.qa.yml"))
        ->toContain("hosts:\n    - example.com\n    - www.example.com");
});

it('keeps names Cloudflare’s free certificate cannot cover out of the proxy', function () {
    Http::fake([
        'api.cloudflare.com/client/v4/zones?name=a.shop.example.com' => Http::response(['result' => []]),
        'api.cloudflare.com/client/v4/zones?name=shop.example.com' => Http::response(['result' => []]),
        'api.cloudflare.com/client/v4/zones?name=example.com' => Http::response([
            'result' => [['id' => 'zone', 'name' => 'example.com']],
        ]),
        'api.cloudflare.com/client/v4/zones/zone/dns_records?*' => Http::response(['result' => []]),
        'https://a.shop.example.com/' => Http::response('Shop'),
        '*' => Http::response(['result' => ['id' => 'record']]),
    ]);

    $this
        ->artisan('domain:add', ['domains' => ['a.shop.example.com'], '-e' => 'qa'])
        ->expectsConfirmation('Deploy now, so the site answers on the new addresses?', 'yes')
        ->expectsOutputToContain(
            'a.shop.example.com stays DNS only, because Cloudflare’s free certificate only covers one level below example.com.',
        )
        ->assertSuccessful();

    Http::assertNotSent(fn (Request $request) => ($request->data()['proxied'] ?? null) === true);
});

it('replaces a CNAME and an AAAA record that point elsewhere', function () {
    fakeCloudflareZone([
        ['id' => 'cname', 'type' => 'CNAME', 'name' => 'shop.example.com', 'content' => 'old.example.net'],
        ['id' => 'six', 'type' => 'AAAA', 'name' => 'shop.example.com', 'content' => '2001:db8::99'],
        ['id' => 'mail', 'type' => 'MX', 'name' => 'shop.example.com', 'content' => 'mail.example.com'],
    ]);

    $this
        ->artisan('domain:add', ['domains' => ['shop.example.com'], '-e' => 'qa'])
        ->expectsConfirmation('Replace them?', 'yes')
        ->expectsConfirmation('Deploy now, so the site answers on the new addresses?', 'no')
        ->assertSuccessful();

    Http::assertSent(
        fn (Request $request) => $request->method() === 'DELETE'
        && str_ends_with($request->url(), '/dns_records/cname'),
    );
    Http::assertSent(
        fn (Request $request) => $request->method() === 'DELETE' && str_ends_with($request->url(), '/dns_records/six'),
    );
    Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/dns_records/mail'));
});

it('refuses something that is not a domain before touching Cloudflare', function () {
    Http::fake();

    $this
        ->artisan('domain:add', ['domains' => ['https://shop.example.com'], '-e' => 'qa'])
        ->expectsOutputToContain('“https://shop.example.com” is not a domain.')
        ->assertFailed();

    Http::assertNothingSent();
});
