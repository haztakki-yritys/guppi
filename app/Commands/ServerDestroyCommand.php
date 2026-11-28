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
    public function handle(HetznerService $hetzner, DnsService $dns, SecretService $secrets): int
    {
        $this->askForMissingTokens(AccountToken::Hetzner);

        $name = $this->project()->server()->name ?? throw InvalidProjectSettingsException::missing(
            $this->project()->settingsPath(),
            'server.name',
        );

        $server = spin(fn () => $hetzner->findServer($name), 'Looking for the server…');

        if ($server === null) {
            info("“{$name}” does not exist in Hetzner Cloud, so there is nothing to delete.");

            return self::SUCCESS;
        }

        $this->ensureDeletionIsConfirmed($server);

        spin(fn () => $hetzner->deleteServer($server), "Deleting “{$name}”…");

        new SshService((string) $server->ipv4, 'root', 22, $this->project()->knownHostsPath())->forgetHostKey();

        info("Deleted “{$name}”.");

        $this->offerToDeleteDnsRecords($dns, $secrets, $server);

        note("Kamal still points at {$server->ipv4}. guppi server:create moves it to a new server.");

        return self::SUCCESS;
    }

    private function offerToDeleteDnsRecords(DnsService $dns, SecretService $secrets, HetznerServer $server): void
    {
        if (! $this->input->isInteractive() || $secrets->find(AccountToken::Cloudflare->value) === null) {
            return;
        }

        $records = spin(fn () => $dns->recordsPointingAt(array_values(array_filter([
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

        spin(fn () => $toDelete->each($dns->deleteRecord(...)), 'Deleting the DNS records…');

        info('Deleted ' . Str::plural('DNS record', $toDelete->count(), prependCount: true) . '.');
    }

    private function ensureDeletionIsConfirmed(HetznerServer $server): void
    {
        if ($this->option('force')) {
            return;
        }

        if (! $this->input->isInteractive()) {
            throw ConfirmationRequiredException::forDeleting($server->name);
        }

        warning(
            "This deletes “{$server->name}” at {$server->ipv4} with everything on it, including databases and files that are not backed up. It cannot be undone.",
        );

        text(
            label: "Type “{$server->name}” to delete it forever",
            required: true,
            validate: fn (string $answer) => $answer === $server->name ? null : "Type “{$server->name}” exactly.",
        );
    }
}
