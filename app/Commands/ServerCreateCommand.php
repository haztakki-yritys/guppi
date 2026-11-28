<?php

declare(strict_types=1);

namespace App\Commands;

use App\Console\GuppiCommand;
use App\Data\CloudConfig;
use App\Data\Environment;
use App\Data\FirewallRuleSet;
use App\Data\HetznerServer;
use App\Data\HostKey;
use App\Data\ServerOrder;
use App\Data\ServerType;
use App\Enums\AccountToken;
use App\Exceptions\ConfirmationRequiredException;
use App\Exceptions\HetznerRequestException;
use App\Exceptions\InvalidProjectSettingsException;
use App\Files\DeployFile;
use App\Files\SettingsFile;
use App\Services\HetznerService;
use App\Services\PublicAddressService;
use App\Services\SshKeyService;
use App\Services\SshService;
use App\Services\SshWaitService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\info;
use function Laravel\Prompts\multiselect;
use function Laravel\Prompts\note;
use function Laravel\Prompts\select;
use function Laravel\Prompts\spin;
use function Laravel\Prompts\text;
use function Laravel\Prompts\warning;

#[Signature('server:create')]
#[Description('Create the project’s server in Hetzner Cloud, choosing its location, type and SSH keys.')]
class ServerCreateCommand extends GuppiCommand
{
    public function handle(HetznerService $hetzner, SshWaitService $sshWait, PublicAddressService $publicAddress): int
    {
        $this->askForMissingTokens(AccountToken::Hetzner);

        $name = $this->project()->server()->name ?? $this->askFor('server.name', fn () => text(
            'Server name',
            default: Str::slug($this->project()->name()),
            required: true,
        ));

        $existing = spin(fn () => $hetzner->findServer($name), 'Looking for the server…');

        $previousAddress = $this->project()->server()->address;

        if ($existing !== null) {
            info("“{$name}” already exists at {$existing->ipv4}.");

            $this->ensureServerMayBeAdopted($existing);

            $this->pointKamalAt((string) $existing->ipv4, $previousAddress, $existing->dockerArchitecture());

            $this->rememberServer($name, (string) $existing->ipv4);

            return self::SUCCESS;
        }

        $order = $this->chooseOrder($hetzner, $name);

        $this->rememberOrder($order);

        $firewallId = $this->prepareFirewall($hetzner, $publicAddress, $name);

        $hostKey = HostKey::generate();

        $server = spin(fn () => $hetzner->orderServer(
            $order,
            $firewallId,
            new CloudConfig($hostKey),
        ), "Creating “{$name}”…");

        $this->trustHostKey((string) $server->ipv4, $hostKey);

        $this->pointKamalAt((string) $server->ipv4, $previousAddress, $order->dockerArchitecture());

        $this->rememberServer($name, (string) $server->ipv4);

        $server = spin(fn () => $hetzner->waitUntilRunning($server), "Starting “{$name}”…");

        info("Created “{$name}” at {$server->ipv4} and {$server->ipv6Address()}.");

        if (! spin(fn () => $sshWait->untilAnswering($server->ipv4), 'Waiting for the server to finish booting…')) {
            warning(
                'SSH is not answering yet. Give it a minute. If it still doesn’t answer, this machine may reach the internet from another address than the firewall allows, so add that one to server.ssh_from in guppi.yml and run guppi server:firewall --keep-web-open.',
            );
        }

        note("Next, run guppi server:provision --host={$server->ipv4} --user=root");

        return self::SUCCESS;
    }

