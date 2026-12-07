<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\DnsRecord;
use App\Data\Zone;
use App\Enums\AccountToken;
use App\Enums\DnsRecordType;
use App\Enums\SslMode;
use App\Exceptions\CloudflareRequestException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;

readonly class DnsService
{
    public function __construct(
        private SecretService $secretService,
    ) {}

    public function zoneFor(string $domain): Zone
    {
        foreach ($this->candidateZoneNames($domain) as $name) {
            $zone = $this->successful($this->request()->get('zones', ['name' => $name]))->json('result.0');

            if ($zone !== null) {
                return new Zone($zone['id'], $zone['name']);
            }
        }

        throw CloudflareRequestException::noZoneFor($domain);
    }

    /**
     * Only one CNAME, or any number of A and AAAA records,
     * can share a name, so all three types matter.
     *
     * @return Collection<int, DnsRecord>
     */
    public function addressRecords(Zone $zone, string $name): Collection
    {
        return $this
            ->listAll("zones/{$zone->id}/dns_records", ['name.exact' => $name])
            ->map(fn (array $record) => DnsRecord::fromApi([...$record, 'zone_id' => $zone->id]))
            ->filter(fn (DnsRecord $record) => $record->isAddressRecord())
            ->values();
    }

    public function createRecord(Zone $zone, DnsRecordType $type, string $name, string $address, bool $proxied): void
    {
        $this->successful($this->request()->post("zones/{$zone->id}/dns_records", [
            'type' => $type->value,
            'name' => $name,
            'content' => $address,
            'proxied' => $proxied,
            'ttl' => 1,
            'comment' => 'Managed by Guppi',
        ]));
    }

    public function changeProxy(DnsRecord $record, bool $proxied): void
    {
        $this->successful($this->request()->patch("zones/{$record->zoneId}/dns_records/{$record->id}", [
            'proxied' => $proxied,
        ]));
    }

    /**
     * @param  list<string>  $addresses
     * @return Collection<int, DnsRecord>
     */
    public function recordsPointingAt(array $addresses): Collection
    {
        return $this
            ->zones()
            ->flatMap(fn (Zone $zone) => Collection::make($addresses)->flatMap(fn (string $address) => $this
                ->listAll("zones/{$zone->id}/dns_records", ['content.exact' => $address])
                ->map(fn (array $record) => DnsRecord::fromApi([...$record, 'zone_id' => $zone->id]))))
            ->filter(fn (DnsRecord $record) => $record->is(DnsRecordType::A) || $record->is(DnsRecordType::Aaaa))
            ->unique(fn (DnsRecord $record) => $record->id)
            ->values();
    }

    public function deleteRecord(DnsRecord $record): void
    {
        $this->successful($this->request()->delete("zones/{$record->zoneId}/dns_records/{$record->id}"));
    }

    public function sslMode(Zone $zone): SslMode
    {
        return SslMode::from($this->successful($this->request()->get("zones/{$zone->id}/settings/ssl"))->json(
            'result.value',
        ));
    }

    public function changeSslMode(Zone $zone, SslMode $mode): void
    {
        $this->successful($this->request()->patch("zones/{$zone->id}/settings/ssl", ['value' => $mode->value]));
    }

    public function redirectHost(Zone $zone, string $from, string $to): void
    {
        $rule = [
            'action' => 'redirect',
            'action_parameters' => [
                'from_value' => [
                    'preserve_query_string' => true,
                    'status_code' => 301,
                    'target_url' => ['expression' => "concat(\"https://{$to}\", http.request.uri.path)"],
                ],
            ],
            'description' => "Redirect {$from} to {$to}. Managed by Guppi",
            'expression' => "(http.host eq \"{$from}\")",
        ];

        $entrypoint = "zones/{$zone->id}/rulesets/phases/http_request_dynamic_redirect/entrypoint";

        $response = $this->ensureTokenMayEditRedirects($this->request()->get($entrypoint));

        if ($response->status() === 404) {
            $this->successful($this->ensureTokenMayEditRedirects($this->request()->put($entrypoint, ['rules' => [$rule]])));

            return;
        }

        $ruleset = $this->successful($response)->json('result');

        if (Collection::make($ruleset['rules'] ?? [])->contains('expression', $rule['expression'])) {
            return;
        }

        $this->successful($this->ensureTokenMayEditRedirects($this->request()->post(
            "zones/{$zone->id}/rulesets/{$ruleset['id']}/rules",
            $rule,
        )));
    }

    /**
     * The token has already read the zone, so a refusal
     * here means it lacks the permission redirect rules need.
     */
    private function ensureTokenMayEditRedirects(Response $response): Response
    {
        if ($response->status() === 403) {
            throw CloudflareRequestException::missingPermissions(
                ['Single Redirect Edit'],
                $this->secretService->locationOf(AccountToken::Cloudflare),
            );
        }

        return $response;
    }

    /**
     * @return Collection<int, Zone>
     */
    private function zones(): Collection
    {
        return $this->listAll('zones')->map(fn (array $zone) => new Zone($zone['id'], $zone['name']));
    }

    /**
     * @param  array<string, string>  $query
     * @return Collection<int, array<string, mixed>>
     */
    private function listAll(string $path, array $query = []): Collection
    {
        $results = Collection::make();

        $page = 1;

        do {
            $response = $this->successful($this->request()->get($path, [
                ...$query,
                'per_page' => $this->pageSize(),
                'page' => $page,
            ]));

            $results = $results->concat($response->json('result') ?? []);

            $page++;
        } while ($page <= (int) $response->json('result_info.total_pages', 1));

        return $results;
    }

    /**
     * @return Collection<int, string>
     */
    private function candidateZoneNames(string $domain): Collection
    {
        $labels = explode('.', $domain);

        return Collection::times(count($labels) - 1, fn (int $start) => implode('.', array_slice($labels, $start - 1)));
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

    private function request(): PendingRequest
    {
        return Http::baseUrl('https://api.cloudflare.com/client/v4')
            ->withToken($this->secretService->get('CLOUDFLARE_API_TOKEN'))
            ->acceptJson()
            ->asJson();
    }

    private function pageSize(): int
    {
        return 50;
    }
}
