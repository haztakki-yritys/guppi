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
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\error;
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
    private ?HetznerServer $starting = null;

    public function handle(
        HetznerService $hetznerService,
        PublicAddressService $publicAddressService,
        SshWaitService $sshWaitService,
    ): int {
        $this->askForMissingTokens(AccountToken::Hetzner);

        $name = $this->project()->server()->name ?? $this->askForServerName();

        $existing = spin(fn () => $hetznerService->findServer($name), 'Looking for the server…');

        $previousAddress = $this->project()->server()->address;

        if ($existing !== null) {
            return $this->useExistingServer($hetznerService, $sshWaitService, $existing, $previousAddress);
        }

        if ($previousAddress !== null && ! $this->previousServerIsGone($hetznerService, $name, $previousAddress)) {
            return self::FAILURE;
        }

        $order = $this->chooseOrder($hetznerService, $name);

        $this->rememberOrder($order);

        $firewallId = $this->prepareFirewall($hetznerService, $publicAddressService, $name);

        $hostKey = HostKey::generate();

        $server = spin(fn () => $hetznerService->orderServer(
            $order,
            $firewallId,
            new CloudConfig($hostKey),
            $this->project()->name(),
        ), "Creating “{$name}”…");

        $this->trustHostKey((string) $server->ipv4, $hostKey->publicKey);

        $this->pointKamalAt((string) $server->ipv4, $previousAddress, $order->dockerArchitecture());

        $this->rememberServer($name, (string) $server->ipv4);

        return $this->finishStarting($hetznerService, $sshWaitService, $server, 'Created “%s” at %s and %s.');
    }

    /**
     * Without a terminal, the project's name could match a server
     * another project uses, so the name has to be chosen.
     */
    private function askForServerName(): string
    {
        return Str::slug($this->askFor('server.name', fn () => text(
            'Server name',
            default: Str::slug($this->project()->name()),
            required: true,
            validate: fn (string $value) => Str::slug($value) === '' ? 'Use at least one letter or number.' : null,
            hint: 'To host several projects on one server, give each the same server name.',
        )));
    }

    private function useExistingServer(
        HetznerService $hetznerService,
        SshWaitService $sshWaitService,
        HetznerServer $server,
        ?string $previousAddress,
    ): int {
        if ($server->ipv4 !== null && $server->ipv4 === $previousAddress) {
            info("“{$server->name}” already exists at {$server->ipv4}, so Guppi didn’t create another.");
        } else {
            info("“{$server->name}” already exists at {$server->ipv4}.");

            $this->ensureServerMayBeAdopted($server);

            $this->pointKamalAt((string) $server->ipv4, $previousAddress, $server->dockerArchitecture());

            $this->rememberServer($server->name, (string) $server->ipv4);

            $this->sshService((string) $server->ipv4)->forgetHostKey();
        }

        if (! $server->isLabelledFor($this->project()->name())) {
            spin(
                fn () => $hetznerService->labelForProject($server, $this->project()->name()),
                'Labelling the server for this project…',
            );
        }

        if ($server->isOff()) {
            return $this->explainServerIsOff($server);
        }

        if (! $server->isRunning()) {
            return $this->finishStarting($hetznerService, $sshWaitService, $server, '“%s” is running at %s and %s.');
        }

        $this->pinHostKey($server);

        note("If it isn’t provisioned yet, run guppi server:provision --host={$server->ipv4} --user=root");

        return self::SUCCESS;
    }

    private function explainServerIsOff(HetznerServer $server): int
    {
        error(
            "“{$server->name}” is off. Power it on in the Hetzner Console, then run guppi server:create again.",
        );

        return self::FAILURE;
    }

    /**
     * A server another project created has a key only that project
     * pinned, so this one learns it now and keeps it, rather than
     * letting the first deploy trust whatever key it sees.
     */
    private function pinHostKey(HetznerServer $server): void
    {
        $sshService = $this->sshService((string) $server->ipv4);

        if ($sshService->hasCheckedHostKey()) {
            return;
        }

        $publicKey = spin(fn () => $sshService->scanHostKey(), 'Learning the server’s host key…');

        if ($publicKey === null) {
            warning(
                "Guppi couldn’t learn the host key of “{$server->name}”, so the first connection trusts whichever key it sees. To pin it now, copy the server’s line from another project’s .guppi/known_hosts into this one.",
            );

            return;
        }

        $this->trustHostKey((string) $server->ipv4, $publicKey);

        info("Pinned the host key of “{$server->name}” in .guppi/known_hosts, with the fingerprint {$this->fingerprintOf($publicKey)}.");

        note('If another project uses the server, check it matches what ssh-keygen -lf .guppi/known_hosts prints in that project.');
    }

    /**
     * The SHA256 fingerprint ssh-keygen -l prints for the key.
     */
    private function fingerprintOf(string $publicKey): string
    {
        $blob = base64_decode(Str::after($publicKey, ' '), true) ?: '';

        return 'SHA256:' . rtrim(base64_encode(hash('sha256', $blob, true)), '=');
    }

    private function previousServerIsGone(HetznerService $hetznerService, string $name, string $address): bool
    {
        $atAddress = spin(fn () => $hetznerService->findServerByAddress($address), 'Looking for the server…');

        if ($atAddress === null) {
            info("Hetzner has no server at {$address} any more, so Guppi creates “{$name}” to replace it.");

            return true;
        }

        error(
            "Hetzner has no server called “{$name}”, but “{$atAddress->name}” has the address in guppi.yml, {$address}. If it’s this project’s server, set server.name to “{$atAddress->name}” in guppi.yml. Otherwise remove server.address and run guppi server:create again.",
        );

        return false;
    }

    private function finishStarting(
        HetznerService $hetznerService,
        SshWaitService $sshWaitService,
        HetznerServer $server,
        string $runningMessage,
    ): int {
        $this->starting = $server;

        $pid = getmypid();

        register_shutdown_function(function () use ($pid) {
            if ($this->starting !== null && getmypid() === $pid) {
                warning("Stopped waiting for “{$this->starting->name}” to start. It’s at {$this->starting->ipv4} and saved in guppi.yml.");

                $this->noteHowToCarryOn();

                exit($this->interruptedExitCode());
            }
        });

        try {
            $started = spin(fn () => $hetznerService->waitUntilRunning($server), "Starting “{$server->name}”…");
        } catch (ConnectionException) {
            $started = $server;
        } finally {
            $this->starting = null;
        }

        if ($started->isOff()) {
            return $this->explainServerIsOff($started);
        }

        if (! $started->isRunning()) {
            warning("“{$server->name}” is at {$server->ipv4} and saved in guppi.yml, but Guppi couldn’t see it start.");

            $this->noteHowToCarryOn();

            return self::FAILURE;
        }

        $server = $started;

        info(sprintf($runningMessage, $server->name, $server->ipv4, $server->ipv6Address()));

        if (! spin(fn () => $sshWaitService->untilAnswering($server->ipv4), 'Waiting for the server to finish booting…')) {
            warning(
                'SSH is not answering yet. Give it a minute. If it still doesn’t answer, this machine may reach the internet from another address than the firewall allows, so add that one to server.ssh_from in guppi.yml and run guppi server:firewall --keep-web-open.',
            );
        } else {
            $this->pinHostKey($server);
        }

        note("Next, run guppi server:provision --host={$server->ipv4} --user=root");

        return self::SUCCESS;
    }

    /**
     * Laravel Prompts exits with 0 when Ctrl+C stops a spinner, so
     * a script would take the interrupted run for a finished one.
     */
    private function interruptedExitCode(): int
    {
        return 130;
    }

    private function noteHowToCarryOn(): void
    {
        note('Check it in the Hetzner Console if you like, then run guppi server:create again to wait for it. Guppi won’t create another server.');
    }

    private function chooseOrder(HetznerService $hetznerService, string $name): ServerOrder
    {
        $settings = $this->project()->server();

        $location = $settings->location ?? $this->askFor('server.location', fn () => select(
            'Where should the server be?',
            spin(fn () => $hetznerService->locations(), 'Loading Hetzner’s locations…')->all(),
        ));

        if ($settings->location !== null) {
            $this->ensureLocationExists($hetznerService, $location);
        }

        $types = spin(fn () => $hetznerService->serverTypesIn($location), 'Loading the server types…');

        $type = $settings->type ?? $this->askFor('server.type', fn () => select(
            'Which server type?',
            $types->mapWithKeys(fn (ServerType $type) => [$type->name => $type->description()])->all(),
            scroll: 12,
        ));

        $this->ensureTypeCanBeOrdered($type, $location, $types->pluck('name')->all());

        $sshKeyNames = $settings->sshKeyNames ?: $this->askFor('server.ssh_keys', fn () => $this->chooseSshKeys(
            $hetznerService,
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

    private function ensureLocationExists(HetznerService $hetznerService, string $location): void
    {
        $locations = spin(fn () => $hetznerService->locations(), 'Loading Hetzner’s locations…');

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
    private function chooseSshKeys(HetznerService $hetznerService): array
    {
        $names = spin(fn () => $hetznerService->sshKeyNames(), 'Loading your SSH keys…');

        if ($names === []) {
            return [$this->addLocalSshKey($hetznerService)];
        }

        return multiselect('Which SSH keys may sign in?', $names, default: $names, required: true);
    }

    private function addLocalSshKey(HetznerService $hetznerService): string
    {
        $sshKeyService = new SshKeyService;

        $keys = $sshKeyService->publicKeys();

        if ($keys === []) {
            throw HetznerRequestException::noSshKeys();
        }

        $path = count($keys) === 1
            ? array_key_first($keys)
            : select('Your Hetzner project has no SSH keys. Which of yours should it use?', array_keys($keys));

        $name = $sshKeyService->nameFor($keys[$path]);

        if (count($keys) === 1 && ! confirm("Your Hetzner project has no SSH keys. Add {$path} as “{$name}”?")) {
            throw HetznerRequestException::noSshKeys();
        }

        spin(fn () => $hetznerService->addSshKey($name, $keys[$path]), 'Adding your SSH key…');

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
    private function trustHostKey(string $address, string $publicKey): void
    {
        $sshService = $this->sshService($address);

        $sshService->forgetHostKey();

        $sshService->trustHostKey($publicKey);
    }

    private function sshService(string $address): SshService
    {
        return new SshService($address, 'root', 22, $this->project()->knownHostsPath());
    }

    private function prepareFirewall(
        HetznerService $hetznerService,
        PublicAddressService $publicAddressService,
        string $serverName,
    ): int {
        $firewallName = $this->project()->server()->firewallName ?? $serverName;

        $sshAllowedFrom = $this->project()->server()->sshAllowedFrom ?: $this->thisMachine($publicAddressService);

        $firewallId = spin(fn () => $hetznerService->prepareFirewall(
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
    private function thisMachine(PublicAddressService $publicAddressService): array
    {
        $ranges = spin(fn () => $publicAddressService->ranges(), 'Finding this machine’s address…');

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
