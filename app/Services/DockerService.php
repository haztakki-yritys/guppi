<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\DockerException;
use Illuminate\Support\Facades\Process;

readonly class DockerService
{
    public function __construct(
        private string $operatingSystem = PHP_OS_FAMILY,
    ) {}

    public function isInstalled(): bool
    {
        return Process::run(['docker', '--version'])->successful();
    }

    public function isRunning(): bool
    {
        return Process::run(['docker', 'info', '--format', '{{.ServerVersion}}'])->successful();
    }

    public function ensureRunning(): void
    {
        if ($this->isRunning()) {
            return;
        }

        throw $this->isInstalled()
            ? DockerException::notRunning($this->startHint())
            : DockerException::notInstalled();
    }

    public function startHint(): string
    {
        return $this->operatingSystem === 'Darwin'
            ? 'Start Docker Desktop, or whichever Docker app you use'
            : 'Start it with sudo systemctl start docker';
    }
}
