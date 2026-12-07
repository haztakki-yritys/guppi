<?php

declare(strict_types=1);

use App\Data\Project;
use Illuminate\Process\FakeProcessDescription;
use Illuminate\Support\Facades\Process;

beforeEach(fn () => useProject([
    'previews' => ['base' => 'qa', 'host' => '{name}-preview.example.com'],
]));

/**
 * @param  list<string>  $variables
 * @param  array<string, string>  $networks
 */
function dockerInspectOutput(
    string $image = 'mysql:9.7',
    array $variables = ['MYSQL_DATABASE=app', 'MYSQL_USER=app_user', 'MYSQL_PASSWORD=very-secret', 'MYSQL_ROOT_PASSWORD=root-secret'],
    array $networks = ['kamal' => '172.18.0.5'],
    bool $running = true,
): string {
    return json_encode([[
        'Config' => ['Image' => $image, 'Env' => $variables],
        'State' => ['Running' => $running],
        'NetworkSettings' => [
            'Networks' => array_map(fn (string $address) => ['IPAddress' => $address], $networks),
        ],
    ]], JSON_THROW_ON_ERROR);
}

function kamalConfigWithDatabaseSecrets(string $mysqlSecrets = '[MYSQL_PASSWORD, MYSQL_ROOT_PASSWORD]'): string
{
    return kamalConfigOutput() . <<<YAML

        :accessories:
          mysql:
            image: mysql:9.7
            host: 203.0.113.10
            env:
              secret: {$mysqlSecrets}
          postgres:
            image: postgres:18
            host: 203.0.113.10
            env:
              secret: [POSTGRES_PASSWORD]
        YAML;
}

function writeKamalSecrets(string $file, string $contents): void
{
    $folder = app(Project::class)->root . '/.kamal';

    if (! is_dir($folder)) {
        mkdir($folder);
    }

    file_put_contents("{$folder}/{$file}", $contents);
}

function openTunnel(): FakeProcessDescription
{
    return streamedOutput("guppi-tunnel-open\n");
}

/**
 * @return list<string>
 */
function tunnelCommand(): array
{
    $command = null;

    Process::assertRan(function ($process) use (&$command) {
        if (in_array('-L', $process->command, true)) {
            $command = $process->command;

            return true;
        }

        return false;
    });

    return $command;
}

it('prints what a database client needs without the password', function () {
    writeKamalSecrets('secrets.qa', "MYSQL_PASSWORD=very-secret\n");

    fakeServer([
        '*kamal* *config*' => kamalConfigWithDatabaseSecrets(),
        '*docker*inspect*' => dockerInspectOutput(),
        '*LocalCommand*' => openTunnel(),
    ]);

    $this
        ->artisan('db:tunnel', ['--port' => '13306', '--no-interaction' => true])
        ->expectsOutputToContain('Opened a tunnel to the MySQL database of “qa”.')
        ->expectsOutputToContain(implode("\n", [
            ' │ Host     │ 127.0.0.1 │',
            ' │ Port     │ 13306     │',
            ' │ User     │ app_user  │',
            ' │ Database │ app       │',
        ]))
        ->expectsOutputToContain('The password is Kamal’s MYSQL_PASSWORD secret, set in .kamal/secrets.qa.')
        ->doesntExpectOutputToContain('very-secret')
        ->assertSuccessful();
});

it('forwards a port on this machine to the accessory on the Kamal network', function () {
    fakeServer([
        '*docker*inspect*' => dockerInspectOutput(networks: ['bridge' => '172.17.0.2', 'kamal' => '172.18.0.5']),
        '*LocalCommand*' => openTunnel(),
    ]);

    $this->artisan('db:tunnel', ['--port' => '13306', '--no-interaction' => true])->assertSuccessful();

    Process::assertRan(fn ($process) => str_ends_with(
        end($process->command),
        "'docker' 'inspect' '--type' 'container' 'app-mysql'",
    ));

    $command = tunnelCommand();

    expect($command)
        ->toContain('127.0.0.1:13306:172.18.0.5:3306')
        ->toContain('guppi@203.0.113.10')
        ->toContain('2222')
        ->toContain('ExitOnForwardFailure=yes')
        ->toContain('ControlPath=none')
        ->toContain('UserKnownHostsFile=' . app(Project::class)->knownHostsPath());
});

