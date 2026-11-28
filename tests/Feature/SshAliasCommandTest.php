<?php

declare(strict_types=1);

use App\Data\Project;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    useProject(['default' => 'production', 'name' => 'example']);

    fakeServer(['*ssh*-G*' => Process::result(exitCode: 255)]);

    $this->config = getenv('HOME') . '/.ssh/config';

    File::ensureDirectoryExists(dirname($this->config));
});

it('adds the default environment’s server above every other host', function () {
    File::put($this->config, "Include ~/.ssh/work\n\nHost *\n    User someone-else\n");

    $this->artisan('ssh:alias', ['-e' => 'production'])->assertSuccessful();

    $knownHosts = App::make(Project::class)->knownHostsPath();

    expect(File::get($this->config))
        ->toBe(implode("\n", [
            'Include ~/.ssh/work',
            '',
            '# Guppi begins example',
            'Host example',
            '    HostName 203.0.113.10',
            '    User guppi',
            '    Port 2222',
            "    UserKnownHostsFile {$knownHosts}",
            '# Guppi ends example',
            '',
            'Host *',
            '    User someone-else',
            '',
        ]));

    expect(fileperms($this->config) & 0777)->toBe(0600);
});

it('names other environments after the project and the environment', function () {
    $this->artisan('ssh:alias', ['-e' => 'qa'])->assertSuccessful();

    expect(File::get($this->config))->toContain("Host example-qa\n");
});

it('replaces its own alias instead of adding it twice', function () {
    $this->artisan('ssh:alias', ['-e' => 'qa'])->assertSuccessful();

    $this
        ->artisan('ssh:alias', ['-e' => 'qa', '--proxy-command' => 'cloudflared access ssh --hostname %h'])
        ->assertSuccessful();

    expect(substr_count(File::get($this->config), 'Host example-qa'))
        ->toBe(1)
        ->and(File::get($this->config))
        ->toContain("    ProxyCommand cloudflared access ssh --hostname %h\n");
});

it('leaves a host it did not add alone', function () {
    File::put($this->config, "Host example-qa\n    HostName 198.51.100.1\n");

    $this
        ->artisan('ssh:alias', ['-e' => 'qa'])
        ->expectsOutputToContain('already has a Host “example-qa” that Guppi didn’t add')
        ->assertFailed();

    expect(File::get($this->config))->toBe("Host example-qa\n    HostName 198.51.100.1\n");
});

it('removes its alias and nothing else', function () {
    File::put($this->config, "Host other\n    HostName 198.51.100.1\n");

    $this->artisan('ssh:alias', ['-e' => 'qa'])->assertSuccessful();

    $this->artisan('ssh:alias', ['-e' => 'qa', '--remove' => true])->assertSuccessful();

    expect(File::get($this->config))->toBe("Host other\n    HostName 198.51.100.1\n");
});

it('keeps a linked config a link', function () {
    $target = getenv('HOME') . '/dotfiles-ssh-config';

    File::put($target, "Host other\n");

    symlink($target, $this->config);

    $this->artisan('ssh:alias', ['-e' => 'qa'])->assertSuccessful();

    expect(is_link($this->config))
        ->toBeTrue()
        ->and(File::get($target))
        ->toContain('Host example-qa');
});

it('refuses an alias that could break the file', function () {
    $this
        ->artisan('ssh:alias', ['alias' => 'bad alias', '-e' => 'qa'])
        ->expectsOutputToContain('cannot be an SSH alias')
        ->assertFailed();
});

it('warns when settings above every host would win over the alias', function () {
    fakeServer(['*ssh*-G*' => "hostname 203.0.113.10\nuser haz\nport 2222\n"]);

    File::put($this->config, "User haz\n");

    $this
        ->artisan('ssh:alias', ['-e' => 'qa'])
        ->expectsOutputToContain('Settings earlier in ~/.ssh/config, outside any Host block, win over the alias')
        ->assertSuccessful();
});

it('keeps Windows line endings and spots Host written with an equals sign', function () {
    File::put($this->config, "Host=example-qa\r\n    HostName 198.51.100.1\r\n");

    $this->artisan('ssh:alias', ['-e' => 'qa'])->assertFailed();

    File::put($this->config, "Host other\r\n");

    $this->artisan('ssh:alias', ['-e' => 'qa'])->assertSuccessful();

    expect(File::get($this->config))->toContain("Host example-qa\r\n")->toEndWith("Host other\r\n");
});
