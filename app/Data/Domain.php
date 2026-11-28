<?php

declare(strict_types=1);

namespace App\Data;

readonly class Domain
{
    public function __construct(
        public string $name,
        public Zone $zone,
    ) {}

    public function isApex(): bool
    {
        return $this->name === $this->zone->name;
    }

    /**
     * Cloudflare's free edge certificate covers the zone and one level below
     * it, such as shop.example.com, but not a.shop.example.com, so deeper
     * names can't go through the proxy without a paid certificate.
     */
    public function isCoveredByCloudflaresCertificate(): bool
    {
        return substr_count($this->name, '.') <= (substr_count($this->zone->name, '.') + 1);
    }

    public function companion(): ?string
    {
        if ($this->isApex()) {
            return "www.{$this->name}";
        }

        return $this->name === "www.{$this->zone->name}" ? $this->zone->name : null;
    }
}
