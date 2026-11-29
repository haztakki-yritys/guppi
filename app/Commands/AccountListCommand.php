<?php

declare(strict_types=1);

namespace App\Commands;

use App\Enums\AccountProvider;
use App\Enums\AccountToken;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

use function Laravel\Prompts\info;
use function Laravel\Prompts\table;

#[Signature('account:list')]
#[Description('List the Hetzner and Cloudflare accounts saved on this machine.')]
class AccountListCommand extends AccountCommand
{
    public function handle(): int
    {
        $rows = array_merge(...array_map($this->rowsFor(...), AccountProvider::cases()));

        if ($rows === []) {
            info('No accounts are saved on this machine yet. Run guppi account:add to save one.');

            return self::SUCCESS;
        }

        table(['Provider', 'Account', 'Tokens', 'This project'], $rows);

        return self::SUCCESS;
    }

    /**
     * @return list<list<string>>
     */
    private function rowsFor(AccountProvider $provider): array
    {
        $usedHere = $this->accountUsedHere($provider);

        return array_map(fn (string $name) => [
            $provider->label(),
            $name,
            implode("\n", array_map(fn (AccountToken $token) => $this->describeToken(
                $token,
                $name,
            ), $provider->tokens())),
            $name === $usedHere ? 'Uses it' : '',
        ], $this->accounts()->names($provider));
    }

    private function describeToken(AccountToken $token, string $account): string
    {
        $value = $this->accounts()->file($token->provider(), $account)->find($token->value);

        return match (true) {
            $value === null => "{$token->label()} missing",
            ! $token->isSecret() => "{$token->label()} {$value}",
            strlen($value) >= $this->shortestTokenToHint() => "{$token->label()} ending " . substr($value, -4),
            default => "{$token->label()} saved",
        };
    }

    /**
     * Showing four characters of a short token would give away
     * too much of it, so those only say it is saved.
     */
    private function shortestTokenToHint(): int
    {
        return 20;
    }
}