    private function chooseOrder(HetznerService $hetzner, string $name): ServerOrder
    {
        $settings = $this->project()->server();

        $location = $settings->location ?? $this->askFor('server.location', fn () => select(
            'Where should the server be?',
            spin(fn () => $hetzner->locations(), 'Loading Hetzner’s locations…')->all(),
        ));

        if ($settings->location !== null) {
            $this->ensureLocationExists($hetzner, $location);
        }

        $types = spin(fn () => $hetzner->serverTypesIn($location), 'Loading the server types…');

        $type = $settings->type ?? $this->askFor('server.type', fn () => select(
            'Which server type?',
            $types->mapWithKeys(fn (ServerType $type) => [$type->name => $type->description()])->all(),
            scroll: 12,
        ));

        $this->ensureTypeCanBeOrdered($type, $location, $types->pluck('name')->all());

        $sshKeyNames = $settings->sshKeyNames ?: $this->askFor('server.ssh_keys', fn () => $this->chooseSshKeys(
            $hetzner,
        ));

        return new ServerOrder(
            $name,
            $location,
            $type,
            $settings->image,
            $sshKeyNames,
            $types->firstWhere('name', $type)->architecture,
        );
    }

    private function ensureLocationExists(HetznerService $hetzner, string $location): void
    {
        $locations = spin(fn () => $hetzner->locations(), 'Loading Hetzner’s locations…');

        if (! $locations->has($location)) {
            throw HetznerRequestException::unknownLocation($location, $locations->keys()->all());
        }
    }

    /**
     * A server Guppi didn't make may belong to another project, and
     * provisioning it would upgrade it and turn root sign-in off.
     */
    private function ensureServerMayBeAdopted(HetznerServer $server): void
    {
        if ($server->isManagedByGuppi) {
            return;
        }

        if (! $this->input->isInteractive()) {
            throw HetznerRequestException::serverNotGuppis($server->name);
        }

        if (! confirm("Guppi didn’t make “{$server->name}”. Use it for this project anyway?", default: false)) {
            throw ConfirmationRequiredException::declined();
        }
    }

    /**
     * @return list<string>
     */
    private function chooseSshKeys(HetznerService $hetzner): array
    {
        $names = spin(fn () => $hetzner->sshKeyNames(), 'Loading your SSH keys…');

        if ($names === []) {
            return [$this->addLocalSshKey($hetzner)];
        }

        return multiselect('Which SSH keys may sign in?', $names, default: $names, required: true);
    }

    private function addLocalSshKey(HetznerService $hetzner): string
    {
        $localKeys = new SshKeyService;

        $keys = $localKeys->publicKeys();

        if ($keys === []) {
            throw HetznerRequestException::noSshKeys();
        }

        $path = count($keys) === 1
            ? array_key_first($keys)
            : select('Your Hetzner project has no SSH keys. Which of yours should it use?', array_keys($keys));

        $name = $localKeys->nameFor($keys[$path]);

        if (count($keys) === 1 && ! confirm("Your Hetzner project has no SSH keys. Add {$path} as “{$name}”?")) {
            throw HetznerRequestException::noSshKeys();
        }

        spin(fn () => $hetzner->addSshKey($name, $keys[$path]), 'Adding your SSH key…');

        return $name;
    }

    /**
     * @param  list<string>  $orderable
     */
    private function ensureTypeCanBeOrdered(string $type, string $location, array $orderable): void
    {
        if (! in_array($type, $orderable, true)) {
            throw HetznerRequestException::typeNotAvailable($type, $location, $orderable);
        }
    }

    /**
     * @template TAnswer
     *
     * @param  callable(): TAnswer  $ask
     * @return TAnswer
     */
    private function askFor(string $setting, callable $ask): mixed
    {
        if (! $this->input->isInteractive()) {
            throw InvalidProjectSettingsException::missing($this->project()->settingsPath(), $setting);
        }

        return $ask();
    }

    /**
     * Hetzner hands out addresses again, so a host key from an old server at
     * the same address is forgotten, and the new server's key is known
     * before the first connection, so nobody can pretend to be it.
     */
    private function trustHostKey(string $address, HostKey $hostKey): void
    {
        $server = new SshService($address, 'root', 22, $this->project()->knownHostsPath());

        $server->forgetHostKey();

        $server->trustHostKey($hostKey->publicKey);
    }

