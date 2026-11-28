<?php

declare(strict_types=1);

namespace App\Commands;

use App\Console\EnvironmentCommand;
use App\Exceptions\SshConfigException;
use App\Files\SshConfigFile;
use App\Services\DeploymentService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

use function Laravel\Prompts\info;
use function Laravel\Prompts\note;
use function Laravel\Prompts\warning;

#[Signature('ssh:alias {alias? : The name to type after ssh, the project’s name when left out} {--proxy-command= : A ProxyCommand to reach the server, such as one for Cloudflare Tunnel} {--remove : Remove the alias from ~/.ssh/config}')]
#[Description('Add an environment’s server to ~/.ssh/config, so ssh <alias> signs in with the checked host key.')]
class SshAliasCommand extends EnvironmentCommand
{
    public function handle(DeploymentService $deployments): int
    {
        $alias = $this->alias();

        $config = SshConfigFile::forThisUser();

        if ($this->option('remove')) {
            return $this->remove($config, $alias);
        }

        $configuration = $deployments->for($this->environment())->configuration;

        $config->put($alias, array_filter([
            'HostName' => $configuration->primaryHost,
            'User' => $configuration->sshUser,
            'Port' => $configuration->sshPort === 22 ? null : (string) $configuration->sshPort,
            'UserKnownHostsFile' => $this->project()->knownHostsPath(),
            'ProxyCommand' => $this->option('proxy-command'),
        ]));

        if (! $this->sshUsesTheAlias($alias, $configuration->sshUser, $configuration->primaryHost)) {
            warning(
                "Settings earlier in ~/.ssh/config, outside any Host block, win over the alias, so ssh {$alias} will not use all of it. Move those settings into a Host * block at the end of the file.",
            );
        }

        info(
            "Added “{$alias}” to ~/.ssh/config, so ssh {$alias} signs in to {$configuration->primaryHost} as {$configuration->sshUser}.",
        );

        note('It checks the server against the host key in .guppi/known_hosts, the same one Guppi and Kamal use.');

        return self::SUCCESS;
    }

    /**
     * SSH uses the first value it finds, so a setting before every Host
     * line, or in an Include at the top, still wins over the alias.
     */
    private function sshUsesTheAlias(string $alias, string $user, string $host): bool
    {
        $result = Process::run(['ssh', '-G', $alias]);

        if ($result->failed()) {
            return true;
        }

        $resolved = $result->output();

        return
            preg_match('/^hostname ' . preg_quote($host, '/') . '$/mi', $resolved) === 1
            && preg_match('/^user ' . preg_quote($user, '/') . '$/mi', $resolved) === 1
            && str_contains($resolved, "userknownhostsfile {$this->project()->knownHostsPath()}");
    }

    private function remove(SshConfigFile $config, string $alias): int
    {
        if (! $config->remove($alias)) {
            warning("~/.ssh/config has no “{$alias}” that Guppi added.");

            return self::FAILURE;
        }

        info("Removed “{$alias}” from ~/.ssh/config.");

        return self::SUCCESS;
    }

    /**
     * Other environments get their name added, so production
     * and QA on separate servers never share one alias.
     */
    private function alias(): string
    {
        $alias = $this->argument('alias') ?? $this->defaultAlias();

        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/D', $alias) !== 1) {
            throw SshConfigException::invalidAlias($alias);
        }

        return $alias;
    }

    private function defaultAlias(): string
    {
        $name = Str::slug($this->project()->name());

        $isDefault = $this->project()->defaultEnvironment()?->name === $this->environment()->name;

        return $isDefault ? $name : $name . '-' . Str::slug($this->environment()->name);
    }
}
