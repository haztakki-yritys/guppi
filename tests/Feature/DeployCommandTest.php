<?php

declare(strict_types=1);

use App\Data\Project;
use App\Services\DockerService;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Process;

function kamalConfigOutputWithMysql(string $placement = 'host: 203.0.113.10'): string
{
    return str_replace(
        ":hosts:\n- 203.0.113.10\n",
        ":hosts:\n- 203.0.113.10\n- 203.0.113.20\n",
        kamalConfigOutput(),
    ) . <<<YAML

        :accessories:
          mysql:
            image: mysql:9.7
            {$placement}
        YAML;
}

/**
 * @param  list<string>  $steps
 */
function recordStep(array &$steps, string $step): Closure
{
    return function () use (&$steps, $step) {
        $steps[] = $step;

        return Process::result();
    };
}

/**
 * @return array<string, mixed>
 */
function dockerIsStopped(): array
{
    return [
        "'docker' 'info'*" => Process::result(errorOutput: 'Cannot connect to the Docker daemon', exitCode: 1),
        "'docker' '--version'" => 'Docker version 28.0.1',
    ];
}

beforeEach(fn () => useProject());

it('stops before deploying when Docker is not running', function () {
    App::instance(DockerService::class, new DockerService('Linux'));

    fakeServer(dockerIsStopped());

    $this
        ->artisan('deploy', ['--no-interaction' => true])
        ->expectsOutputToContain('Docker is not running on this machine, and Kamal needs it to build the image. Start it with sudo systemctl start docker.')
        ->assertFailed();

    Process::assertNotRan(fn ($process) => in_array('kamal', (array) $process->command, true));
});

it('tells macOS users to start Docker Desktop', function () {
    App::instance(DockerService::class, new DockerService('Darwin'));

    fakeServer(dockerIsStopped());

    $this
        ->artisan('deploy', ['--no-interaction' => true])
        ->expectsOutputToContain('Docker is not running on this machine, and Kamal needs it to build the image. Start Docker Desktop, or whichever Docker app you use.')
        ->assertFailed();
});

it('says when Docker is not installed', function () {
    fakeServer([
        "'docker' 'info'*" => Process::result(exitCode: 127),
        "'docker' '--version'" => Process::result(exitCode: 127),
    ]);

    $this
        ->artisan('deploy', ['--no-interaction' => true])
        ->expectsOutputToContain('Docker is not installed on this machine')
        ->assertFailed();
});

it('stops before deploying a preview when Docker is not running', function () {
    useProjectOnDisk(exampleSettings());

    fakeServer(dockerIsStopped());

    $this
        ->artisan('preview:deploy', ['name' => 'feature-checkout'])
        ->expectsOutputToContain('Docker is not running on this machine')
        ->assertFailed();

    Process::assertNotRan(fn ($process) => in_array('kamal', (array) $process->command, true));
});

it('boots an accessory the server does not have before deploying', function () {
    $steps = [];

    fakeServer([
        '*kamal* *config*' => kamalConfigOutputWithMysql(),
        '*docker*ps*--all*' => '',
        '*kamal* *accessory*boot*' => recordStep($steps, 'boot'),
        '*kamal* *deploy*' => recordStep($steps, 'deploy'),
    ]);

    $this
        ->artisan('deploy', ['--no-interaction' => true])
        ->expectsOutputToContain('Booting “mysql”, which the server does not have yet.')
        ->expectsOutputToContain('Deployed to “qa”.')
        ->assertSuccessful();

    expect($steps)->toBe(['boot', 'deploy']);

    Process::assertRan(fn ($process) => $process->command === ['kamal', 'accessory', 'boot', 'mysql', '--destination', 'qa']);
});

it('starts a stopped accessory before deploying', function () {
    fakeServer([
        '*kamal* *config*' => kamalConfigOutputWithMysql(),
        '*docker*ps*--all*' => "app-mysql exited\n",
        '*kamal* *accessory*start*' => streamedOutput(''),
        '*kamal* *deploy*' => streamedOutput(''),
    ]);

    $this
        ->artisan('deploy', ['--no-interaction' => true])
        ->expectsOutputToContain('Starting “mysql”, which is stopped.')
        ->assertSuccessful();

    Process::assertRan(fn ($process) => $process->command === ['kamal', 'accessory', 'start', 'mysql', '--destination', 'qa']);
    Process::assertNotRan(fn ($process) => in_array('boot', (array) $process->command, true));
});

