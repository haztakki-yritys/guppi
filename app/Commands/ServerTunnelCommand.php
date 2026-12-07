<?php

declare(strict_types=1);

namespace App\Commands;

use App\Console\EnvironmentCommand;
use App\Data\AccessApplication;
use App\Data\AccessChangeSet;
use App\Data\DnsRecord;
use App\Data\KamalConfiguration;
use App\Data\Tunnel;
use App\Data\Zone;
use App\Enums\AccountToken;
use App\Enums\DnsRecordType;
use App\Exceptions\CloudflareRequestException;
use App\Exceptions\ConfirmationRequiredException;
use App\Exceptions\InvalidDomainException;
use App\Files\SettingsFile;
use App\Files\SshConfigFile;
use App\Services\AccessService;
use App\Services\DeploymentService;
use App\Services\DnsService;
use App\Services\ScriptService;
use App\Services\SecretService;
use App\Services\SshService;
use App\Services\TerminalService;
use App\Services\TunnelService;
use App\Settings\AccessSettings;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\error;
use function Laravel\Prompts\info;
use function Laravel\Prompts\note;
use function Laravel\Prompts\spin;
use function Laravel\Prompts\text;
use function Laravel\Prompts\warning;

#[Signature('server:tunnel {hostname? : The address to reach SSH at, such as ssh.example.com} {--force : Skip the confirmation for protected environments}')]
#[Description('Reach an environment’s server over SSH through Cloudflare Tunnel, so the firewall can close port 22.')]
class ServerTunnelCommand extends EnvironmentCommand
{
    public function handle(
        AccessService $accessService,
        DeploymentService $deploymentService,
        DnsService $dnsService,
        ScriptService $scriptService,
        SecretService $secretService,
        TerminalService $terminalService,
        TunnelService $tunnelService,
    ): int {
        $this->ensureEnvironmentChangeIsConfirmed('connect its server to Cloudflare Tunnel');

        $this->askForMissingTokens(AccountToken::Cloudflare, AccountToken::CloudflareAccount);

        $access = $this->project()->access();

        if ($access->emails === [] && $access->emailDomains === []) {
            error('Choose who may sign in first with guppi access:people.');

            return self::FAILURE;
        }

        $hostname = $this->hostname($access);

        $zone = spin(fn () => $dnsService->zoneFor($hostname), 'Finding the domain in Cloudflare…');

        $this->ensureTokenMayManageTunnels($tunnelService, $secretService, $zone);

        $deployment = $deploymentService->for($this->environment());

        $server = $deployment->server;

        $tokenOnServer = $this->tokenOnServer($server);

        $existingTunnel = $this->existingTunnel($tunnelService, $server, $tokenOnServer);

        $records = spin(fn () => $dnsService->addressRecords($zone, $hostname), 'Reading DNS…');

        $this->ensureRecordsMayBeReplaced($records, $hostname, $existingTunnel);

        $tunnel = $existingTunnel ?? spin(
            fn () => $tunnelService->create(Tunnel::nameFor($server->host)),
            'Creating a tunnel for the server…',
        );

        spin(fn () => $this->protect($accessService, $access, $hostname), 'Updating Cloudflare Access…');

        info("Cloudflare Access protects {$hostname}.");

        spin(
            fn () => $tunnelService->route($tunnel, $hostname, "ssh://localhost:{$deployment->configuration->sshPort}"),
            'Routing the address to SSH…',
        );

        info("Tunnel “{$tunnel->name}” sends {$hostname} to SSH on the server.");

        $this->pointAtTunnel($dnsService, $zone, $hostname, $tunnel, $records);

        $token = $tunnelService->token($tunnel);

        if ($tokenOnServer !== $token || ! $tunnelService->isConnected($tunnel)) {
            $exitCode = $server->runScript(
                $scriptService->script('cloudflared', [
                    'CLOUDFLARED_TOKEN' => $token,
                    'CLOUDFLARED_REPLACE_TOKEN' => 'yes',
                ]),
                $this->outputWriter(),
            );

            if ($exitCode !== self::SUCCESS) {
                return $exitCode;
            }

            spin(fn () => $this->waitForDelayedRestart(), 'Waiting for cloudflared to restart…');
        }

        if (! spin(fn () => $this->waitUntilConnected($tunnelService, $tunnel), 'Waiting for the tunnel…')) {
            error(
                'The server did not connect to the tunnel. Check cloudflared on the server with sudo journalctl -u cloudflared, then run this again. Port 22 stays open.',
            );

            return self::FAILURE;
        }

        if (! $this->sshWorksThroughTunnel($server, $terminalService, $hostname)) {
            return self::FAILURE;
        }

        if (! $this->addSshAliases($deployment->configuration, $hostname)) {
            return self::FAILURE;
        }

        return $this->offerFirewall();
    }

