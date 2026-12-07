<?php

declare(strict_types=1);

use App\Services\DockerService;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;

function projectWithKamalConfig(): string
{
    $root = sys_get_temp_dir() . '/guppi-doctor-' . uniqid();

    TemporaryFolders::remember($root);

    mkdir("{$root}/config", recursive: true);

    touch("{$root}/config/deploy.yml");

    touch("{$root}/config/deploy.qa.yml");

    return $root;
}

it('passes when everything is in place', function () {
    useProject(root: projectWithKamalConfig());

    fakeServer([
        "'kamal' 'version'" => '2.12.0',
        "'ssh' '-V'" => '',
        "'git' '--version'" => 'git version 2.49.0',
        "'age' '--version'" => 'v1.2.1',
        "'zstd' '--version'" => 'v1.5.6',
        '*command -v ssh-keygen*' => '/usr/bin/ssh-keygen',
        '*git*fetch*' => '',
        '*rev-list*--count*' => '0',
        '*gh*release*view*' => 'v1.0.0',
        '*docker*version*' => '28.0.1',
    ]);

    expect(Artisan::call('doctor'))->toBe(0);

    expect(Artisan::output())
        ->toContain('Guppi is up to date')
        ->toMatch('/Docker is running \.+ Yes/')
        ->toMatch('/qa can be reached and runs Docker \.+ Yes/');
});

it('fails when a server cannot be reached', function () {
    useProject(root: projectWithKamalConfig());

    fakeServer([
        "'kamal' 'version'" => '2.12.0',
        "'ssh' '-V'" => '',
        "'git' '--version'" => 'git version 2.49.0',
        "'age' '--version'" => 'v1.2.1',
        "'zstd' '--version'" => 'v1.5.6',
        '*command -v ssh-keygen*' => '/usr/bin/ssh-keygen',
        '*git*fetch*' => '',
        '*rev-list*--count*' => '0',
        '*gh*release*view*' => 'v1.0.0',
        '*docker*version*' => Process::result(errorOutput: 'Connection timed out', exitCode: 255),
    ]);

    $this->artisan('doctor')->assertFailed();
});

it('fails when the project has no Kamal config', function () {
    $root = sys_get_temp_dir() . '/guppi-without-kamal-' . uniqid();

    TemporaryFolders::remember($root);

    mkdir($root);

    useProject(root: $root);

    fakeServer([
        "'kamal' 'version'" => '2.12.0',
        "'ssh' '-V'" => '',
        "'git' '--version'" => 'git version 2.49.0',
        "'age' '--version'" => 'v1.2.1',
        "'zstd' '--version'" => 'v1.5.6',
        '*command -v ssh-keygen*' => '/usr/bin/ssh-keygen',
        '*git*fetch*' => '',
        '*rev-list*--count*' => '0',
        '*gh*release*view*' => 'v1.0.0',
        '*docker*version*' => '28.0.1',
    ]);

    $this->artisan('doctor')->assertFailed();
});

/**
 * @return array<string, mixed>
 */
function healthyMachine(): array
{
    return [
        "'kamal' 'version'" => '2.12.0',
        "'ssh' '-V'" => '',
        "'git' '--version'" => 'git version 2.49.0',
        "'age' '--version'" => 'v1.2.1',
        "'zstd' '--version'" => 'v1.5.6',
        '*command -v ssh-keygen*' => '/usr/bin/ssh-keygen',
        '*git*fetch*' => '',
        '*rev-list*--count*' => '0',
        '*gh*release*view*' => 'v1.0.0',
        '*docker*version*' => '28.0.1',
    ];
}

it('fails when Docker is installed but not running', function () {
    App::instance(DockerService::class, new DockerService('Linux'));

    useProject(root: projectWithKamalConfig());

    fakeServer([
        "'docker' 'info'*" => Process::result(errorOutput: 'Cannot connect to the Docker daemon', exitCode: 1),
        "'docker' '--version'" => 'Docker version 28.0.1',
        ...healthyMachine(),
    ]);

    expect(Artisan::call('doctor'))->toBe(1);

    expect(Artisan::output())
        ->toMatch('/Docker is installed \.+ Yes/')
        ->toMatch('/Docker is running \.+ No, start it with sudo systemctl start docker/');
});

it('does not say how to start Docker when it is not installed', function () {
    App::instance(DockerService::class, new DockerService('Linux'));

    useProject(root: projectWithKamalConfig());

    fakeServer([
        "'docker' 'info'*" => Process::result(exitCode: 127),
        "'docker' '--version'" => Process::result(exitCode: 127),
        ...healthyMachine(),
    ]);

    expect(Artisan::call('doctor'))->toBe(1);

    expect(Artisan::output())
        ->toMatch('/Docker is installed \.+ No/')
        ->not->toContain('Docker is running')
        ->not->toContain('systemctl');
});

it('warns when bootstrap/app.php trusts only some hosts', function () {
    $root = projectWithKamalConfig();

    mkdir("{$root}/bootstrap");

    file_put_contents("{$root}/bootstrap/app.php", <<<'PHP'
        <?php

        return Application::configure(basePath: dirname(__DIR__))
            ->withMiddleware(function (Middleware $middleware): void {
                $middleware->trustHosts();
            })
            ->create();
        PHP);

    useProject(root: $root);

    fakeServer(healthyMachine());

    $this
        ->artisan('doctor')
        ->expectsOutputToContain('Probably not, bootstrap/app.php calls trustHosts()')
        ->expectsOutputToContain('Kamal’s proxy checks /up using the container’s own address as the host.')
        ->assertSuccessful();
});

it('does not warn about trustHosts() when it is only in a comment', function () {
    $root = projectWithKamalConfig();

    mkdir("{$root}/bootstrap");

    file_put_contents("{$root}/bootstrap/app.php", <<<'PHP'
        <?php

        return Application::configure(basePath: dirname(__DIR__))
            ->withMiddleware(function (Middleware $middleware): void {
                // $middleware->trustHosts();
            })
            ->create();
        PHP);

    useProject(root: $root);

    fakeServer(healthyMachine());

    $this
        ->artisan('doctor')
        ->doesntExpectOutputToContain('calls trustHosts()')
        ->assertSuccessful();
});