it('picks a free port when none is given', function () {
    fakeServer([
        '*docker*inspect*' => dockerInspectOutput(),
        '*LocalCommand*' => openTunnel(),
    ]);

    $this->artisan('db:tunnel', ['--no-interaction' => true])->assertSuccessful();

    $forward = collect(tunnelCommand())->first(fn (string $part) => str_starts_with($part, '127.0.0.1:'));

    [, $port] = explode(':', $forward);

    expect((int) $port)->toBeGreaterThan(0)->toBeLessThanOrEqual(65535);

    $socket = stream_socket_server("tcp://127.0.0.1:{$port}");

    expect($socket)->not->toBeFalse();

    fclose($socket);
});

it('signs in as root when the accessory has no user of its own', function () {
    writeKamalSecrets('secrets-common', "MYSQL_ROOT_PASSWORD=root-secret\n");
    writeKamalSecrets('secrets', "OTHER=value\n");

    fakeServer([
        '*kamal* *config*' => kamalConfigWithDatabaseSecrets(),
        '*docker*inspect*' => dockerInspectOutput(variables: ['MYSQL_DATABASE=app', 'MYSQL_ROOT_PASSWORD=root-secret']),
        '*LocalCommand*' => openTunnel(),
    ]);

    $this
        ->artisan('db:tunnel', ['--port' => '13306', '--environment' => 'production', '--force' => true, '--no-interaction' => true])
        ->expectsOutputToContain('root')
        ->expectsOutputToContain('The password is Kamal’s MYSQL_ROOT_PASSWORD secret, set in .kamal/secrets-common.')
        ->doesntExpectOutputToContain('root-secret')
        ->assertSuccessful();
});

it('names the Kamal secret an aliased variable comes from', function () {
    writeKamalSecrets('secrets-common', "QA_DB_PASSWORD=common\n");
    writeKamalSecrets('secrets.qa', "export QA_DB_PASSWORD=very-secret\n");

    fakeServer([
        '*kamal* *config*' => kamalConfigWithDatabaseSecrets('[MYSQL_PASSWORD:QA_DB_PASSWORD]'),
        '*docker*inspect*' => dockerInspectOutput(),
        '*LocalCommand*' => openTunnel(),
    ]);

    $this
        ->artisan('db:tunnel', ['--port' => '13306', '--no-interaction' => true])
        ->expectsOutputToContain('The password is Kamal’s QA_DB_PASSWORD secret, set in .kamal/secrets.qa.')
        ->assertSuccessful();
});

it('names the container’s variable when the password is not a Kamal secret', function () {
    fakeServer([
        '*docker*inspect*' => dockerInspectOutput(),
        '*LocalCommand*' => openTunnel(),
    ]);

    $this
        ->artisan('db:tunnel', ['--port' => '13306', '--no-interaction' => true])
        ->expectsOutputToContain('The password is the container’s MYSQL_PASSWORD variable, which Kamal sets from the accessory’s env.')
        ->doesntExpectOutputToContain('Kamal’s MYSQL_PASSWORD secret')
        ->assertSuccessful();
});

it('opens a tunnel to PostgreSQL', function () {
    fakeServer([
        '*kamal* *config*' => kamalConfigWithDatabaseSecrets(),
        '*docker*inspect*' => dockerInspectOutput(
            image: 'postgres:18',
            variables: ['POSTGRES_USER=app_user', 'POSTGRES_DB=app', 'POSTGRES_PASSWORD=very-secret'],
        ),
        '*LocalCommand*' => openTunnel(),
    ]);

    $this
        ->artisan('db:tunnel', ['accessory' => 'postgres', '--port' => '15432', '--no-interaction' => true])
        ->expectsOutputToContain('Opened a tunnel to the PostgreSQL database of “qa”.')
        ->expectsOutputToContain('The password is Kamal’s POSTGRES_PASSWORD secret')
        ->assertSuccessful();

    expect(tunnelCommand())->toContain('127.0.0.1:15432:172.18.0.5:5432');

    Process::assertRan(fn ($process) => str_ends_with(end($process->command), "'container' 'app-postgres'"));
});

it('opens a preview’s database in the base environment’s MySQL', function () {
    fakeServer([
        '*kamal* *config*' => kamalConfigWithDatabaseSecrets(),
        '*docker*inspect*' => dockerInspectOutput(),
        '*LocalCommand*' => openTunnel(),
    ]);

    $this
        ->artisan('db:tunnel', ['--port' => '13306', '--environment' => 'preview:checkout', '--no-interaction' => true])
        ->expectsOutputToContain('preview_checkout')
        ->expectsOutputToContain('The password is Kamal’s MYSQL_ROOT_PASSWORD secret')
        ->assertSuccessful();
});

