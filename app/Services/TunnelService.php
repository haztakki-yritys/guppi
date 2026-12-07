<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\Tunnel;
use App\Data\Zone;
use App\Enums\AccountToken;
use App\Exceptions\CloudflareRequestException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

readonly class TunnelService
{
    public function __construct(
        private SecretService $secretService,
    ) {}

    /**
     * A token cannot list its own permissions, so Guppi reads each
     * area the tunnel needs before it changes anything.
     *
     * @return list<string>
     */
    public function missingPermissions(Zone $zone): array
    {
        $areas = [
            'Access: Apps and Policies Edit' => "{$this->accountPath()}/access/apps",
            'Cloudflare Tunnel Edit' => "{$this->accountPath()}/cfd_tunnel",
            'DNS Edit' => "zones/{$zone->id}/dns_records",
        ];

        $missing = [];

        foreach ($areas as $permission => $path) {
            if ($this->isForbidden($this->request()->get($path, ['per_page' => 1]))) {
                $missing[] = $permission;
            }
        }

        return $missing;
    }

    /**
     * Cloudflare still answers for a tunnel this account deleted, so
     * nothing comes back only when the tunnel is in another account.
     */
    public function find(string $id): ?Tunnel
    {
        $response = $this->request()->get("{$this->accountPath()}/cfd_tunnel/{$id}");

        if ($response->clientError() && ! CloudflareRequestException::isTokenProblem($response)) {
            return null;
        }

        return Tunnel::fromApi($this->successful($response)->json('result'));
    }

    public function findNamed(string $name): ?Tunnel
    {
        $details = $this->successful($this->request()->get("{$this->accountPath()}/cfd_tunnel", [
            'name' => $name,
            'is_deleted' => 'false',
        ]))->json('result.0');

        return $details === null ? null : Tunnel::fromApi($details);
    }

    public function create(string $name): Tunnel
    {
        return Tunnel::fromApi($this->successful($this->request()->post("{$this->accountPath()}/cfd_tunnel", [
            'name' => $name,
            'config_src' => 'cloudflare',
        ]))->json('result'));
    }

    public function token(Tunnel $tunnel): string
    {
        return $this->successful($this->request()->get("{$this->accountPath()}/cfd_tunnel/{$tunnel->id}/token"))->json(
            'result',
        );
    }

    /**
     * Other hostnames on the tunnel, such as another project's on a
     * shared server, are kept, and the rule that catches everything
     * else stays last, as Cloudflare requires.
     */
    public function route(Tunnel $tunnel, string $hostname, string $service): void
    {
        $path = "{$this->accountPath()}/cfd_tunnel/{$tunnel->id}/configurations";

        $config = $this->successful($this->request()->get($path))->json('result.config') ?? [];

        $ingress = $config['ingress'] ?? [];

        $existing = array_find_key(
            $ingress,
            fn (array $rule) => ($rule['hostname'] ?? null) === $hostname && ! isset($rule['path']),
        );

        if ($existing !== null && $ingress[$existing]['service'] === $service) {
            return;
        }

        if ($existing !== null) {
            $ingress[$existing]['service'] = $service;
        } else {
            $catchAll = array_find_key($ingress, fn (array $rule) => ! isset($rule['hostname']));

            array_splice($ingress, $catchAll ?? count($ingress), 0, [['hostname' => $hostname, 'service' => $service]]);

            if ($catchAll === null) {
                $ingress[] = ['service' => 'http_status:404'];
            }
        }

        $this->successful($this->request()->put($path, ['config' => [...$config, 'ingress' => $ingress]]));
    }

    public function isConnected(Tunnel $tunnel): bool
    {
        $status = $this->successful($this->request()->get("{$this->accountPath()}/cfd_tunnel/{$tunnel->id}"))->json(
            'result.status',
        );

        return in_array($status, ['degraded', 'healthy'], true);
    }

    private function isForbidden(Response $response): bool
    {
        if ($response->status() === 401) {
            throw CloudflareRequestException::tokenRefused($this->secretService->locationOf(AccountToken::Cloudflare));
        }

        if ($response->status() === 403) {
            return true;
        }

        $this->successful($response);

        return false;
    }

    private function successful(Response $response): Response
    {
        if (CloudflareRequestException::isTokenProblem($response)) {
            throw CloudflareRequestException::tokenRefused($this->secretService->locationOf(AccountToken::Cloudflare));
        }

        if ($response->failed()) {
            throw CloudflareRequestException::from($response);
        }

        return $response;
    }

    private function accountPath(): string
    {
        return 'accounts/' . $this->secretService->get(AccountToken::CloudflareAccount->value);
    }

    private function request(): PendingRequest
    {
        return Http::baseUrl('https://api.cloudflare.com/client/v4')
            ->withToken($this->secretService->get(AccountToken::Cloudflare->value))
            ->acceptJson()
            ->asJson();
    }
}
