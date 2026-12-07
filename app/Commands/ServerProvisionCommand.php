<?php

declare(strict_types=1);

namespace App\Commands;

use App\Console\EnvironmentCommand;
use App\Contracts\ReportedToUser;
use App\Data\CloudConfig;
use App\Services\DeploymentService;
use App\Services\KamalService;
use App\Services\ScriptService;
use App\Services\SecretService;
use App\Services\SshService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

use function Laravel\Prompts\error;
use function Laravel\Prompts\info;
use function Laravel\Prompts\warning;

#[Signature('server:provision {--host= : Connect to this address instead of the one Kamal uses} {--user= : Connect as this user, such as root for a brand new server} {--new-server : Forget the address’s old host key, for a new server that reuses an old address} {--force : Skip the confirmation for protected environments}')]
#[Description('Install and secure everything an environment’s server needs.')]
class ServerProvisionCommand extends EnvironmentCommand
{
    public function handle(
        DeploymentService $deploymentService,
        KamalService $kamalService,
        ScriptService $scriptService,
        SecretService $secretService,
    ): int {
        $this->ensureEnvironmentChangeIsConfirmed('provision its server');

        $settings = $this->project()->server();

        $server = $this->server($deploymentService);

        $exitCode = $server->runScript($scriptService->script('provision', [
            'GUPPI_USER' => $settings->user,
            'SWAP_SIZE' => $settings->swapSize,
            'REBOOT_TIME' => $settings->rebootTime,
            'RCLONE_VERSION' => $scriptService->rcloneVersion(),
        ]), $this->outputWriter());

        $tunnelToken = $secretService->find('CLOUDFLARE_TUNNEL_TOKEN');

        if ($exitCode === self::SUCCESS && $tunnelToken !== null) {
            $exitCode = $server->runScript(
                $scriptService->script('cloudflared', [
                    'CLOUDFLARED_TOKEN' => $tunnelToken,
                    'CLOUDFLARED_REPLACE_TOKEN' => 'no',
                ]),
                $this->outputWriter(),
            );
        }

        if ($exitCode !== self::SUCCESS) {
            return $exitCode;
        }

        if (! $this->replaceHostKeyFromCloudInit($server, $scriptService)) {
            return self::FAILURE;
        }

        $server->shareHostKeyWithKamal();

        $serverAsGuppiUser = $server->asUser($settings->user);

        if (! $serverAsGuppiUser->run(['sudo', '--non-interactive', 'true'])->successful()) {
            warning(
                "Could not sign in as {$settings->user}, so root sign-in stays on. Check the SSH keys and run this again.",
            );

            return self::FAILURE;
        }

        if (! $this->kamalSignsInAs($settings->user, $kamalService)) {
            return self::FAILURE;
        }

        $exitCode = $serverAsGuppiUser->runScript($scriptService->script('harden-ssh'), $this->outputWriter());

        if ($exitCode === self::SUCCESS) {
            info(
                "{$server->host} is ready. Root can no longer sign in, so use ssh {$settings->user}@{$server->host} from now on.",
            );
        }

        return $exitCode;
    }

    /**
     * The key from server:create also sits in Hetzner's metadata service,
     * which any container on the server can read. This connection has
     * already checked that key, so it can safely learn the new one.
     */
    private function replaceHostKeyFromCloudInit(SshService $server, ScriptService $scriptService): bool
    {
        $result = $server->run($server->withPrivileges([
            'bash',
            '-c',
            $scriptService->file('replace-host-key.sh'),
            'replace-host-key',
            CloudConfig::rotationMarker(),
        ]));

        if ($result->exitCode() === $this->nothingToReplace()) {
            return true;
        }

        $publicKey = trim($result->output());

        if (! $result->successful() || ! str_starts_with($publicKey, 'ssh-ed25519 ')) {
            error(
                'The server could not replace the host key it got through cloud-init. Run this again, or check sshd in the Hetzner Console if SSH stops answering.',
            );

            return false;
        }

        $server->forgetHostKey();

        $server->trustHostKey($publicKey);

        $server->run($server->withPrivileges(['rm', '-f', CloudConfig::rotationMarker()]));

        info('Replaced the server’s host key with one only the server knows.');

        return true;
    }

    private function nothingToReplace(): int
    {
        return 3;
    }

    /**
     * Root sign-in is turned off next, so Kamal has to connect
     * as the new user or every deploy would fail.
     */
    private function kamalSignsInAs(string $user, KamalService $kamalService): bool
    {
        try {
            $kamalUser = $kamalService->configuration($this->environment())->sshUser;
        } catch (ReportedToUser) {
            warning("Guppi could not read Kamal’s settings, so it could not check that Kamal signs in as {$user}.");

            return true;
        }

        if ($kamalUser === $user) {
            return true;
        }

        error(
            "Kamal signs in as {$kamalUser}, so root sign-in stays on. Set ssh.user to {$user} in Kamal’s deploy file, then run this again.",
        );

        return false;
    }

    private function server(DeploymentService $deploymentService): SshService
    {
        $server = $this->option('host')
            ? new SshService($this->option('host'), 'root', 22, $this->project()->knownHostsPath())
            : $deploymentService->for($this->environment())->server;

        if ($this->option('new-server')) {
            $server->forgetHostKey();
        }

        return $this->option('user') ? $server->asUser($this->option('user')) : $server;
    }
}
