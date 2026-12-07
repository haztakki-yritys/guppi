<?php

declare(strict_types=1);

use App\Services\ScriptService;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    $this->root = sys_get_temp_dir() . '/guppi-cloudflared-' . bin2hex(random_bytes(4));

    File::ensureDirectoryExists("{$this->root}/bin");
    File::ensureDirectoryExists("{$this->root}/etc/systemd/system");

    foreach (['systemctl', 'systemd-run'] as $command) {
        File::put("{$this->root}/bin/{$command}", <<<SH
            #!/bin/sh
            echo "{$command} \$*" >> "{$this->root}/calls"
            if [ "\$1 \$2" = 'is-active --quiet' ]; then exit "\$FAKE_ACTIVE"; fi
            exit 0
            SH);
    }

    File::put("{$this->root}/bin/cloudflared", "#!/bin/sh\nexit 0\n");

    foreach (File::files("{$this->root}/bin") as $file) {
        chmod($file->getPathname(), 0755);
    }
});

afterEach(fn () => File::deleteDirectory($this->root));

/**
 * The script runs as root on the server, so its paths
 * move into a folder this test owns and its system
 * commands only write down how they were called.
 *
 * @return array{output: string, calls: string}
 */
function runCloudflaredScript(string $root, string $token, string $replace, bool $active): array
{
    $script = str_replace(
        ['/etc/guppi', '/etc/systemd/system'],
        ["{$root}/etc/guppi", "{$root}/etc/systemd/system"],
        App::make(ScriptService::class)->script('cloudflared', [
            'CLOUDFLARED_TOKEN' => $token,
            'CLOUDFLARED_REPLACE_TOKEN' => $replace,
        ]),
    );

    File::delete("{$root}/calls");

    $result = Process::env([
        'PATH' => "{$root}/bin:" . getenv('PATH'),
        'FAKE_ACTIVE' => $active ? '0' : '3',
    ])->run(['bash', '-c', $script]);

    expect($result->successful())->toBeTrue($result->errorOutput());

    return ['output' => $result->output(), 'calls' => (string) @file_get_contents("{$root}/calls")];
}

it('runs cloudflared with the tunnel token from the secrets without replacing a token already on the server', function () {
    $project = useProjectOnDisk(exampleSettings());

    writeSecrets($project, ['CLOUDFLARE_TUNNEL_TOKEN' => 'tunnel-token']);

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

    Process::assertRan(
        fn ($process) => (
            str_contains((string) $process->input, "CLOUDFLARED_TOKEN='tunnel-token'")
            && str_contains((string) $process->input, "CLOUDFLARED_REPLACE_TOKEN='no'")
        ),
    );
});

it('connects a new server and starts cloudflared straight away', function () {
    $run = runCloudflaredScript($this->root, 'new-token', 'no', active: false);

    expect(File::get("{$this->root}/etc/guppi/cloudflared.env"))->toBe("TUNNEL_TOKEN=new-token\n");
    expect(File::get("{$this->root}/etc/systemd/system/cloudflared.service"))
        ->toContain("EnvironmentFile={$this->root}/etc/guppi/cloudflared.env");
    expect($run['calls'])->toContain('systemctl restart cloudflared')->not->toContain('systemd-run');
});

it('leaves a running cloudflared alone when its token has not changed', function () {
    runCloudflaredScript($this->root, 'live-token', 'no', active: false);

    $run = runCloudflaredScript($this->root, 'live-token', 'no', active: true);

    expect($run['output'])->toContain('cloudflared already runs with this token.');
    expect($run['calls'])->not->toContain('restart');
});

it('never replaces another tunnel’s token unless server:tunnel asks', function () {
    runCloudflaredScript($this->root, 'live-token', 'no', active: false);

    $run = runCloudflaredScript($this->root, 'stale-token', 'no', active: true);

    expect($run['output'])->toContain('Run guppi server:tunnel to change the tunnel.');
    expect($run['calls'])->not->toContain('restart');
    expect(File::get("{$this->root}/etc/guppi/cloudflared.env"))->toBe("TUNNEL_TOKEN=live-token\n");
});

it('restarts a running cloudflared only after this SSH session can end', function () {
    runCloudflaredScript($this->root, 'old-token', 'no', active: false);

    $run = runCloudflaredScript($this->root, 'new-token', 'yes', active: true);

    expect(File::get("{$this->root}/etc/guppi/cloudflared.env"))->toBe("TUNNEL_TOKEN=new-token\n");
    expect(explode("\n", trim($run['calls'])))
        ->toContain('systemd-run --quiet --on-active=5 systemctl restart cloudflared')
        ->not->toContain('systemctl restart cloudflared');
});
