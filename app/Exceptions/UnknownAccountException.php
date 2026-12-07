<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Contracts\ReportedToUser;
use App\Enums\AccountProvider;
use App\Enums\AccountToken;
use Illuminate\Support\Arr;
use RuntimeException;

class UnknownAccountException extends RuntimeException implements ReportedToUser
{
    /**
     * @param  list<string>  $saved
     */
    public static function named(AccountProvider $provider, string $name, array $saved): self
    {
        $choices = $saved === []
            ? 'None are saved yet.'
            : 'Saved ones are ' . Arr::join(array_map(fn (string $saved) => "“{$saved}”", $saved), ', ', ' and ') . '.';

        return new self("No {$provider->label()} account is called “{$name}”. {$choices}");
    }

    public static function alreadyExists(AccountProvider $provider, string $name): self
    {
        return new self("A {$provider->label()} account called “{$name}” already exists.");
    }

    public static function invalidName(string $name): self
    {
        return new self("“{$name}” cannot be an account name. Use lowercase letters, numbers and dashes.");
    }

    public static function unknownProvider(string $provider): self
    {
        return new self("“{$provider}” is not a provider Guppi knows. Use hetzner or cloudflare.");
    }

    public static function unknownProviderOrAccount(string $name): self
    {
        return new self(
            "“{$name}” is not a provider Guppi knows or a saved account. Use hetzner or cloudflare, or the name of a saved account.",
        );
    }

    /**
     * @param  list<AccountProvider>  $providers
     */
    public static function ambiguous(string $name, array $providers, string $command): self
    {
        $labels = Arr::join(array_map(fn (AccountProvider $provider) => $provider->label(), $providers), ', ', ' and ');

        return new self(
            "{$labels} both have an account called “{$name}”. Name the provider too, such as guppi {$command} {$providers[0]->value} {$name}.",
        );
    }

    public static function tooManyArguments(string $command): self
    {
        return new self("guppi {$command} was given more arguments than it takes.");
    }

    public static function needsTokenInEnvironment(AccountToken $token): self
    {
        return new self(
            "Without a terminal, Guppi reads the {$token->label()} from {$token->value}. Set it, or run this in a terminal.",
        );
    }

    public static function noneSaved(AccountProvider $provider): self
    {
        return new self("No {$provider->label()} accounts are saved yet. Run guppi account:add to save one.");
    }
}
