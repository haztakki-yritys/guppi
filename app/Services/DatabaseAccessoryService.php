<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\DatabaseAccessory;
use App\Data\Deployment;
use App\Data\Environment;
use App\Data\KamalConfiguration;
use App\Data\Project;
use App\Enums\DatabaseEngine;
use App\Exceptions\DatabaseTunnelException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

readonly class DatabaseAccessoryService
{
    public function __construct(
        private Project $project,
        private DeploymentService $deploymentService,
    ) {}

    public function find(Environment $environment, ?string $accessory = null): DatabaseAccessory
    {
        $previewDatabase = $environment->previewDatabase();

        $deployment = $this->deploymentFor($environment);

        $accessory ??= $this->defaultAccessory($environment);

        $container = $deployment->configuration->accessoryContainer($accessory);

        $server = $this->serverRunning($deployment->configuration, $accessory);

        $details = $this->inspect($server, $deployment->environment, $container);

        if (! ($details['State']['Running'] ?? false)) {
            throw DatabaseTunnelException::notRunning($container);
        }

        $image = $details['Config']['Image'] ?? '';

        $engine = DatabaseEngine::fromImage($image) ?? throw DatabaseTunnelException::unsupportedImage($container, $image);

        $variables = $this->variables($details['Config']['Env'] ?? []);

        [$database, $user, $passwordVariable] = match ($engine) {
            DatabaseEngine::MySql => $this->mySqlLogin($variables, $previewDatabase),
            DatabaseEngine::PostgreSql => $this->postgreSqlLogin($variables, $previewDatabase),
        };

        $passwordSecret = $deployment->configuration->accessorySecret($accessory, $passwordVariable);

        return new DatabaseAccessory(
            engine: $engine,
            server: $server,
            address: $this->address($details['NetworkSettings']['Networks'] ?? [], $container),
            database: $database,
            user: $user,
            passwordVariable: $passwordVariable,
            passwordSecret: $passwordSecret,
            secretsFile: $passwordSecret === null ? null : $this->secretsFileWith($passwordSecret, $deployment->environment),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function inspect(SshService $server, Environment $environment, string $container): array
    {
        $result = $server->run(['docker', 'inspect', '--type', 'container', $container]);

        if ($result->failed()) {
            $reason = trim($result->errorOutput() . "\n" . $result->output());

            throw preg_match('/no such (container|object)/i', $reason) === 1
                ? DatabaseTunnelException::noContainer($container, $environment->name)
                : DatabaseTunnelException::inspectFailed($container, $environment->name, $reason);
        }

        return json_decode($result->output(), true, flags: JSON_THROW_ON_ERROR)[0] ?? [];
    }

    private function serverRunning(KamalConfiguration $configuration, string $accessory): SshService
    {
        return new SshService(
            $configuration->accessoryHosts($accessory)[0],
            $configuration->sshUser,
            $configuration->sshPort,
            $this->project->knownHostsPath(),
        );
    }

    /**
     * @param  list<string>  $environment
     * @return array<string, string>
     */
    private function variables(array $environment): array
    {
        return Arr::mapWithKeys(
            $environment,
            fn (string $variable) => [Str::before($variable, '=') => Str::after($variable, '=')],
        );
    }

    /**
     * @param  array<string, string>  $variables
     * @return array{?string, string, string}
     */
    private function mySqlLogin(array $variables, ?string $previewDatabase): array
    {
        $database = $previewDatabase ?? $this->first($variables, ['MARIADB_DATABASE', 'MYSQL_DATABASE']);

        $user = $previewDatabase === null ? $this->first($variables, ['MARIADB_USER', 'MYSQL_USER']) : null;

        if ($user === null) {
            return [$database, 'root', $this->firstName($variables, ['MYSQL_ROOT_PASSWORD', 'MARIADB_ROOT_PASSWORD'])];
        }

        return [$database, $user, $this->firstName($variables, ['MYSQL_PASSWORD', 'MARIADB_PASSWORD'])];
    }

    /**
     * @param  array<string, string>  $variables
     * @return array{?string, string, string}
     */
    private function postgreSqlLogin(array $variables, ?string $previewDatabase): array
    {
        $user = $this->first($variables, ['POSTGRES_USER']) ?? 'postgres';

        return [$previewDatabase ?? $this->first($variables, ['POSTGRES_DB']) ?? $user, $user, 'POSTGRES_PASSWORD'];
    }

    /**
     * @param  array<string, string>  $variables
     * @param  list<string>  $names
     */
    private function first(array $variables, array $names): ?string
    {
        foreach ($names as $name) {
            if (($variables[$name] ?? '') !== '') {
                return $variables[$name];
            }
        }

        return null;
    }

    /**
     * @param  array<string, string>  $variables
     * @param  non-empty-list<string>  $names
     */
    private function firstName(array $variables, array $names): string
    {
        return Arr::first($names, fn (string $name) => array_key_exists($name, $variables)) ?? $names[0];
    }

    /**
     * @param  array<string, array{IPAddress?: string}>  $networks
     */
    private function address(array $networks, string $container): string
    {
        $addresses = array_filter(array_map(fn (array $network) => $network['IPAddress'] ?? '', $networks));

        return $addresses['kamal'] ?? Arr::first($addresses) ?? throw DatabaseTunnelException::noAddress($container);
    }

    /**
     * Kamal reads .kamal/secrets-common and then the destination's own file, whose values win.
     */
    private function secretsFileWith(string $secret, Environment $environment): ?string
    {
        $files = ['.kamal/secrets-common', $environment->destination === null ? '.kamal/secrets' : ".kamal/secrets.{$environment->destination}"];

        $pattern = '/^\s*(export\s+)?' . preg_quote($secret, '/') . '\s*=/m';

        return Arr::last($files, function (string $file) use ($pattern) {
            $path = "{$this->project->root}/{$file}";

            return File::exists($path) && preg_match($pattern, File::get($path)) === 1;
        });
    }

    private function defaultAccessory(Environment $environment): string
    {
        return $environment->previewDatabase() === null
            ? $this->project->backups()->mysqlAccessory
            : $this->project->previews()->mysqlAccessory;
    }

    private function deploymentFor(Environment $environment): Deployment
    {
        if ($environment->previewDatabase() === null) {
            return $this->deploymentService->for($environment);
        }

        return $this->deploymentService->for(
            $this->project->environment($this->project->previews()->baseEnvironmentName()),
        );
    }
}
