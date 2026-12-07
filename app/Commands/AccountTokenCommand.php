<?php

declare(strict_types=1);

namespace App\Commands;

use App\Enums\AccountProvider;
use App\Enums\AccountToken;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

use function Laravel\Prompts\info;
use function Laravel\Prompts\multiselect;

#[Signature('account:token {provider? : hetzner or cloudflare, or leave it out to find the account by name} {name? : The saved account whose tokens to replace}')]
#[Description('Replace the tokens saved for an account.')]
class AccountTokenCommand extends AccountCommand
{
    public function handle(): int
    {
        $provider = $this->chosenProvider('name');

        $name = $this->savedAccount($provider, 'name', "Which {$provider->label()} account?");

        $this->saveTokens($this->tokensToReplace($provider), $name);

        info("Saved the new tokens in the “{$name}” {$provider->label()} account.");

        return self::SUCCESS;
    }

    /**
     * @return list<AccountToken>
     */
    private function tokensToReplace(AccountProvider $provider): array
    {
        $tokens = $provider->tokens();

        if (count($tokens) === 1) {
            return $tokens;
        }

        if (! $this->input->isInteractive()) {
            return array_values(array_filter($tokens, fn (AccountToken $token) => getenv($token->value) !== false));
        }

        $chosen = multiselect(
            'Which ones should be replaced?',
            array_combine(
                array_map(fn (AccountToken $token) => $token->value, $tokens),
                array_map(fn (AccountToken $token) => $token->label(), $tokens),
            ),
            default: array_map(fn (AccountToken $token) => $token->value, $tokens),
            required: true,
        );

        return array_map(fn (string $value) => AccountToken::from($value), array_values($chosen));
    }
}
