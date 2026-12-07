<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\Environment;
use App\Data\KamalConfiguration;
use App\Data\Project;
use App\Enums\ContainerState;
use App\Exceptions\KamalException;
use App\Files\DestinationFile;
use Closure;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

class KamalService
{
    /**
     * @var array<string, KamalConfiguration>
     */
    private array $configurations = [];

    public function __construct(
        private readonly Project $project,
        private readonly TerminalService $terminalService,
    ) {}

    public function configuration(Environment $environment): KamalConfiguration
    {
        return $this->configurations[$environment->name] ??= $this->readConfiguration($environment);
    }

    /**
     * @param  Closure(string): void  $writeOutput
     */
    public function deploy(Environment $environment, Closure $writeOutput): int
    {
        $this->shareHostKey($environment);

        return $this->terminalService->run(
            ['kamal', 'deploy', ...$environment->kamalDestinationArguments()],
            $writeOutput,
            $this->project->root,
            $environment->kamalVariables,
        );
    }

    /**
     * @param  Closure(string): void  $writeOutput
     */
    public function rollback(Environment $environment, string $version, Closure $writeOutput): int
    {
        $this->shareHostKey($environment);

        return $this->terminalService->run(
            ['kamal', 'rollback', $version, ...$environment->kamalDestinationArguments()],
            $writeOutput,
            $this->project->root,
            $environment->kamalVariables,
        );
    }

    /**
     * @param  Closure(string): void  $writeOutput
     */
    public function removeApp(Environment $environment, Closure $writeOutput): int
    {
        $this->shareHostKey($environment);

        return $this->terminalService->run(
            ['kamal', 'app', 'remove', ...$environment->kamalDestinationArguments()],
            $writeOutput,
            $this->project->root,
            $environment->kamalVariables,
        );
    }

    /**
     * @param  Closure(string): void  $writeOutput
     */
    public function bootAccessory(Environment $environment, string $accessory, Closure $writeOutput): int
    {
        return $this->runAccessoryCommand($environment, 'boot', $accessory, $writeOutput);
    }

    /**
     * @param  Closure(string): void  $writeOutput
     */
    public function startAccessory(Environment $environment, string $accessory, Closure $writeOutput): int
    {
        return $this->runAccessoryCommand($environment, 'start', $accessory, $writeOutput);
    }

    /**
     * @return array<string, array<string, ContainerState|null>>
     */
    public function accessoryStates(Environment $environment): array
    {
        $configuration = $this->configuration($environment);

        $this->shareHostKey($environment);

        $containersByHost = [];

        $states = [];

        foreach ($configuration->accessories() as $accessory) {
            $states[$accessory] = $this->statesOfAccessory($configuration, $accessory, $containersByHost);
        }

        return $states;
    }

    /**
     * The state of the accessory's container on each of its hosts, or null where it has none.
     *
     * @return array<string, ContainerState|null>
     */
    public function accessoryHostStates(Environment $environment, string $accessory): array
    {
        $configuration = $this->configuration($environment);

        $this->shareHostKey($environment);

        $containersByHost = [];

        return $this->statesOfAccessory($configuration, $accessory, $containersByHost);
    }

    /**
     * Kamal reads your own known_hosts and trusts the first key it sees for a
     * host missing there, so every host gets the key committed with the
     * project. A host Guppi has never checked is checked first,
     * which in CI only succeeds when its key was committed.
     */
    public function shareHostKey(Environment $environment): void
    {
        $configuration = $this->configuration($environment);

        $hosts = array_values(array_unique([$configuration->primaryHost, ...$configuration->hosts]));

        foreach ($hosts as $host) {
            $server = new SshService(
                $host,
                $configuration->sshUser,
                $configuration->sshPort,
                $this->project->knownHostsPath(),
            );

            if ($server->hasCheckedHostKey()) {
                $server->shareHostKeyWithKamal();

                continue;
            }

            $check = $server->run(['true']);

            if ($check->failed()) {
                throw KamalException::hostKeyNotChecked(
                    $host,
                    $this->project->knownHostsPath(),
                    trim($check->errorOutput()),
                );
            }

            $server->shareHostKeyWithKamal();
        }
    }

    /**
     * Each host's containers are listed once, however many accessories it runs.
     *
     * @param  array<string, array<string, ContainerState>>  $containersByHost
     * @return array<string, ContainerState|null>
     */
    private function statesOfAccessory(KamalConfiguration $configuration, string $accessory, array &$containersByHost): array
    {
        $hosts = $configuration->accessoryHosts($accessory);

        $container = $configuration->accessoryContainer($accessory);

        return array_combine($hosts, array_map(function (string $host) use ($configuration, $container, &$containersByHost) {
            $containersByHost[$host] ??= $this->containerStatesOn($configuration, $host);

            return $containersByHost[$host][$container] ?? null;
        }, $hosts));
    }

    /**
     * @param  Closure(string): void  $writeOutput
     */
    private function runAccessoryCommand(
        Environment $environment,
        string $action,
        string $accessory,
        Closure $writeOutput,
    ): int {
        $this->shareHostKey($environment);

        return $this->terminalService->run(
            ['kamal', 'accessory', $action, $accessory, ...$environment->kamalDestinationArguments()],
            $writeOutput,
            $this->project->root,
            $environment->kamalVariables,
        );
    }

    /**
     * @return array<string, ContainerState>
     */
    private function containerStatesOn(KamalConfiguration $configuration, string $host): array
    {
        $server = new SshService(
            $host,
            $configuration->sshUser,
            $configuration->sshPort,
            $this->project->knownHostsPath(),
        );

        $lines = preg_split('/\R/', trim($server->output(['docker', 'ps', '--all', '--format', '{{.Names}} {{.State}}']))) ?: [];

        $states = [];

        foreach ($lines as $line) {
            [$name, $state] = array_pad(explode(' ', trim($line), 2), 2, '');

            if ($name !== '' && ($containerState = ContainerState::tryFrom($state)) !== null) {
                $states[$name] = $containerState;
            }
        }

        return $states;
    }

    private function readConfiguration(Environment $environment): KamalConfiguration
    {
        $result = Process::path($this->project->root)->env($environment->kamalVariables)->run([
            'kamal',
            'config',
            ...$environment->kamalDestinationArguments(),
        ]);

        if ($result->failed()) {
            throw KamalException::whileReadingConfiguration($environment->name, $result->errorOutput());
        }

        return KamalConfiguration::fromKamalOutput($result->output(), $this->servers($environment));
    }

    private function servers(Environment $environment): mixed
    {
        $servers = $this->deployFileSettings('deploy.yml')['servers'] ?? null;

        if ($environment->destination === null) {
            return $servers;
        }

        $ownServers = $this->deployFileSettings("deploy.{$environment->destination}.yml")['servers'] ?? null;

        return $ownServers === null ? $servers : $this->mergedLikeKamal($servers, $ownServers);
    }

    /**
     * @return array<mixed>
     */
    private function deployFileSettings(string $name): array
    {
        $path = "{$this->project->root}/config/{$name}";

        if (! File::exists($path)) {
            return [];
        }

        try {
            return (array) Yaml::parse(DestinationFile::withoutErb(File::get($path)));
        } catch (ParseException) {
            return [];
        }
    }

    private function mergedLikeKamal(mixed $base, mixed $override): mixed
    {
        if (! is_array($base) || ! is_array($override) || array_is_list($base) || array_is_list($override)) {
            return $override;
        }

        foreach ($override as $key => $value) {
            $base[$key] = array_key_exists($key, $base) ? $this->mergedLikeKamal($base[$key], $value) : $value;
        }

        return $base;
    }
}