it('leaves running accessories alone', function () {
    fakeServer([
        '*kamal* *config*' => kamalConfigOutputWithMysql(),
        '*docker*ps*--all*' => "app-mysql running\n",
        '*kamal* *deploy*' => streamedOutput(''),
    ]);

    $this->artisan('deploy', ['--no-interaction' => true])->assertSuccessful();

    Process::assertNotRan(fn ($process) => in_array('accessory', (array) $process->command, true));
});

it('does not deploy when an accessory fails to boot', function () {
    fakeServer([
        '*kamal* *config*' => kamalConfigOutputWithMysql(),
        '*docker*ps*--all*' => '',
        '*kamal* *accessory*boot*' => Process::result(errorOutput: 'Image not found', exitCode: 1),
        '*kamal* *deploy*' => streamedOutput(''),
    ]);

    $this->artisan('deploy', ['--no-interaction' => true])->assertFailed();

    Process::assertNotRan(fn ($process) => $process->command === ['kamal', 'deploy', '--destination', 'qa']);
});

it('checks an accessory under its own service name', function () {
    fakeServer([
        '*kamal* *config*' => kamalConfigOutputWithMysql("host: 203.0.113.10\n    service: mysql-db"),
        '*docker*ps*--all*' => "mysql-db running\n",
        '*kamal* *deploy*' => streamedOutput(''),
    ]);

    $this->artisan('deploy', ['--no-interaction' => true])->assertSuccessful();

    Process::assertNotRan(fn ($process) => in_array('accessory', (array) $process->command, true));
});

it('checks an accessory on the hosts of the roles it is placed on', function () {
    file_put_contents(app(Project::class)->root . '/config/deploy.yml', <<<'YAML'
        servers:
          web:
            - 203.0.113.10
          db:
            hosts:
              - 203.0.113.20
        YAML);

    fakeServer([
        '*kamal* *config*' => kamalConfigOutputWithMysql('roles: [db]'),
        '*guppi@203.0.113.20*docker*ps*--all*' => "app-mysql exited\n",
        '*kamal* *accessory*start*' => streamedOutput(''),
        '*kamal* *deploy*' => streamedOutput(''),
    ]);

    $this
        ->artisan('deploy', ['--no-interaction' => true])
        ->expectsOutputToContain('Starting “mysql”, which is stopped.')
        ->assertSuccessful();

    Process::assertNotRan(fn ($process) => in_array('guppi@203.0.113.10', (array) $process->command, true)
        && str_contains(end($process->command), '{{.Names}}'));
});

it('checks an accessory on the hosts with its tag, as the destination file places them', function () {
    file_put_contents(app(Project::class)->root . '/config/deploy.yml', <<<'YAML'
        servers:
          web:
            - 203.0.113.10
        YAML);

    file_put_contents(app(Project::class)->root . '/config/deploy.qa.yml', <<<'YAML'
        servers:
          web:
            - 203.0.113.10
            - 203.0.113.20: database
        YAML);

    fakeServer([
        '*kamal* *config*' => kamalConfigOutputWithMysql('tags: [database]'),
        '*guppi@203.0.113.20*docker*ps*--all*' => "app-mysql running\n",
        '*kamal* *deploy*' => streamedOutput(''),
    ]);

    $this->artisan('deploy', ['--no-interaction' => true])->assertSuccessful();

    Process::assertRan(fn ($process) => in_array('guppi@203.0.113.20', (array) $process->command, true)
        && str_contains(end($process->command), '{{.Names}}'));
    Process::assertNotRan(fn ($process) => in_array('accessory', (array) $process->command, true));
});

it('lists a host’s containers once for all the accessories on it', function () {
    fakeServer([
        '*kamal* *config*' => kamalConfigOutputWithMysql() . "\n  redis:\n    image: redis:8\n    host: 203.0.113.10\n",
        '*docker*ps*--all*' => "app-mysql running\napp-redis running\n",
        '*kamal* *deploy*' => streamedOutput(''),
    ]);

    $this->artisan('deploy', ['--no-interaction' => true])->assertSuccessful();

    Process::assertRanTimes(fn ($process) => str_contains((string) end($process->command), '{{.Names}}'), 1);
    Process::assertNotRan(fn ($process) => in_array('accessory', (array) $process->command, true));
});

