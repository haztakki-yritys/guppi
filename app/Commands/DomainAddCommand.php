<?php

declare(strict_types=1);

namespace App\Commands;

use App\Console\EnvironmentCommand;
use App\Data\DnsRecord;
use App\Data\Domain;
use App\Data\Environment;
use App\Data\Zone;
use App\Enums\AccountToken;
use App\Enums\DnsRecordType;
use App\Enums\SslMode;
use App\Exceptions\ConfirmationRequiredException;
use App\Exceptions\InvalidDomainException;
use App\Exceptions\InvalidProjectSettingsException;
use App\Files\DeployFile;
use App\Services\DnsService;
use App\Services\GitService;
use App\Services\HetznerService;
use App\Services\HttpsCheckService;
use App\Services\KamalService;
use App\Services\SecretService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\error;
use function Laravel\Prompts\info;
use function Laravel\Prompts\note;
use function Laravel\Prompts\spin;
use function Laravel\Prompts\text;
use function Laravel\Prompts\warning;

#[Signature('domain:add {domains?* : The domains, such as example.com www.example.com} {--force : Skip the confirmation for protected environments}')]
#[Description('Point domains at an environment’s server through Cloudflare and serve them over HTTPS.')]
class DomainAddCommand extends EnvironmentCommand
{
    public function handle(
        DnsService $dns,
        KamalService $kamal,
        HetznerService $hetzner,
        SecretService $secrets,
        HttpsCheckService $https,
        GitService $git,
    ): int {
        $this->ensureNotAPreview();

        $this->askForMissingTokens(AccountToken::Cloudflare);

        $domains = $this->domains($dns);

        $this->ensureEnvironmentChangeIsConfirmed('point ' . $this->namesOf($domains) . ' at it');

        $addresses = $this->serverAddresses($kamal, $hetzner, $secrets);

        $existingRecords = $this->existingRecords($dns, $domains);

        $this->ensureReplacementsAreConfirmed($this->conflictingRecords($existingRecords, $addresses));

        $this->pointDomainsAt($dns, $domains, $existingRecords, $addresses);

        info(
            $this->namesOf($domains)
            . ' '
            . ($domains->count() === 1 ? 'points' : 'point')
            . ' at '
            . implode(' and ', $addresses)
            . '.',
        );

        $deployFile = DeployFile::for($this->project(), $this->environment());

        if (! $this->addHttpsDomains($deployFile, $domains)) {
            return self::FAILURE;
        }

        if (! $this->input->isInteractive() || ! confirm('Deploy now, so the site answers on the new addresses?')) {
            note(
                'Run guppi deploy when you are ready, then run this again to check HTTPS and offer the Cloudflare proxy.',
            );

            return self::SUCCESS;
        }

        $git->ensureSomethingIsCommitted();

        $exitCode = $kamal->deploy($this->environment(), $this->outputWriter());

        if ($exitCode !== self::SUCCESS) {
            return $exitCode;
        }

        if (! $this->ensureEveryDomainAnswers($https, $domains, $addresses[DnsRecordType::A->value])) {
            return self::FAILURE;
        }

        $this->offerCloudflareProxy(
            $dns,
            $this->domainsNotYetProxied($domains, $existingRecords, $addresses),
            $addresses,
        );

        return self::SUCCESS;
    }

    /**
     * @return Collection<int, Domain>
     */
    private function domains(DnsService $dns): Collection
    {
        $names = Collection::make($this->argument('domains') ?: [$this->askForDomain()])
            ->map(fn (string $name) => Str::lower(trim($name)))
            ->unique()
            ->values();

        $names->each($this->ensureIsDomain(...));

        $domains = spin(fn () => $names->map(
            fn (string $name) => new Domain($name, $dns->zoneFor($name)),
        ), 'Finding the domains in Cloudflare…');

        return $this->argument('domains') === [] ? $this->withCompanion($domains->first()) : $domains;
    }

    /**
     * @return Collection<int, Domain>
     */
    private function withCompanion(Domain $domain): Collection
    {
        $companion = $domain->companion();

        if ($companion === null || ! confirm("Also serve {$companion}?")) {
            return Collection::make([$domain]);
        }

        return Collection::make([$domain, new Domain($companion, $domain->zone)]);
    }