    private function prepareFirewall(
        HetznerService $hetzner,
        PublicAddressService $publicAddress,
        string $serverName,
    ): int {
        $firewallName = $this->project()->server()->firewallName ?? $serverName;

        $sshAllowedFrom = $this->project()->server()->sshAllowedFrom ?: $this->thisMachine($publicAddress);

        $firewallId = spin(fn () => $hetzner->prepareFirewall(
            $firewallName,
            FirewallRuleSet::forNewServer($sshAllowedFrom)->toApi(),
        ), 'Preparing the firewall…');

        $this->rememberFirewall($firewallName, $sshAllowedFrom);

        if (! in_array('0.0.0.0/0', $sshAllowedFrom, true)) {
            info("“{$firewallName}” lets only " . Arr::join($sshAllowedFrom, ', ', ' and ') . ' reach SSH.');
        }

        return $firewallId;
    }

    /**
     * @return list<string>
     */
    private function thisMachine(PublicAddressService $publicAddress): array
    {
        $ranges = spin(fn () => $publicAddress->ranges(), 'Finding this machine’s address…');

        if ($ranges === []) {
            warning(
                'Guppi could not find this machine’s address, so SSH stays open to everyone until you run guppi server:firewall --keep-web-open with server.ssh_from set.',
            );

            return ['0.0.0.0/0', '::/0'];
        }

        return $ranges;
    }

    /**
     * The addresses are saved too, so a later server:firewall keeps SSH
     * open to this machine instead of closing it to the tunnel only.
     *
     * @param  list<string>  $sshAllowedFrom
     */
    private function rememberFirewall(string $name, array $sshAllowedFrom): void
    {
        $everyone = in_array('0.0.0.0/0', $sshAllowedFrom, true);

        new SettingsFile($this->project())->update(function (array $settings) use ($name, $sshAllowedFrom, $everyone) {
            $settings['server'] = [
                ...($settings['server'] ?? []),
                'firewall' => $name,
                ...($everyone ? [] : ['ssh_from' => $sshAllowedFrom]),
            ];

            return $settings;
        });
    }

    private function pointKamalAt(string $address, ?string $previousAddress, ?string $architecture): void
    {
        $updated = $this
            ->deployFiles()
            ->filter(fn (DeployFile $file) => $file->pointAtServer($address, $previousAddress, $architecture))
            ->map(fn (DeployFile $file) => basename($file->path));

        if ($updated->isEmpty()) {
            note("Point Kamal’s hosts at {$address} in config/deploy.yml.");

            return;
        }

        info('Kamal deploys to it, set in ' . $updated->join(', ', ' and ') . '.');
    }

    /**
     * @return Collection<int, DeployFile>
     */
    private function deployFiles(): Collection
    {
        return $this
            ->project()
            ->environments()
            ->map(fn (Environment $environment) => DeployFile::for($this->project(), $environment))
            ->push(DeployFile::for(
                $this->project(),
                new Environment('previews', $this->project()->previews()->destination, protected: false),
            ))
            ->filter(fn (DeployFile $file) => File::exists($file->path))
            ->unique(fn (DeployFile $file) => $file->path)
            ->values();
    }

    /**
     * Saved before Hetzner is asked, so a run that fails
     * halfway can be repeated without answering again.
     */
    private function rememberOrder(ServerOrder $order): void
    {
        new SettingsFile($this->project())->update(function (array $settings) use ($order) {
            $settings['server'] = [
                ...($settings['server'] ?? []),
                'name' => $order->name,
                'location' => $order->location,
                'type' => $order->type,
                'ssh_keys' => $order->sshKeyNames,
            ];

            return $settings;
        });
    }

    private function rememberServer(string $name, string $address): void
    {
        new SettingsFile($this->project())->update(function (array $settings) use ($name, $address) {
            $settings['server'] = [...($settings['server'] ?? []), 'name' => $name, 'address' => $address];

            return $settings;
        });
    }
}
