<?php

declare(strict_types=1);

namespace App\Commands;

use App\Enums\AccountProvider;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

use function Laravel\Prompts\info;
use function Laravel\Prompts\note;

#[Signature('account:rename {provider? : hetzner or cloudflare, or leave it out to find the account by name} {from? : The account’s current name} {to? : Its new name}')]
#[Description('Rename an account saved on this machine.')]
class AccountRenameCommand extends AccountCommand
{
    public function handle(): int
    {
        $provider = $this->chosenProvider('from');

        $from = $this->savedAccount($provider, 'from', "Which {$provider->label()} account should be renamed?");

        $to = $this->newAccountName($provider, 'to', 'New name');

        $this->accounts()->rename($provider, $from, $to);

        info("Renamed the “{$from}” {$provider->label()} account to “{$to}”.");

        $this->followRenameInThisProject($provider, $from, $to);

        note("Other projects that used “{$from}” need guppi account:use {$provider->value} {$to}.");

        return self::SUCCESS;
    }

    private function followRenameInThisProject(AccountProvider $provider, string $from, string $to): void
    {
        if ($this->currentProject()?->accountName($provider) !== $from) {
            return;
        }

        $this->useAccountHere($provider, $to);

        info('Updated guppi.yml to match.');
    }
}
