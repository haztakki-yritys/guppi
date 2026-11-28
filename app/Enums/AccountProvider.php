<?php

declare(strict_types=1);

namespace App\Enums;

enum AccountProvider: string
{
    case Hetzner = 'hetzner';
    case Cloudflare = 'cloudflare';

    public function label(): string
    {
        return match ($this) {
            self::Hetzner => 'Hetzner',
            self::Cloudflare => 'Cloudflare',
        };
    }

    /**
     * @return list<AccountToken>
     */
    public function tokens(): array
    {
        return array_values(array_filter(
            AccountToken::cases(),
            fn (AccountToken $token) => $token->provider() === $this,
        ));
    }
}
