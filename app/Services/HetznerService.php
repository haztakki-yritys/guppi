<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\CloudConfig;
use App\Data\HetznerServer;
use App\Data\ServerOrder;
use App\Data\ServerType;
use App\Enums\AccountToken;
use App\Exceptions\HetznerRequestException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

readonly class HetznerService
{
    public function __construct(
        private SecretService $secretService,
    ) {}

    public function findServer(string $name): ?HetznerServer
    {
        $server = $this->successful($this->request()->get('servers', ['name' => $name]))->json('servers.0');

        return $server === null ? null : HetznerServer::fromApi($server);
    }

    public function findServerByAddress(string $address): ?HetznerServer
    {
        return $this
            ->listAll('servers', 'servers')
            ->map(HetznerServer::fromApi(...))
            ->first(fn (HetznerServer $server) => in_array($address, [$server->ipv4, $server->ipv6Address()], true));
    }

    /**
     * @return Collection<string, string>
     */
    public function locations(): Collection
    {
        return Collection::make($this->successful($this->request()->get('locations'))->json('locations'))
            ->mapWithKeys(fn (array $location) => [$location['name'] => "{$location['city']}, {$location['country']}"])
            ->sortKeys();
    }

    /**
     * @return Collection<int, ServerType>
     */
    public function serverTypesIn(string $location): Collection
    {
        return $this
            ->listAll('server_types', 'server_types')
            ->map(fn (array $type) => ServerType::fromApi($type, $location))
            ->filter(fn (ServerType $type) => $type->canBeOrdered())
            ->sortBy(fn (ServerType $type) => $type->monthlyPrice)
            ->values();
    }

    /**
     * @return list<string>
     */
    public function sshKeyNames(): array
    {
        return $this
            ->listAll('ssh_keys', 'ssh_keys')
            ->pluck('name')
            ->all();
    }

    public function addSshKey(string $name, string $publicKey): void
    {
        $this->successful($this->request()->post('ssh_keys', [
            'name' => $name,
            'public_key' => $publicKey,
            'labels' => ['managed-by' => 'guppi'],
        ]));
    }

    public function orderServer(
        ServerOrder $order,
        int $firewallId,
        CloudConfig $cloudConfig,
        string $project,
    ): HetznerServer {
        $response = $this->successful($this->request()->post('servers', [
            'name' => $order->name,
            'server_type' => $order->type,
            'location' => $order->location,
            'image' => $order->image,
            'ssh_keys' => $order->sshKeyNames,
            'firewalls' => [['firewall' => $firewallId]],
            'user_data' => $cloudConfig->toUserData(),
            'labels' => ['managed-by' => 'guppi', HetznerServer::projectLabel($project) => ''],
            'public_net' => ['enable_ipv4' => true, 'enable_ipv6' => true],
        ]));

        return HetznerServer::fromApi($response->json('server'));
    }

    public function labelForProject(HetznerServer $server, string $project): void
    {
        $this->successful($this->request()->put("servers/{$server->id}", [
            'labels' => [...$server->labels, HetznerServer::projectLabel($project) => ''],
        ]));
    }

    public function deleteServer(HetznerServer $server): void
    {
        $this->successful($this->request()->delete("servers/{$server->id}"));
    }

    /**
     * @param  list<array<string, mixed>>  $rules
     */
    public function applyFirewall(string $name, array $rules, HetznerServer $server): void
    {
        $firewall = $this->findFirewall($name);

        if ($firewall === null) {
            $this->createFirewall($name, $rules, [$this->serverResource($server)]);

            return;
        }

        $this->setFirewallRules($firewall, $rules);

        if (! $this->firewallCovers($firewall, $server)) {
            $this->successful($this->request()->post("firewalls/{$firewall['id']}/actions/apply_to_resources", [
                'apply_to' => [$this->serverResource($server)],
            ]));
        }
    }

    /**
     * @param  list<array<string, mixed>>  $rules
     */
    public function prepareFirewall(string $name, array $rules): int
    {
        $firewall = $this->findFirewall($name);

        if ($firewall === null) {
            return (int) $this->createFirewall($name, $rules, [])['id'];
        }

        $this->setFirewallRules($firewall, $rules);

        return (int) $firewall['id'];
    }

    /**
     * Gives up when the server is off, which it stays until someone
     * powers it on, or after a while, so check whether it is running.
     */
    public function waitUntilRunning(HetznerServer $server): HetznerServer
    {
        foreach (range(1, $this->startChecks()) as $_) {
            if ($server->isRunning() || $server->isOff()) {
                return $server;
            }

            Sleep::for(2)->seconds();

            $server = HetznerServer::fromApi($this->successful($this->request()->get("servers/{$server->id}"))->json(
                'server',
            ));
        }

        return $server;
    }

    /**
     * Setting rules replaces every rule, so a firewall someone made
     * by hand, which may guard other servers, is never taken over.
     *
     * @return array<string, mixed>|null
     */
    private function findFirewall(string $name): ?array
    {
        $firewall = $this->successful($this->request()->get('firewalls', ['name' => $name]))->json('firewalls.0');

        if ($firewall !== null && ($firewall['labels']['managed-by'] ?? null) !== 'guppi') {
            throw HetznerRequestException::firewallNotGuppis($name);
        }

        return $firewall;
    }

    /**
     * @param  list<array<string, mixed>>  $rules
     * @param  list<array<string, mixed>>  $applyTo
     * @return array<string, mixed>
     */
    private function createFirewall(string $name, array $rules, array $applyTo): array
    {
        return $this->successful($this->request()->post('firewalls', array_filter([
            'name' => $name,
            'rules' => $rules,
            'labels' => ['managed-by' => 'guppi'],
            'apply_to' => $applyTo,
        ])))->json('firewall');
    }

    /**
     * @param  array<string, mixed>  $firewall
     * @param  list<array<string, mixed>>  $rules
     */
    private function setFirewallRules(array $firewall, array $rules): void
    {
        $this->successful($this->request()->post("firewalls/{$firewall['id']}/actions/set_rules", ['rules' => $rules]));
    }

    /**
     * @param  array<string, mixed>  $firewall
     */
    private function firewallCovers(array $firewall, HetznerServer $server): bool
    {
        return Collection::make($firewall['applied_to'] ?? [])->contains(
            fn (array $resource) => ($resource['server']['id'] ?? null) === $server->id,
        );
    }

    /**
     * @return array{type: string, server: array{id: int}}
     */
    private function serverResource(HetznerServer $server): array
    {
        return ['type' => 'server', 'server' => ['id' => $server->id]];
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function listAll(string $path, string $key): Collection
    {
        $results = Collection::make();

        $page = 1;

        while ($page !== null) {
            $response = $this->successful($this->request()->get($path, ['per_page' => 50, 'page' => $page]));

            $results = $results->concat($response->json($key) ?? []);

            $page = $response->json('meta.pagination.next_page');
        }

        return $results;
    }

    private function successful(Response $response): Response
    {
        if ($response->status() === 401) {
            throw HetznerRequestException::tokenRefused($this->secretService->locationOf(AccountToken::Hetzner));
        }

        if ($response->failed()) {
            throw HetznerRequestException::from($response);
        }

        return $response;
    }

    private function request(): PendingRequest
    {
        return Http::baseUrl('https://api.hetzner.cloud/v1')
            ->withToken($this->secretService->get('HCLOUD_TOKEN'))
            ->acceptJson()
            ->asJson();
    }

    private function startChecks(): int
    {
        return 60;
    }
}
