<?php

declare(strict_types=1);

namespace App\Commands;

use App\Enums\AccountProvider;
use App\Exceptions\ConfirmationRequiredException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\info;
use function Laravel\Prompts\note;
use function Laravel\Prompts\warning;

#[Signature('account:forget {provider? : hetzner or cloudflare, or leave it out to find the account by name} {name? : The saved account to forget} {--force : Forget it without asking}')]
#[Description('Forget an account, deleting its tokens from this machine.')]
class AccountForgetCommand extends AccountCommand
{
    public function handle(): int
    {
        $provider = $this->chosenProvider('name');

        $name = $this->savedAccount($provider, 'name', "Which {$provider->label()} account should be forgotten?");

        $this->warnWhenUsedHere($provider, $name);

        $this->ensureForgettingIsConfirmed($provider, $name);

        $this->accounts()->forget($provider, $name);

        info("Forgot the “{$name}” {$provider->label()} account on this machine.");

        note("Its tokens still work until you delete them in {$provider->label()}.");

        return self::SUCCESS;
    }

    private function warnWhenUsedHere(AccountProvider $provider, string $name): void
    {
        if ($this->accountUsedHere($provider) === $name) {
            warning(
                'This project uses it, so the next command that needs it asks for its tokens again. Run guppi account:use to choose another.',
            );
        }
    }

    private function ensureForgettingIsConfirmed(AccountProvider $provider, string $name): void
    {
        if ($this->option('force')) {
            return;
        }

        $this->ensureCanAsk('--force');

        if (! confirm("Forget the “{$name}” {$provider->label()} account?", default: false)) {
            throw ConfirmationRequiredException::declined();
        }
    }
}
