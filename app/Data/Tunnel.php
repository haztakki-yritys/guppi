<?php

declare(strict_types=1);

namespace App\Data;

readonly class Tunnel
{
    public function __construct(
        public string $id,
        public string $name,
        public bool $deleted = false,
    ) {}

    /**
     * @param  array<string, mixed>  $details
     */
    public static function fromApi(array $details): self
    {
        return new self($details['id'], $details['name'], ($details['deleted_at'] ?? null) !== null);
    }

    /**
     * The token cloudflared runs with is base64 encoded JSON,
     * which holds the tunnel's ID under “t”.
     */
    public static function idFromToken(string $token): ?string
    {
        $details = json_decode((string) base64_decode($token, strict: true), true);

        return is_array($details) && is_string($details['t'] ?? null) ? $details['t'] : null;
    }

    public static function nameFor(string $host): string
    {
        return 'guppi-' . trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($host)), '-');
    }

    public function address(): string
    {
        return "{$this->id}.cfargotunnel.com";
    }
}