it('asks before opening a tunnel to a protected environment', function () {
    fakeServer();

    $this
        ->artisan('db:tunnel', ['--environment' => 'production', '--no-interaction' => true])
        ->assertFailed();

    Process::assertDidntRun(fn ($process) => in_array('-L', $process->command, true));
});

it('explains when the accessory is missing', function () {
    fakeServer([
        '*docker*inspect*' => Process::result(errorOutput: 'Error: No such container: app-mysql', exitCode: 1),
    ]);

    $this
        ->artisan('db:tunnel', ['--no-interaction' => true])
        ->expectsOutputToContain('The server for “qa” has no app-mysql container.')
        ->assertFailed();
});

it('says why the accessory could not be looked up', function () {
    fakeServer([
        '*docker*inspect*' => Process::result(errorOutput: 'Host key verification failed.', exitCode: 255),
    ]);

    $this
        ->artisan('db:tunnel', ['--no-interaction' => true])
        ->expectsOutputToContain('Guppi could not look up the app-mysql container on the server for “qa”. Host key verification failed.')
        ->doesntExpectOutputToContain('has no app-mysql container')
        ->assertFailed();
});

it('tunnels to an accessory under its own service name', function () {
    fakeServer([
        '*kamal* *config*' => kamalConfigOutput() . <<<'YAML'

            :accessories:
              mysql:
                image: mysql:9.7
                host: 203.0.113.10
                service: mysql-db
            YAML,
        '*docker*inspect*' => dockerInspectOutput(),
        '*LocalCommand*' => openTunnel(),
    ]);

    $this->artisan('db:tunnel', ['--port' => '13306', '--no-interaction' => true])->assertSuccessful();

    Process::assertRan(fn ($process) => str_ends_with(end($process->command), "'container' 'mysql-db'"));
});

it('tunnels to the host the accessory runs on', function () {
    fakeServer([
        '*kamal* *config*' => str_replace(":hosts:\n- 203.0.113.10\n", ":hosts:\n- 203.0.113.10\n- 203.0.113.20\n", kamalConfigOutput()) . <<<'YAML'

            :accessories:
              mysql:
                image: mysql:9.7
                host: 203.0.113.20
            YAML,
        '*guppi@203.0.113.20*docker*inspect*' => dockerInspectOutput(),
        '*LocalCommand*' => openTunnel(),
    ]);

    $this->artisan('db:tunnel', ['--port' => '13306', '--no-interaction' => true])->assertSuccessful();

    expect(tunnelCommand())->toContain('guppi@203.0.113.20')->not->toContain('guppi@203.0.113.10');
});

it('explains when the accessory is stopped', function () {
    fakeServer(['*docker*inspect*' => dockerInspectOutput(running: false)]);

    $this
        ->artisan('db:tunnel', ['--no-interaction' => true])
        ->expectsOutputToContain('The app-mysql container is not running.')
        ->assertFailed();
});

it('refuses an accessory that is not a database', function () {
    fakeServer(['*docker*inspect*' => dockerInspectOutput(image: 'redis:8')]);

    $this
        ->artisan('db:tunnel', ['accessory' => 'redis', '--no-interaction' => true])
        ->expectsOutputToContain('but app-redis runs redis:8.')
        ->assertFailed();
});

it('refuses a port that is not a number', function () {
    fakeServer();

    $this
        ->artisan('db:tunnel', ['--port' => '99999', '--no-interaction' => true])
        ->expectsOutputToContain('“99999” is not a port.')
        ->assertFailed();
});

it('says why the tunnel could not open', function () {
    fakeServer([
        '*docker*inspect*' => dockerInspectOutput(),
        '*LocalCommand*' => Process::describe()
            ->errorOutput('bind [127.0.0.1]:13306: Address already in use')
            ->exitCode(255),
    ]);

    $this
        ->artisan('db:tunnel', ['--port' => '13306', '--no-interaction' => true])
        ->expectsOutputToContain('The tunnel could not open. bind [127.0.0.1]:13306: Address already in use')
        ->doesntExpectOutputToContain('Opened a tunnel')
        ->assertFailed();
});
