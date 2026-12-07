<?php

declare(strict_types=1);

use App\Data\Project;
use App\Services\DateFormatService;
use App\Services\SecretService;
use App\Services\TerminalService;
use App\Settings\UserSettings;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Process\FakeProcessDescription;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Yaml\Yaml;

/**
 * @param  array<string, mixed>  $overrides
 */
function useProject(array $overrides = [], ?string $root = null): Project
{
    $settings = array_replace_recursive([
        'default' => 'qa',
        'timezone' => 'Europe/Helsinki',
        'environments' => [
            'production' => ['protected' => true],
            'qa' => ['destination' => 'qa'],
        ],
        'laravel' => ['queues' => ['default', 'images']],
    ], $overrides);

    $project = Project::fromSettings($root ?? temporaryProjectRoot(), $settings);

    App::instance(Project::class, $project);
    App::instance(DateFormatService::class, new DateFormatService($project->timezone() ?? 'UTC'));
    App::instance(TerminalService::class, new TerminalService(interactive: false));
    App::forgetInstance(SecretService::class);

    return $project;
}

function kamalConfigOutput(string $version = 'abc123def4567890'): string
{
    return <<<YAML
        ---
        :roles:
        - web
        - queue
        :hosts:
        - 203.0.113.10
        :primary_host: 203.0.113.10
        :version: {$version}
        :service_with_version: app-{$version}
        :ssh_options:
          :user: guppi
          :port: 2222
          :keepalive: true
          :log_level: :fatal
        YAML;
}

/**
 * @param  array<string, string>  $overrides
 */
function dockerContainerLine(array $overrides = []): string
{
    return json_encode(array_replace([
        'name' => 'app-web-qa-abc123def4567890',
        'image' => 'ghcr.io/example/app:abc123def4567890',
        'state' => 'running',
        'status' => 'Up 2 hours (healthy)',
        'created' => '2026-11-27 12:00:00 +0000 UTC',
        'role' => 'web',
        'destination' => 'qa',
    ], $overrides), JSON_THROW_ON_ERROR);
}

/**
 * @param  list<string>  $lines
 */
function dockerContainers(array $lines): string
{
    return implode("\n", $lines) . "\n";
}

/**
 * @param  array<string, mixed>  $fakes
 */
function fakeServer(array $fakes = []): void
{
    Process::preventStrayProcesses();

    Process::fake(array_merge(['*replace-host-key*' => Process::result(exitCode: 3)], $fakes)
    + [
        '*kamal* *config*' => kamalConfigOutput(),
        '*BatchMode=yes*--*true*' => '',
        '*git*rev-parse*' => '',
        '*git*check-ignore*' => '',
        '*docker*ps*--all*' => dockerContainers([dockerContainerLine()]),
        "'docker' 'info'*" => '28.0.1',
    ]);
}

function streamedOutput(string $output): FakeProcessDescription
{
    return Process::describe()->output($output);
}

function temporaryProjectRoot(): string
{
    $root = sys_get_temp_dir() . '/guppi-test-' . bin2hex(random_bytes(4));

    TemporaryFolders::remember($root);

    mkdir("{$root}/config", recursive: true);

    touch("{$root}/config/deploy.yml");

    return $root;
}

/**
 * @param  array<string, mixed>  $settings
 */
function useProjectOnDisk(array $settings): Project
{
    $root = temporaryProjectRoot();

    file_put_contents("{$root}/guppi.yml", Yaml::dump($settings, 6, 2));

    $project = Project::fromFile("{$root}/guppi.yml");

    App::instance(Project::class, $project);
    App::instance(DateFormatService::class, new DateFormatService('Europe/Helsinki'));
    App::instance(TerminalService::class, new TerminalService(interactive: false));
    App::forgetInstance(SecretService::class);

    return $project;
}

/**
 * @return array<string, mixed>
 */
function exampleSettings(): array
{
    return [
        'name' => 'example',
        'default' => 'qa',
        'timezone' => 'Europe/Helsinki',
        'environments' => [
            'production' => ['protected' => true, 'branch' => 'master'],
            'qa' => ['destination' => 'qa', 'branch' => ['qa', 'release/*']],
        ],
        'server' => ['name' => 'app', 'firewall' => 'app-firewall', 'ssh_keys' => ['laptop']],
        'laravel' => ['role' => 'web'],
        'backups' => [
            'environment' => 'production',
            'public_key' => 'age1examplepublickey',
            'alerts' => ['ops@example.com'],
            'files' => ['volumes' => ['app-storage']],
            'verify_tables' => ['orders'],
            'destinations' => [
                'germany' => [
                    'endpoint' => 'https://fsn1.your-objectstorage.com',
                    'region' => 'fsn1',
                    'bucket' => 'app-backups',
                ],
            ],
        ],
        'previews' => [
            'base' => 'qa',
            'host' => '{name}-preview.example.com',
            'reverb_host' => '{name}-preview-reverb.example.com',
            'seeder' => 'DevelopmentSeeder',
        ],
        'access' => [
            'email_domains' => ['example.com'],
            'applications' => ['Admin' => 'example.com/admin'],
        ],
    ];
}

/**
 * @param  array<string, string>  $secrets
 */
function writeSecrets(Project $project, array $secrets): void
{
    $lines = array_map(fn (string $name, string $value) => "{$name}=\"{$value}\"", array_keys($secrets), $secrets);

    file_put_contents($project->secretsPath(), implode("\n", $lines) . "\n");

    App::forgetInstance(SecretService::class);
}

class TemporaryFolders
{
    /**
     * @var list<string>
     */
    private static array $folders = [];

    public static function remember(string $folder): void
    {
        self::$folders[] = $folder;
    }

    public static function removeAll(): void
    {
        foreach (self::$folders as $folder) {
            new Filesystem()->deleteDirectory($folder);
        }

        self::$folders = [];
    }
}

/**
 * @param  array<string, string>  $tokens
 */
function saveAccount(string $provider, string $name, array $tokens): string
{
    $path = UserSettings::accountsFolder() . "/{$provider}/{$name}.env";

    File::ensureDirectoryExists(dirname($path));

    file_put_contents(
        $path,
        implode("\n", array_map(fn (string $key, string $value) => "{$key}=\"{$value}\"", array_keys($tokens), $tokens))
            . "\n",
    );

    return $path;
}
