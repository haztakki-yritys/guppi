<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\Project;
use App\Enums\AccountProvider;
use App\Enums\AccountToken;
use App\Exceptions\MissingSecretException;
use App\Files\SecretsFile;

class SecretService
{
    private SecretsFile $projectFile;

    /**
     * @var array<string, string>
     */
    private array $chosenAccounts = [];

    public function __construct(
        private readonly Project $project,
        private readonly AccountService $accounts = new AccountService,
    ) {
        $this->projectFile = new SecretsFile($project->secretsPath());
    }

    public function get(string $name): string
    {
        return $this->find($name) ?? throw MissingSecretException::named($name, Project::secretsFileName());
    }

    public function find(string $name): ?string
    {
        $fromShell = getenv($name);

        return
            $this->projectFile->find($name)
            ?? $this->findInAccount($name)
            ?? ($fromShell === false || $fromShell === '' ? null : $fromShell);
    }

    public function put(string $name, string $value): void
    {
        new GitService($this->project)->ensureIgnores(Project::secretsFileName());

        $this->projectFile->put($name, $value);
    }

    public function isInProjectFile(string $name): bool
    {
        return $this->projectFile->find($name) !== null;
    }

    /**
     * A project that has not chosen an account uses
     * the only one saved on this machine.
     */
    public function accountFor(AccountProvider $provider): ?string
    {
        $chosen = $this->chosenAccounts[$provider->value] ?? $this->project->accountName($provider);

        if ($chosen !== null) {
            return $chosen;
        }

        $saved = $this->accounts->names($provider);

        return count($saved) === 1 ? $saved[0] : null;
    }

    /**
     * Where a token was found, so a message about
     * a refused token can say which file to fix.
     */
    public function locationOf(AccountToken $token): string
    {
        if ($this->isInProjectFile($token->value)) {
            return $this->project->secretsPath();
        }

        $account = $this->accountFor($token->provider());

        return $account === null ? 'your shell' : $this->accounts->file($token->provider(), $account)->path;
    }

    public function hasChosenAccount(AccountProvider $provider): bool
    {
        return isset($this->chosenAccounts[$provider->value]) || $this->project->accountName($provider) !== null;
    }

    public function useAccount(AccountProvider $provider, string $name): void
    {
        $this->chosenAccounts[$provider->value] = $name;
    }

    private function findInAccount(string $name): ?string
    {
        $token = AccountToken::tryFrom($name);

        $account = $token === null ? null : $this->accountFor($token->provider());

        return $account === null ? null : $this->accounts->file($token->provider(), $account)->find($name);
    }
}
