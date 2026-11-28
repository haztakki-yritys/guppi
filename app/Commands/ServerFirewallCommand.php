<?php

declare(strict_types=1);

namespace App\Commands;

use App\Console\GuppiCommand;
use App\Data\FirewallRuleSet;
use App\Data\HetznerServer;
use App\Enums\AccountToken;
use App\Exceptions\ConfirmationRequiredException;
use App\Exceptions\HetznerRequestException;
use App\Exceptions\InvalidProjectSettingsException;
use App\Files\SettingsFile;
use App\Services\HetznerService;
use App\Services\IpRangeService;
use App\Services\PublicAddressService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\info;
use function Laravel\Prompts\spin;
use function Laravel\Prompts\warning;

#[Signature('server:firewall {--allow-this-machine : Add this machine’s address to server.ssh_from first} {--keep-web-open : Only change who may reach SSH, and leave ports 80 and 443 open to everyone} {--force : Apply the rules without asking}')]
#[Description('Let only Cloudflare reach the server’s web ports through a Hetzner Cloud Firewall.')]
class ServerFirewallCommand extends GuppiCommand
{
    public function handle(
        HetznerService $hetzner,
        IpRangeService $cloudflare,
        PublicAddressService $publicAddress,
    ): int {
        $this->askForMissingTokens(AccountToken::Hetzner);

        if ($this->option('allow-this-machine')) {
            $this->allowThisMachine($publicAddress);
        }

        $settings = $this->project()->server();

        $source = $this->project()->settingsPath();

        $serverName = $settings->name ?? throw InvalidProjectSettingsException::missing($source, 'server.name');

        $firewallName = $settings->firewallName ?? $serverName;

        if ($settings->sshAllowedFrom === [] && ! $this->sshThroughTunnelIsConfirmed()) {
            return self::FAILURE;
        }

        $server = spin(fn () => $hetzner->findServer(
            $serverName,
        ), 'Looking for the server…') ?? throw HetznerRequestException::serverNotFound($serverName);

        $this->ensureServerIsGuppis($server);

        $rules = $this->option('keep-web-open')
            ? FirewallRuleSet::forNewServer($settings->sshAllowedFrom)
            : new FirewallRuleSet(spin(
                fn () => $cloudflare->all(),
                'Loading Cloudflare’s addresses…',
            ), $settings->sshAllowedFrom);

        spin(fn () => $hetzner->applyFirewall($firewallName, $rules->toApi(), $server), 'Updating the firewall…');

        info(
            $this->option('keep-web-open')
                ? "“{$firewallName}” now lets only server.ssh_from reach SSH on “{$serverName}”."
                : "“{$firewallName}” now lets only Cloudflare reach ports 80 and 443 on “{$serverName}”.",
        );

        return self::SUCCESS;
    }

    private function allowThisMachine(PublicAddressService $publicAddress): void
    {
        $ranges = spin(fn () => $publicAddress->ranges(), 'Finding this machine’s address…');

        if ($ranges === []) {
            throw InvalidProjectSettingsException::invalid(
                'server.ssh_from',
                'this machine’s address, which Guppi could not find, so add it by hand',
            );
        }

        new SettingsFile($this->project())->update(function (array $settings) use ($ranges) {
            $settings['server']['ssh_from'] = array_values(array_unique([
                ...($settings['server']['ssh_from'] ?? []),
                ...$ranges,
            ]));

            return $settings;
        });

        info('Added ' . implode(' and ', $ranges) . ' to server.ssh_from.');
    }

    private function sshThroughTunnelIsConfirmed(): bool
    {
        if ($this->option('force')) {
            return true;
        }

        warning('“server.ssh_from” is empty, so SSH will only work through Cloudflare Tunnel.');

        if (! $this->input->isInteractive()) {
            throw ConfirmationRequiredException::forAnswer('--force');
        }

        return confirm('Have you checked that SSH through the tunnel works?', default: false);
    }

    private function ensureServerIsGuppis(HetznerServer $server): void
    {
        if ($server->isManagedByGuppi || $this->option('force')) {
            return;
        }

        if (! $this->input->isInteractive()) {
            throw HetznerRequestException::serverNotGuppis($server->name);
        }

        if (! confirm("Guppi didn’t make “{$server->name}”. Put it behind this firewall anyway?", default: false)) {
            throw ConfirmationRequiredException::declined();
        }
    }
}
