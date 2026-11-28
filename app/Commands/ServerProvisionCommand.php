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

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\error;
use function Laravel\Prompts\info;
use function Laravel\Prompts\password;
use function Laravel\Prompts\warning;

#[Signature('server:provision {--host= : Connect to this address instead of the one Kamal uses} {--user= : Connect as this user, such as root for a brand new server} {--new-server : Forget the address’s old host key, for a new server that reuses an old address} {--force : Skip the confirmation for protected environments}')]
#[Description('Install and secure everything an environment’s server needs.')]
class ServerProvisionCommand extends EnvironmentCommand
{
    public function handle(
        DeploymentService $deployments,
        ScriptService $scripts,
        SecretService $secrets,
        KamalService $kamal,
    ): int {
        $this->ensureEnvironmentChangeIsConfirmed('provision its server');

        $settings = $this->project()->server();

        $server = $this->server($deployments);

        $this->offerCloudflareTunnel($secrets);

        $exitCode = $server->runScript($scripts->script('provision', [
            'GUPPI_USER' => $settings->user,
            'SWAP_SIZE' => $settings->swapSize,
            'REBOOT_TIME' => $settings->rebootTime,
            'RCLONE_VERSION' => $scripts->rcloneVersion(),
            'CLOUDFLARED_TOKEN' => $secrets->find('CLOUDFLARE_TUNNEL_TOKEN') ?? '',
        ]), $this->outputWriter());

        if ($exitCode !== self::SUCCESS) {
            return $exitCode;
        }

        if (! $this->replaceHostKeyFromCloudInit($server, $scripts)) {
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

        if (! $this->kamalSignsInAs($settings->user, $kamal)) {
            return self::FAILURE;
        }

        $exitCode = $serverAsGuppiUser->runScript($scripts->script('harden-ssh'), $this->outputWriter());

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
    private function replaceHostKeyFromCloudInit(SshService $server, ScriptService $scripts): bool
    {
        $result = $server->run($server->withPrivileges([
            'bash',
            '-c',
            $scripts->file('replace-host-key.sh'),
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

    private function offerCloudflareTunnel(SecretService $secrets): void
    {
        if (! $this->input->isInteractive() || $secrets->find('CLOUDFLARE_TUNNEL_TOKEN') !== null) {
            return;
        }

        $connects = confirm(
            'Connect the server to Cloudflare Tunnel?',
            default: false,
            hint: 'It lets you and GitHub reach SSH through Cloudflare, so the firewall can close port 22.',
        );

        if ($connects) {
            $secrets->put('CLOUDFLARE_TUNNEL_TOKEN', password(
                'Cloudflare Tunnel token',
                required: true,
                hint: 'Create a tunnel under Zero Trust, Networks and then Tunnels, and copy the token from its install command.',
            ));
        }
    }

    /**
     * Root sign-in is turned off next, so Kamal has to connect
     * as the new user or every deploy would fail.
     */
    private function kamalSignsInAs(string $user, KamalService $kamal): bool
    {
        try {
            $kamalUser = $kamal->configuration($this->environment())->sshUser;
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

    private function server(DeploymentService $deployments): SshService
    {
        $server = $this->option('host')
            ? new SshService($this->option('host'), 'root', 22, $this->project()->knownHostsPath())
            : $deployments->for($this->environment())->server;

        if ($this->option('new-server')) {
            $server->forgetHostKey();
        }

        return $this->option('user') ? $server->asUser($this->option('user')) : $server;
    }
}
