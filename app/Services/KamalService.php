<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\Environment;
use App\Data\KamalConfiguration;
use App\Data\Project;
use App\Exceptions\KamalException;
use Closure;
use Illuminate\Support\Facades\Process;

class KamalService
{
    /**
     * @var array<string, KamalConfiguration>
     */
    private array $configurations = [];

    public function __construct(
        private readonly Project $project,
        private readonly TerminalService $terminal,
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

        return $this->terminal->run(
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

        return $this->terminal->run(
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

        return $this->terminal->run(
            ['kamal', 'app', 'remove', ...$environment->kamalDestinationArguments()],
            $writeOutput,
            $this->project->root,
            $environment->kamalVariables,
        );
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

        return KamalConfiguration::fromKamalOutput($result->output());
    }
}