it('starts a dead accessory before deploying', function () {
    fakeServer([
        '*kamal* *config*' => kamalConfigOutputWithMysql(),
        '*docker*ps*--all*' => "app-mysql dead\n",
        '*kamal* *accessory*start*' => streamedOutput(''),
        '*kamal* *deploy*' => streamedOutput(''),
    ]);

    $this
        ->artisan('deploy', ['--no-interaction' => true])
        ->expectsOutputToContain('Starting “mysql”, which is stopped.')
        ->assertSuccessful();

    Process::assertRan(fn ($process) => $process->command === ['kamal', 'accessory', 'start', 'mysql', '--destination', 'qa']);
});

it('warns about an accessory that keeps restarting', function () {
    fakeServer([
        '*kamal* *config*' => kamalConfigOutputWithMysql(),
        '*docker*ps*--all*' => "app-mysql restarting\n",
        '*kamal* *deploy*' => streamedOutput(''),
    ]);

    $this
        ->artisan('deploy', ['--no-interaction' => true])
        ->expectsOutputToContain('“mysql” is restarting on 203.0.113.10, so the app may not reach it. See why with kamal accessory logs mysql --destination qa.')
        ->assertSuccessful();

    Process::assertNotRan(fn ($process) => in_array('accessory', (array) $process->command, true));
});

it('boots an accessory by hand after checking the host key', function () {
    $steps = [];

    fakeServer([
        '*kamal* *config*' => kamalConfigOutputWithMysql(),
        '*BatchMode=yes*--*true*' => recordStep($steps, 'host key'),
        '*docker*ps*--all*' => '',
        '*kamal* *accessory*boot*' => recordStep($steps, 'boot'),
    ]);

    $this
        ->artisan('accessory:boot', ['name' => 'mysql', '--no-interaction' => true])
        ->expectsOutputToContain('Booted “mysql” on “qa”.')
        ->assertSuccessful();

    expect($steps[0])->toBe('host key')->and(end($steps))->toBe('boot');

    Process::assertRan(fn ($process) => $process->command === ['kamal', 'accessory', 'boot', 'mysql', '--destination', 'qa']);
});

it('refuses to boot an accessory Kamal does not know', function () {
    fakeServer(['*kamal* *config*' => kamalConfigOutputWithMysql()]);

    $this
        ->artisan('accessory:boot', ['name' => 'redis', '--no-interaction' => true])
        ->expectsOutputToContain('“qa” has no accessory called “redis”. It has “mysql”.')
        ->assertFailed();

    Process::assertNotRan(fn ($process) => in_array('accessory', (array) $process->command, true));
});

it('offers to start an accessory Kamal would skip because its container is stopped', function () {
    fakeServer([
        '*kamal* *config*' => kamalConfigOutputWithMysql(),
        '*docker*ps*--all*' => "app-mysql exited\n",
        '*kamal* *accessory*start*' => streamedOutput(''),
    ]);

    $this
        ->artisan('accessory:boot', ['name' => 'mysql', '-e' => 'qa'])
        ->expectsOutputToContain('“mysql” already exists on “qa”, but it is stopped.')
        ->expectsConfirmation('Start it?', 'yes')
        ->expectsOutputToContain('Started “mysql” on “qa”.')
        ->doesntExpectOutputToContain('Booted')
        ->assertSuccessful();

    Process::assertRan(fn ($process) => $process->command === ['kamal', 'accessory', 'start', 'mysql', '--destination', 'qa']);
    Process::assertNotRan(fn ($process) => in_array('boot', (array) $process->command, true));
});

it('says there is nothing to boot when the accessory already exists', function () {
    fakeServer([
        '*kamal* *config*' => kamalConfigOutputWithMysql(),
        '*docker*ps*--all*' => "app-mysql running\n",
    ]);

    $this
        ->artisan('accessory:boot', ['name' => 'mysql', '--no-interaction' => true])
        ->expectsOutputToContain('“mysql” already exists on “qa”, so there was nothing to boot.')
        ->doesntExpectOutputToContain('Booted')
        ->assertSuccessful();

    Process::assertNotRan(fn ($process) => in_array('accessory', (array) $process->command, true));
});

it('asks before booting an accessory on a protected environment', function () {
    fakeServer([
        '*kamal* *config*' => kamalConfigOutputWithMysql(),
        '*docker*ps*--all*' => '',
        '*kamal* *accessory*boot*' => streamedOutput(''),
    ]);

    $this
        ->artisan('accessory:boot', ['name' => 'mysql', '-e' => 'production'])
        ->expectsQuestion('Type “production” to boot “mysql”', 'production')
        ->assertSuccessful();

    Process::assertRan(fn ($process) => $process->command === ['kamal', 'accessory', 'boot', 'mysql']);
});
