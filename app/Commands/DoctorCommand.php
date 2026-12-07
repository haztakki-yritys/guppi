<?php

declare(strict_types=1);

namespace App\Commands;

use App\Attributes\WorksWithoutProject;
use App\Console\GuppiCommand;
use App\Contracts\ReportedToUser;
use App\Data\Environment;
use App\Data\Project;
use App\Enums\AccountProvider;
use App\Enums\AccountToken;
use App\Services\DeploymentService;
use App\Services\DockerService;
use App\Services\InstallationService;
use App\Services\SecretService;
use Closure;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Process;

#[WorksWithoutProject]
#[Signature('doctor')]
#[Description('Check that this machine and project are ready for Guppi.')]
class DoctorCommand extends GuppiCommand
{
    private bool $everythingPassed = true;

    public function handle(): int
    {
        $this->check('Kamal is installed', fn () => $this->commandWorks(['kamal', 'version']));

        $this->check('SSH is installed', fn () => $this->commandWorks(['ssh', '-V']));

        $this->check('git is installed', fn () => $this->commandWorks(['git', '--version']));

        $this->check('ssh-keygen is installed', fn () => $this->commandWorks([
            'sh',
            '-c',
            'command -v ssh-keygen',
        ]));

        $dockerService = App::make(DockerService::class);

        $dockerIsInstalled = $dockerService->isInstalled();

        $this->check('Docker is installed', fn () => $dockerIsInstalled);

        if ($dockerIsInstalled) {
            $this->check('Docker is running', $dockerService->isRunning(...), 'No, ' . lcfirst(
                $dockerService->startHint(),
            ));
        }

        $this->showWhetherUpToDate();

        $this->checkOptional('age is installed, for restoring backups', fn () => $this->commandWorks([
            'age',
            '--version',
        ]));

        $this->checkOptional('zstd is installed, for restoring backups', fn () => $this->commandWorks([
            'zstd',
            '--version',
        ]));

        $project = $this->projectOrNull();

        if ($project === null) {
            $this->components->twoColumnDetail(
                'guppi.yml was found',
                '<fg=yellow>No, run guppi init in your project</>',
            );
        }

        if ($project !== null) {
            $this->check('Kamal’s config/deploy.yml was found', fn () => is_file($project->root
            . '/config/deploy.yml'));

            $this->check('.env.guppi is kept out of git', fn () => $this->secretsAreIgnored($project));

            $this->checkHealthCheckIsReachable($project);

            $project->environments()->each($this->checkDeployFile(...));

            $project->environments()->each($this->checkEnvironment(...));

            Collection::make(AccountProvider::cases())->each($this->showAccount(...));
        }

        return $this->everythingPassed ? self::SUCCESS : self::FAILURE;
    }

    private function showAccount(AccountProvider $provider): void
    {
        $secretService = App::make(SecretService::class);

        $setInProjectFile = Collection::make(
            $provider->tokens(),
        )->contains(fn (AccountToken $token) => $secretService->isInProjectFile($token->value));

        $account = $secretService->accountFor($provider);

        $hasEveryToken = Collection::make($provider->tokens())->every(
            fn (AccountToken $token) => $secretService->find($token->value) !== null,
        );

        $this->components->twoColumnDetail("{$provider->label()} account", match (true) {
            $setInProjectFile => 'Set in ' . Project::secretsFileName(),
            $account !== null && $hasEveryToken => "“{$account}”",
            $account !== null => "“{$account}”, <fg=yellow>with tokens still to add</>",
            default => 'Not chosen yet',
        });
    }

    private function checkDeployFile(Environment $environment): void
    {
        if ($environment->destination === null) {
            return;
        }

        $this->check("Kamal’s config/deploy.{$environment->destination}.yml was found", fn () => is_file(
            $this->project()->root . "/config/deploy.{$environment->destination}.yml",
        ));
    }

    private function secretsAreIgnored(Project $project): bool
    {
        $check = Process::path($project->root)->run(['git', 'check-ignore', '--quiet', Project::secretsFileName()]);

        return $check->successful() || $check->exitCode() === 128 && ! is_file($project->secretsPath());
    }

    private function checkHealthCheckIsReachable(Project $project): void
    {
        $bootstrapPath = $project->root . '/bootstrap/app.php';

        if (! is_file($bootstrapPath)) {
            return;
        }

        if (! $this->callsTrustHosts((string) file_get_contents($bootstrapPath))) {
            $this->components->twoColumnDetail('Kamal’s health check can reach /up', '<fg=green>Yes</>');

            return;
        }

        $this->components->twoColumnDetail(
            'Kamal’s health check can reach /up',
            '<fg=yellow>Probably not, bootstrap/app.php calls trustHosts()</>',
        );

        $this->components->warn(
            'Kamal’s proxy checks /up using the container’s own address as the host. Laravel’s trustHosts() refuses that address with a 400, so the deploy never goes live. Let /up through, for example with your own middleware that extends Laravel’s TrustHosts and skips the check for /up.',
        );
    }

    private function callsTrustHosts(string $code): bool
    {
        foreach (token_get_all($code) as $token) {
            if (is_array($token) && $token[0] === T_STRING && $token[1] === 'trustHosts') {
                return true;
            }
        }

        return false;
    }

    private function checkEnvironment(Environment $environment): void
    {
        $this->check("{$environment->name} can be reached and runs Docker", function () use ($environment) {
            $server = App::make(DeploymentService::class)->for($environment)->server;

            return $server->run(['docker', 'version', '--format', '{{.Server.Version}}'])->successful();
        });
    }

    private function showWhetherUpToDate(): void
    {
        $upToDate = App::make(InstallationService::class)->isUpToDate();

        $this->components->twoColumnDetail('Guppi is up to date', match ($upToDate) {
            true => '<fg=green>Yes</>',
            false => '<fg=yellow>No, run guppi update</>',
            null => '<fg=yellow>Could not check</>',
        });
    }

    /**
     * @param  Closure(): bool  $passes
     */
    private function check(string $description, Closure $passes, string $failure = 'No'): void
    {
        try {
            $passed = $passes();
        } catch (ReportedToUser) {
            $passed = false;
        }

        $this->everythingPassed = $this->everythingPassed && $passed;

        $this->components->twoColumnDetail($description, $passed ? '<fg=green>Yes</>' : "<fg=red>{$failure}</>");
    }

    /**
     * @param  Closure(): bool  $passes
     */
    private function checkOptional(string $description, Closure $passes): void
    {
        try {
            $passed = $passes();
        } catch (ReportedToUser) {
            $passed = false;
        }

        $this->components->twoColumnDetail($description, $passed ? '<fg=green>Yes</>' : '<fg=yellow>No</>');
    }

    /**
     * @param  list<string>  $command
     */
    private function commandWorks(array $command): bool
    {
        return Process::run($command)->successful();
    }

    private function projectOrNull(): ?Project
    {
        try {
            return App::make(Project::class);
        } catch (ReportedToUser) {
            return null;
        }
    }
}