    /**
     * @param  Collection<int, Domain>  $domains
     */
    private function namesOf(Collection $domains): string
    {
        return $domains->pluck('name')->join(', ', ' and ');
    }

    /**
     * @param  Collection<int, Domain>  $domains
     * @return array<string, Collection<int, DnsRecord>>
     */
    private function existingRecords(DnsService $dns, Collection $domains): array
    {
        return spin(fn () => $domains->mapWithKeys(fn (Domain $domain) => [
            $domain->name => $dns->addressRecords($domain->zone, $domain->name),
        ])->all(), 'Reading the DNS records…');
    }

    /**
     * Anything else at the name, such as a CNAME, a second
     * A record or an AAAA record for a server without
     * IPv6, would send some visitors somewhere else.
     *
     * @param  array<string, Collection<int, DnsRecord>>  $existingRecords
     * @param  array<string, string>  $addresses
     * @return Collection<int, DnsRecord>
     */
    private function conflictingRecords(array $existingRecords, array $addresses): Collection
    {
        return Collection::make($existingRecords)
            ->flatten(1)
            ->reject(
                fn (DnsRecord $record) => (
                    isset($addresses[$record->type]) && $record->pointsAt($addresses[$record->type])
                ),
            )
            ->values();
    }

    /**
     * @param  Collection<int, DnsRecord>  $conflicts
     */
    private function ensureReplacementsAreConfirmed(Collection $conflicts): void
    {
        if ($conflicts->isEmpty()) {
            return;
        }

        if (! $this->input->isInteractive()) {
            throw ConfirmationRequiredException::forReplacing($conflicts->map->label()->join(', ', ' and '));
        }

        note("These records point somewhere else:\n" . $conflicts->map->label()->join("\n"));

        if (! confirm(
            'Replace them?',
            default: false,
            hint: 'Whatever they point at stops getting visitors for these names.',
        )) {
            throw ConfirmationRequiredException::declined();
        }
    }

    /**
     * A CNAME can't share its name with other records, so it goes first,
     * while old addresses stay until the new ones exist, so the name
     * never answers with nothing if Cloudflare refuses a record.
     *
     * @param  Collection<int, Domain>  $domains
     * @param  array<string, Collection<int, DnsRecord>>  $existingRecords
     * @param  array<string, string>  $addresses
     */
    private function pointDomainsAt(
        DnsService $dns,
        Collection $domains,
        array $existingRecords,
        array $addresses,
    ): void {
        [$cnames, $others] = $this->conflictingRecords($existingRecords, $addresses)->partition(
            fn (DnsRecord $record) => $record->is(DnsRecordType::Cname),
        );

        $this->deleteRecords($dns, $cnames);

        $this->createMissingRecords($dns, $domains, $existingRecords, $addresses);

        $this->deleteRecords($dns, $others);
    }

    /**
     * @param  Collection<int, DnsRecord>  $records
     */
    private function deleteRecords(DnsService $dns, Collection $records): void
    {
        $records->each(fn (DnsRecord $record) => spin(fn () => $dns->deleteRecord(
            $record,
        ), "Removing {$record->label()}…"));
    }

    /**
     * @param  Collection<int, Domain>  $domains
     * @param  array<string, Collection<int, DnsRecord>>  $existingRecords
     * @param  array<string, string>  $addresses
     */
    private function createMissingRecords(
        DnsService $dns,
        Collection $domains,
        array $existingRecords,
        array $addresses,
    ): void {
        foreach ($domains as $domain) {
            foreach ($addresses as $type => $address) {
                $exists = $existingRecords[$domain->name]->contains(
                    fn (DnsRecord $record) => $record->type === $type && $record->pointsAt($address),
                );

                if (! $exists) {
                    spin(fn () => $dns->createRecord(
                        $domain->zone,
                        DnsRecordType::from($type),
                        $domain->name,
                        $address,
                        proxied: $this->isProxiedNow($existingRecords[$domain->name]),
                    ), "Pointing {$domain->name} at {$address}…");
                }
            }
        }
    }

