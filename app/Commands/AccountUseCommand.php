<?php

declare(strict_types=1);

namespace App\Commands;

use App\Attributes\NeedsProject;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

use function Laravel\Prompts\info;

#[NeedsProject]
#[Signature('account:use {provider? : hetzner or cloudflare, or leave it out to find the account by name} {name? : The saved account this project should use}')]
#[Description('Choose which saved account this project uses.')]
class AccountUseCommand extends AccountCommand
{
    public function handle(): int
    {
        $this->project();

        $provider = $this->chosenProvider('name');

        $name = $this->savedAccount($provider, 'name', "Which {$provider->label()} account should this project use?");

        $this->useAccountHere($provider, $name);

        info("This project uses the “{$name}” {$provider->label()} account.");

        return self::SUCCESS;
    }
}
