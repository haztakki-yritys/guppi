<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\AccessApplication;
use App\Data\AccessPolicySet;
use App\Data\Project;
use App\Enums\AccountToken;
use App\Exceptions\CloudflareRequestException;
use App\Settings\AccessSettings;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

readonly class AccessService
{
    public function __construct(
        private SecretService $secrets,
        private Project $project,
    ) {}

    /**
     * @return Collection<string, AccessApplication>
     */
    public function applications(): Collection
    {
        return $this
            ->list('access/apps')
            ->filter(fn (array $application) => Str::startsWith($application['name'], $this->prefix()))
            ->map(fn (array $application) => AccessApplication::fromApi($application, $this->prefix()))
            ->keyBy(fn (AccessApplication $application) => $application->name);
    }

    /**
     * Cloudflare's newer Access applications take reusable policies, so
     * Guppi keeps one for people and one for service tokens in each
     * project, and points the project's applications at them.
     */
    public function savePolicies(AccessSettings $settings): AccessPolicySet
    {
        $existing = $this->list('access/policies')->keyBy('name');

        return new AccessPolicySet(
            peopleId: $this->savePolicy($existing->get(AccessPolicySet::peopleName($this->prefix())), [
                'name' => AccessPolicySet::peopleName($this->prefix()),
                'decision' => 'allow',
                'include' => $this->allowedPeople($settings),
                'session_duration' => $settings->sessionDuration,
            ]),
            serviceTokensId: $this->savePolicy($existing->get(AccessPolicySet::serviceTokensName($this->prefix())), [
                'name' => AccessPolicySet::serviceTokensName($this->prefix()),
                'decision' => 'non_identity',
                'include' => [['any_valid_service_token' => (object) []]],
            ]),
        );
    }

    public function create(AccessApplication $application, AccessPolicySet $policies): void
    {
        $this->successful($this->request()->post('access/apps', $this->payload($application, $policies)));
    }

    public function update(AccessApplication $existing, AccessApplication $application, AccessPolicySet $policies): void
    {
        $this->successful($this->request()->put(
            "access/apps/{$existing->id}",
            $this->payload($application, $policies),
        ));
    }

    public function delete(AccessApplication $application): void
    {
        $this->successful($this->request()->delete("access/apps/{$application->id}"));
    }

    /**
     * @param  array<string, mixed>|null  $existing
     * @param  array<string, mixed>  $policy
     */
    private function savePolicy(?array $existing, array $policy): string
    {
        if ($existing === null) {
            return $this->successful($this->request()->post('access/policies', $policy))->json('result.id');
        }

        $this->successful($this->request()->put("access/policies/{$existing['id']}", $policy));

        return $existing['id'];
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(AccessApplication $application, AccessPolicySet $policies): array
    {
        return [
            'name' => $this->prefix() . $application->name,
            'domain' => $application->domain,
            'type' => 'self_hosted',
            'policies' => $policies->forApplication($application),
        ];
    }

    /**
     * @return list<array<string, array<string, string>>>
     */
    private function allowedPeople(AccessSettings $settings): array
    {
        return [
            ...array_map(fn (string $email) => ['email' => ['email' => $email]], $settings->emails),
            ...array_map(fn (string $domain) => ['email_domain' => ['domain' => $domain]], $settings->emailDomains),
        ];
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function list(string $path): Collection
    {
        $results = Collection::make();

        $page = 1;

        do {
            $response = $this->successful($this->request()->get($path, ['per_page' => 100, 'page' => $page]));

            $results = $results->concat($response->json('result') ?? []);

            $page++;
        } while ($page <= (int) $response->json('result_info.total_pages', 1));

        return $results;
    }

    private function prefix(): string
    {
        return AccessApplication::namePrefix($this->project->name());
    }

    private function successful(Response $response): Response
    {
        if (CloudflareRequestException::isTokenProblem($response)) {
            throw CloudflareRequestException::tokenRefused($this->secrets->locationOf(AccountToken::Cloudflare));
        }

        if ($response->failed()) {
            throw CloudflareRequestException::from($response);
        }

        return $response;
    }

    private function request(): PendingRequest
    {
        $accountId = $this->secrets->get('CLOUDFLARE_ACCOUNT_ID');

        return Http::baseUrl("https://api.cloudflare.com/client/v4/accounts/{$accountId}")
            ->withToken($this->secrets->get('CLOUDFLARE_API_TOKEN'))
            ->acceptJson()
            ->asJson();
    }
}