    /**
     * Cloudflare can refuse address records with mixed proxy settings at
     * one name, and the old records stay until the new ones exist, so
     * a name that is proxied now gets its new records proxied too.
     *
     * @param  Collection<int, DnsRecord>  $records
     */
    private function isProxiedNow(Collection $records): bool
    {
        return $records->contains(fn (DnsRecord $record) => $record->proxied);
    }

    /**
     * @param  Collection<int, Domain>  $domains
     */
    private function addHttpsDomains(DeployFile $deployFile, Collection $domains): bool
    {
        $served = $domains->every(fn (Domain $domain) => $deployFile->addHttpsDomain($domain->name));

        if (! $served) {
            warning(
                'Guppi could not change '
                . basename($deployFile->path)
                . ' safely, so add this to it and run guppi deploy.',
            );

            note($deployFile->proxySnippet($domains->pluck('name')->all()));

            return false;
        }

        info('Kamal serves ' . $this->namesOf($domains) . ' over HTTPS, set in ' . basename($deployFile->path) . '.');

        $this->warnAboutEnvironmentsThatInheritTheProxy();

        return true;
    }

    /**
     * Kamal merges each destination's file over deploy.yml, so a destination without
     * its own proxy settings would answer on the base environment's domains too.
     */
    private function warnAboutEnvironmentsThatInheritTheProxy(): void
    {
        if ($this->environment()->destination !== null) {
            return;
        }

        $this
            ->project()
            ->environments()
            ->filter(fn (Environment $environment) => $environment->destination !== null)
            ->reject(
                fn (Environment $environment) => DeployFile::for($this->project(), $environment)->definesItsOwnProxy(),
            )
            ->each(fn (Environment $environment) => warning(
                "“{$environment->name}” has no proxy settings of its own, so it would answer on these domains too. Run guppi domain:add -e {$environment->name} to give it its own.",
            ));
    }

    /**
     * @param  Collection<int, Domain>  $domains
     */
    private function ensureEveryDomainAnswers(HttpsCheckService $https, Collection $domains, string $address): bool
    {
        [$answering, $failed] = $domains->partition(fn (Domain $domain) => spin(fn () => $https->answers(
            $domain->name,
            $address,
        ), "Getting a certificate for {$domain->name} from Let’s Encrypt…"));

        $answering->each(fn (Domain $domain) => info("https://{$domain->name} works."));

        if ($failed->isNotEmpty()) {
            error(
                'https://'
                . $failed->pluck('name')->join(', https://')
                . ' did not answer yet. Check guppi logs, then run this again.',
            );
        }

        return $failed->isEmpty();
    }

    /**
     * @param  Collection<int, Domain>  $domains
     * @param  array<string, Collection<int, DnsRecord>>  $existingRecords
     * @param  array<string, string>  $addresses
     * @return Collection<int, Domain>
     */
    private function domainsNotYetProxied(Collection $domains, array $existingRecords, array $addresses): Collection
    {
        return $domains
            ->reject(fn (Domain $domain) => array_all($addresses, fn (
                string $address,
                string $type,
            ) => $existingRecords[$domain->name]->contains(
                fn (DnsRecord $record) => $record->type === $type && $record->pointsAt($address) && $record->proxied,
            )))
            ->values();
    }

    private function ensureNotAPreview(): void
    {
        if ($this->environment()->previewDatabase() !== null) {
            throw InvalidProjectSettingsException::invalid(
                '-e',
                'an environment, because previews get their addresses from previews.host',
            );
        }
    }

    private function askForDomain(): string
    {
        if (! $this->input->isInteractive()) {
            throw ConfirmationRequiredException::forAnswer('the domains');
        }

        return text(
            'Which domain?',
            placeholder: 'shop.example.com',
            required: true,
            validate: fn (string $value) => $this->isDomain($value) ? null : 'Enter a domain such as shop.example.com.',
            hint: 'It has to be on a domain that is already in your Cloudflare account.',
        );
    }

    private function ensureIsDomain(string $name): void
    {
        if (! $this->isDomain($name)) {
            throw InvalidDomainException::named($name);
        }
    }

