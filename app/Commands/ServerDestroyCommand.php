<?php

declare(strict_types=1);

namespace App\Commands;

use App\Console\GuppiCommand;
use App\Data\DnsRecord;
use App\Data\HetznerServer;
use App\Enums\AccountToken;
use App\Exceptions\ConfirmationRequiredException;
use App\Exceptions\InvalidProjectSettingsException;
use App\Services\DnsService;
use App\Services\HetznerService;
use App\Services\SecretService;
use App\Services\SshService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

use function Laravel\Prompts\info;
use function Laravel\Prompts\multiselect;
use function Laravel\Prompts\note;
use function Laravel\Prompts\spin;
use function Laravel\Prompts\text;
use function Laravel\Prompts\warning;

#[Signature('server:destroy {--force : Delete the server without asking}')]
#[Description('Delete the project’s server in Hetzner Cloud, with everything on it.')]
class ServerDestroyCommand extends GuppiCommand
{
    public function handle(DnsService $dnsService, HetznerService $hetznerService, SecretService $secretService): int
    {
        $this->askForMissingTokens(AccountToken::Hetzner);

        $name = $this->project()->server()->name ?? throw InvalidProjectSettingsException::missing(
            $this->project()->settingsPath(),
            'server.name',
        );

        $server = spin(fn () => $hetznerService->findServer($name), 'Looking for the server…');

        if ($server === null) {
            info("“{$name}” does not exist in Hetzner Cloud, so there is nothing to delete.");

            return self::SUCCESS;
        }

        $this->ensureDeletionIsConfirmed($server);

        spin(fn () => $hetznerService->deleteServer($server), "Deleting “{$name}”…");

        new SshService((string) $server->ipv4, 'root', 22, $this->project()->knownHostsPath())->forgetHostKey();

        info("Deleted “{$name}”.");

        $this->offerToDeleteDnsRecords($dnsService, $secretService, $server);

        note("Kamal still points at {$server->ipv4}. guppi server:create moves it to a new server.");

        return self::SUCCESS;
    }

    private function offerToDeleteDnsRecords(
        DnsService $dnsService,
        SecretService $secretService,
        HetznerServer $server,
    ): void {
        if (! $this->input->isInteractive() || $secretService->find(AccountToken::Cloudflare->value) === null) {
            return;
        }

        $records = spin(fn () => $dnsService->recordsPointingAt(array_values(array_filter([
            $server->ipv4,
            $server->ipv6Address(),
        ]))), 'Looking for Cloudflare DNS records that point at it…');

        if ($records->isEmpty()) {
            return;
        }

        $chosen = multiselect(
            'These Cloudflare DNS records point at the deleted server. Which should Guppi delete?',
            $records->mapWithKeys(fn (DnsRecord $record) => [$record->id => $record->label()])->all(),
            default: $records->pluck('id')->all(),
            hint: 'Keep any that you will move to a new server with guppi domain:add.',
        );

        $toDelete = $records->filter(fn (DnsRecord $record) => in_array($record->id, $chosen, true));

        spin(fn () => $toDelete->each($dnsService->deleteRecord(...)), 'Deleting the DNS records…');

        info('Deleted ' . Str::plural('DNS record', $toDelete->count(), prependCount: true) . '.');
    }

    /**
     * A server labelled for this project alone hosts nothing else, while
     * one without labels may predate them and host anything.
     */
    private function sharingWarning(HetznerServer $server): ?string
    {
        $others = $server->projectsOtherThan($this->project()->name());

        return match (true) {
            $others !== [] => "“{$server->name}” also hosts " . Arr::join($others, ', ', ' and ') . ', and they go with it.',
            $server->isLabelledFor($this->project()->name()) => null,
            default => "Other projects may use “{$server->name}” too, and they go with it.",
        };
    }

    private function ensureDeletionIsConfirmed(HetznerServer $server): void
    {
        if ($this->option('force')) {
            return;
        }

        if (! $this->input->isInteractive()) {
            throw ConfirmationRequiredException::forDeleting($server->name, $this->sharingWarning($server));
        }

        warning(
            "This deletes “{$server->name}” at {$server->ipv4} with everything on it, including databases and files that are not backed up. It cannot be undone.",
        );

        $sharingWarning = $this->sharingWarning($server);

        if ($sharingWarning !== null) {
            warning($sharingWarning);
        }

        text(
            label: "Type “{$server->name}” to delete it and every project on it forever",
            required: true,
            validate: fn (string $answer) => $answer === $server->name ? null : "Type “{$server->name}” exactly.",
        );
    }
}
