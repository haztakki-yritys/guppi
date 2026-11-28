<?php

declare(strict_types=1);

namespace App\Data;

use App\Exceptions\NoRunningContainerException;
use App\Services\SshService;
use App\Services\TerminalService;
use Closure;
use Illuminate\Support\Collection;

readonly class Deployment
{
    public function __construct(
        public Environment $environment,
        public KamalConfiguration $configuration,
        public SshService $server,
        private TerminalService $terminal,
    ) {}

    /**
     * @return Collection<int, Container>
     */
    public function containers(): Collection
    {
        $output = $this->server->output([
            'docker',
            'ps',
            '--all',
            '--filter',
            "label=service={$this->configuration->service}",
            '--format',
            Container::dockerFormat(),
        ]);

        return Collection::make(explode("\n", trim($output)))
            ->filter()
            ->map($this->containerFromDockerLine(...))
            ->filter(fn (Container $container) => $container->destination === ($this->environment->destination ?? ''))
            ->sortByDesc(fn (Container $container) => $container->createdAt->getTimestamp())
            ->values();
    }

    public function runningContainer(string $role): Container
    {
        return $this->containers()
            ->first(
                fn (Container $container) => $container->role === $role && $container->isRunning(),
            ) ?? throw NoRunningContainerException::forRole($role, $this->environment->name);
    }

    /**
     * @param  list<string>  $command
     */
    public function execute(string $role, array $command): string
    {
        $container = $this->runningContainer($role);

        return $this->server->output(['docker', 'exec', $container->name, ...$command]);
    }

    /**
     * @param  list<string>  $command
     * @param  Closure(string): void  $writeOutput
     */
    public function executeInteractively(string $role, array $command, Closure $writeOutput): int
    {
        $container = $this->runningContainer($role);

        $terminalFlags = $this->terminal->isInteractiveTerminal() ? ['--interactive', '--tty'] : [];

        return $this->server->interactive(
            $this->terminal,
            ['docker', 'exec', ...$terminalFlags, $container->name, ...$command],
            $writeOutput,
        );
    }

    public function health(): ServerHealth
    {
        return ServerHealth::fromOutput($this->server->output(ServerHealth::command()));
    }

    private function containerFromDockerLine(string $line): Container
    {
        return Container::fromDockerDetails(json_decode($line, true, flags: JSON_THROW_ON_ERROR));
    }
}
