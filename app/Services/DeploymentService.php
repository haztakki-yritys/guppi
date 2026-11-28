<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\Deployment;
use App\Data\Environment;
use App\Data\Project;

readonly class DeploymentService
{
    public function __construct(
        private KamalService $kamal,
        private TerminalService $terminal,
        private Project $project,
    ) {}

    public function for(Environment $environment): Deployment
    {
        $configuration = $this->kamal->configuration($environment);

        return new Deployment(
            environment: $environment,
            configuration: $configuration,
            server: new SshService(
                $configuration->primaryHost,
                $configuration->sshUser,
                $configuration->sshPort,
                $this->project->knownHostsPath(),
            ),
            terminal: $this->terminal,
        );
    }
}
