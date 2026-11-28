<?php

declare(strict_types=1);

namespace App\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

use function Laravel\Prompts\info;
use function Laravel\Prompts\note;

#[Signature('account:add {provider? : hetzner or cloudflare} {name? : A name for the account, such as the company it belongs to}')]
#[Description('Save a Hetzner or Cloudflare account’s tokens on this machine.')]
class AccountAddCommand extends AccountCommand
{
    public function handle(): int
    {
        $provider = $this->chosenProvider();

        $name = $this->newAccountName($provider, 'name', "Name this {$provider->label()} account");

        $this->saveTokens($provider->tokens(), $name);

        info("Saved the “{$name}” {$provider->label()} account on this machine.");

        note("Run guppi account:use {$provider->value} {$name} in a project to use it there.");

        return self::SUCCESS;
    }
}