    private function hostname(AccessSettings $access): string
    {
        $existing = $access->applications[$this->applicationName()] ?? null;

        $hostname = $this->argument('hostname') ?? text(
            'Which address should reach SSH?',
            placeholder: 'ssh.example.com',
            default: $existing === null ? '' : AccessApplication::fromSettings($this->applicationName(), $existing)->domain,
            required: true,
            hint: 'It has to be on a domain that is already in your Cloudflare account.',
        );

        $hostname = Str::lower(trim($hostname));

        if (filter_var($hostname, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false || ! str_contains($hostname, '.')) {
            throw InvalidDomainException::named($hostname);
        }

        return $hostname;
    }

    private function ensureTokenMayManageTunnels(TunnelService $tunnelService, SecretService $secretService, Zone $zone): void
    {
        $missing = spin(fn () => $tunnelService->missingPermissions($zone), 'Checking the Cloudflare API token…');

        if ($missing !== []) {
            throw CloudflareRequestException::missingPermissions(
                $missing,
                $secretService->locationOf(AccountToken::Cloudflare),
            );
        }
    }

    /**
     * The file only exists once the server has joined a tunnel, so a
     * missing file means no token, while any other failure stops
     * Guppi before anything changes in Cloudflare.
     */
    private function tokenOnServer(SshService $server): ?string
    {
        $file = '/etc/guppi/cloudflared.env';

        $contents = $server->output($server->withPrivileges(['sh', '-c', 'if [ -e "$1" ]; then cat "$1"; fi', 'read', $file]));

        return preg_match('/^TUNNEL_TOKEN=(\S+)$/m', $contents, $matches) === 1 ? $matches[1] : null;
    }

    /**
     * A server already connected to a tunnel in this account keeps it,
     * so a tunnel made in the dashboard, or one shared with another
     * project on the same server, is reused instead of replaced.
     */
    private function existingTunnel(TunnelService $tunnelService, SshService $server, ?string $tokenOnServer): ?Tunnel
    {
        return $this->tunnelOnServer($tunnelService, $tokenOnServer) ?? spin(
            fn () => $tunnelService->findNamed(Tunnel::nameFor($server->host)),
            'Finding the server’s tunnel…',
        );
    }

    private function tunnelOnServer(TunnelService $tunnelService, ?string $tokenOnServer): ?Tunnel
    {
        $idOnServer = $tokenOnServer === null ? null : Tunnel::idFromToken($tokenOnServer);

        if ($idOnServer === null) {
            return null;
        }

        $tunnel = spin(fn () => $tunnelService->find($idOnServer), 'Finding the server’s tunnel…');

        if ($tunnel === null) {
            $this->ensureReplacingUnknownTunnelIsConfirmed();

            return null;
        }

        return $tunnel->deleted ? null : $tunnel;
    }

    private function ensureReplacingUnknownTunnelIsConfirmed(): void
    {
        if (! $this->input->isInteractive()) {
            throw CloudflareRequestException::tunnelInAnotherAccount();
        }

        warning(
            'The server already runs a tunnel that this Cloudflare account can’t see, perhaps for another project. Replacing it cuts every address that tunnel serves.',
        );

        if (! confirm('Replace it with a tunnel in this account?', default: false)) {
            throw ConfirmationRequiredException::declined();
        }
    }

    /**
     * @param  Collection<int, DnsRecord>  $records
     */
    private function ensureRecordsMayBeReplaced(Collection $records, string $hostname, ?Tunnel $tunnel): void
    {
        if ($records->isEmpty() || $records->contains(fn (DnsRecord $record) => $this->pointsAtTunnel($record, $tunnel))) {
            return;
        }

        if (! $this->input->isInteractive()) {
            throw ConfirmationRequiredException::forReplacing($records->map->label()->join(', ', ' and '));
        }

        note("These records point somewhere else.\n" . $records->map->label()->join("\n"));

        if (! confirm("Replace them so {$hostname} points at the tunnel?", default: false)) {
            throw ConfirmationRequiredException::declined();
        }
    }

    /**
     * @param  Collection<int, DnsRecord>  $records
     */
    private function pointAtTunnel(
        DnsService $dnsService,
        Zone $zone,
        string $hostname,
        Tunnel $tunnel,
        Collection $records,
    ): void {
        $current = $records->first(fn (DnsRecord $record) => $this->pointsAtTunnel($record, $tunnel));

        if ($current !== null) {
            if (! $current->proxied) {
                spin(fn () => $dnsService->changeProxy($current, true), 'Proxying the address through Cloudflare…');
            }

            return;
        }

        if ($records->isNotEmpty()) {
            spin(fn () => $records->each(fn (DnsRecord $record) => $dnsService->deleteRecord($record)), 'Removing the old records…');
        }

        spin(
            fn () => $dnsService->createRecord($zone, DnsRecordType::Cname, $hostname, $tunnel->address(), proxied: true),
            'Pointing the address at the tunnel…',
        );

        info("{$hostname} points at the tunnel.");
    }

    private function pointsAtTunnel(DnsRecord $record, ?Tunnel $tunnel): bool
    {
        return $tunnel !== null && $record->is(DnsRecordType::Cname) && $record->content === $tunnel->address();
    }

    /**
     * GitHub Actions reaches SSH through the tunnel too, so service
     * tokens may pass. Only this application is touched, as
     * access:apply would also remove ones not yet saved.
     */
    private function protect(AccessService $accessService, AccessSettings $access, string $hostname): void
    {
        $name = $this->applicationName();

        $application = ['domain' => $hostname, 'service_tokens' => true];

        new SettingsFile($this->project())->update(function (array $settings) use ($name, $application) {
            $settings['access']['applications'][$name] = $application;

            return $settings;
        });

        $wanted = new AccessSettings([$name => $application], $access->emails, $access->emailDomains, $access->sessionDuration);

        $policies = $accessService->savePolicies($wanted);

        $changes = AccessChangeSet::between($wanted, $accessService->applications()->only([$name]), $policies);

        $changes->toCreate->each(fn (AccessApplication $application) => $accessService->create($application, $policies));

        $changes->toUpdate->each(fn (array $pair) => $accessService->update($pair[0], $pair[1], $policies));
    }

    /**
     * cloudflared.sh restarts a running cloudflared a few seconds after it
     * finishes, so the connection is only checked once that has happened.
     */
    private function waitForDelayedRestart(): void
    {
        Sleep::for(10)->seconds();
    }

    private function waitUntilConnected(TunnelService $tunnelService, Tunnel $tunnel): bool
    {
        for ($attempt = 1; $attempt <= $this->connectionAttempts(); $attempt++) {
            if ($tunnelService->isConnected($tunnel)) {
                return true;
            }

            Sleep::for(2)->seconds();
        }

        return false;
    }

    private function sshWorksThroughTunnel(SshService $server, TerminalService $terminalService, string $hostname): bool
    {
        if (! Process::run(['cloudflared', '--version'])->successful()) {
            error(
                'Install cloudflared on this machine, so SSH can go through the tunnel, then run this again. Port 22 stays open.',
            );

            return false;
        }

        note('Checking SSH through the tunnel. Cloudflare Access may open your browser so you can sign in.');

        $exitCode = $terminalService->run(
            $server->commandThroughProxy($this->proxyCommand($hostname), ['true']),
            $this->outputWriter(),
        );

        if ($exitCode !== self::SUCCESS) {
            error("SSH did not work through {$hostname}, so port 22 stays open. Run this again once it does.");

            return false;
        }

        info('SSH works through the tunnel.');

        return true;
    }

    /**
     * Guppi and Kamal connect to the server's own address, so that
     * address goes through the tunnel as well as the alias does.
     */
    private function addSshAliases(KamalConfiguration $configuration, string $hostname): bool
    {
        $exitCode = $this->call('ssh:alias', [
            '--environment' => $this->environment()->name,
            '--proxy-command' => $this->proxyCommand($hostname),
        ]);

        if ($exitCode !== self::SUCCESS) {
            return false;
        }

        SshConfigFile::forThisUser()->put($configuration->primaryHost, ['ProxyCommand' => $this->proxyCommand($hostname)]);

        $resolved = Process::run(['ssh', '-G', '-p', (string) $configuration->sshPort, "{$configuration->sshUser}@{$configuration->primaryHost}"]);

        if (! str_contains($resolved->output(), 'proxycommand ' . $this->proxyCommand($hostname))) {
            warning(
                "Settings earlier in ~/.ssh/config win over the ones Guppi added for {$configuration->primaryHost}, so Guppi and Kamal would still use port 22. Move those settings into a Host * block at the end of the file, then run this again.",
            );

            return false;
        }

        info("Guppi and Kamal now reach {$configuration->primaryHost} through the tunnel from this machine.");

        return true;
    }

    private function offerFirewall(): int
    {
        if (! $this->input->isInteractive()) {
            note('Run guppi server:firewall to close port 22.');

            return self::SUCCESS;
        }

        if ($this->project()->server()->sshAllowedFrom !== [] && ! confirm('Update the firewall now?', default: false, hint: 'Only Cloudflare will reach ports 80 and 443, and only server.ssh_from will reach port 22.')) {
            return self::SUCCESS;
        }

        $this->call('server:firewall');

        return self::SUCCESS;
    }

    private function proxyCommand(string $hostname): string
    {
        return "cloudflared access ssh --hostname {$hostname}";
    }

    /**
     * Other environments get their name added, so production
     * and QA on separate servers never share one application.
     */
    private function applicationName(): string
    {
        return $this->isDefaultEnvironment() ? 'SSH' : 'SSH ' . $this->environment()->name;
    }

    private function connectionAttempts(): int
    {
        return 30;
    }
}
