<?php

declare(strict_types=1);

namespace App\Enums;

enum AccountToken: string
{
    case Hetzner = 'HCLOUD_TOKEN';
    case Cloudflare = 'CLOUDFLARE_API_TOKEN';
    case CloudflareAccount = 'CLOUDFLARE_ACCOUNT_ID';

    public function provider(): AccountProvider
    {
        return $this === self::Hetzner ? AccountProvider::Hetzner : AccountProvider::Cloudflare;
    }

    public function label(): string
    {
        return match ($this) {
            self::Hetzner => 'Hetzner Cloud API token',
            self::Cloudflare => 'Cloudflare API token',
            self::CloudflareAccount => 'Cloudflare account ID',
        };
    }

    public function hint(): string
    {
        return match ($this) {
            self::Hetzner => 'In the Hetzner Console, open the project for your servers, then Security and API tokens. Give it Read & Write access, and copy it, since Hetzner shows it only once.',
            self::Cloudflare => 'Create one under My Profile and then API Tokens, with Access: Apps and Policies Edit, Cloudflare Tunnel Edit, DNS Edit, Single Redirect Edit, Zone Read and Zone Settings Edit.',
            self::CloudflareAccount => 'It is in the address of the Cloudflare dashboard, after dash.cloudflare.com/.',
        };
    }

    public function isSecret(): bool
    {
        return $this !== self::CloudflareAccount;
    }
}