    private function isDomain(string $value): bool
    {
        return
            filter_var(trim($value), FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false
            && str_contains($value, '.');
    }

    /**
     * @return array{A: string, AAAA?: string}
     */
    private function serverAddresses(KamalService $kamal, HetznerService $hetzner, SecretService $secrets): array
    {
        $kamalHost = spin(
            fn () => $kamal->configuration($this->environment())->primaryHost,
            'Reading Kamal’s settings…',
        );

        $kamalAddress = filter_var($kamalHost, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ?: null;

        $server =
            $this->hetznerServerName() !== null && $secrets->find('HCLOUD_TOKEN') !== null
                ? spin(fn () => $hetzner->findServer($this->hetznerServerName()), 'Looking for the server in Hetzner…')
                : null;

        if ($server !== null && ($kamalAddress === null || $kamalAddress === $server->ipv4)) {
            return array_filter([
                DnsRecordType::A->value => $server->ipv4,
                DnsRecordType::Aaaa->value => $server->ipv6Address(),
            ]);
        }

        return [DnsRecordType::A->value => $kamalAddress ?? $this->askForAddress()];
    }

    private function hetznerServerName(): ?string
    {
        return $this->project()->server()->name;
    }

    private function askForAddress(): string
    {
        if (! $this->input->isInteractive()) {
            throw InvalidProjectSettingsException::missing($this->project()->settingsPath(), 'server.name');
        }

        return text('What is the server’s IPv4 address?', required: true, validate: fn (string $value) => filter_var(
            $value,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_IPV4,
        ) === false
                ? 'Enter an IPv4 address such as 203.0.113.10.'
                : null);
    }

    /**
     * @param  Collection<int, Domain>  $domains
     * @param  array<string, string>  $addresses
     */
    private function offerCloudflareProxy(DnsService $dns, Collection $domains, array $addresses): void
    {
        $domains
            ->reject(fn (Domain $domain) => $domain->isCoveredByCloudflaresCertificate())
            ->each(fn (Domain $domain) => note(
                "{$domain->name} stays DNS only, because Cloudflare’s free certificate only covers one level below {$domain->zone->name}.",
            ));

        $domains = $domains->filter(fn (Domain $domain) => $domain->isCoveredByCloudflaresCertificate());

        if ($domains->isEmpty()) {
            return;
        }

        $wantsProxy = confirm(
            'Send visitors through Cloudflare?',
            hint: 'It hides the server’s address, and lets guppi server:firewall close the web ports to everyone else.',
        );

        $zones = $domains->pluck('zone')->unique('id');

        if (
            ! $wantsProxy || ! $zones->every(fn (Zone $zone) => $this->ensureSslModeReachesServerOverHttps($dns, $zone))
        ) {
            note('The domains stay DNS only.');

            return;
        }

        foreach ($domains as $domain) {
            $dns
                ->addressRecords($domain->zone, $domain->name)
                ->filter(
                    fn (DnsRecord $record) => (
                        isset($addresses[$record->type]) && $record->pointsAt($addresses[$record->type])
                    ),
                )
                ->each(fn (DnsRecord $record) => spin(fn () => $dns->changeProxy(
                    $record,
                    proxied: true,
                ), "Sending {$domain->name} through Cloudflare…"));
        }

        info('Visitors now reach ' . $this->namesOf($domains) . ' through Cloudflare.');
    }

    private function ensureSslModeReachesServerOverHttps(DnsService $dns, Zone $zone): bool
    {
        $mode = spin(fn () => $dns->sslMode($zone), 'Checking Cloudflare’s SSL/TLS mode…');

        if ($mode->usesHttpsToTheServer()) {
            return true;
        }

        $changes = confirm(
            "Cloudflare’s SSL/TLS mode for {$zone->name} is {$mode->label()}, which would send visitors round in circles. Change it to Full (strict)?",
            default: false,
            hint: "It applies to every site on {$zone->name}, so check their servers have certificates too.",
        );

        if ($changes) {
            spin(fn () => $dns->changeSslMode($zone, SslMode::Strict), 'Changing the SSL/TLS mode…');
        }

        return $changes;
    }
}
