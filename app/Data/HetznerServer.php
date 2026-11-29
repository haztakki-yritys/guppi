<?php

declare(strict_types=1);

namespace App\Data;

use App\Enums\Architecture;
use App\Enums\ServerStatus;

readonly class HetznerServer
{
    public function __construct(
        public int $id,
        public string $name,
        public ServerStatus $status,
        public ?string $ipv4,
        public ?string $ipv6,
        public Architecture $architecture = Architecture::X86,
        public bool $isManagedByGuppi = false,
    ) {}

    /**
     * @param  array<string, mixed>  $details
     */
    public static function fromApi(array $details): self
    {
        return new self(
            id: $details['id'],
            name: $details['name'],
            status: ServerStatus::tryFrom($details['status'] ?? '') ?? ServerStatus::Unknown,
            ipv4: $details['public_net']['ipv4']['ip'] ?? null,
            ipv6: $details['public_net']['ipv6']['ip'] ?? null,
            architecture: Architecture::tryFrom($details['server_type']['architecture'] ?? '') ?? Architecture::X86,
            isManagedByGuppi: ($details['labels']['managed-by'] ?? null) === 'guppi',
        );
    }

    /**
     * Hetzner gives each server a /64 network,
     * and the server itself answers on
     * the first address in it.
     */
    public function ipv6Address(): ?string
    {
        if ($this->ipv6 === null) {
            return null;
        }

        $network = strstr($this->ipv6, '/', before_needle: true) ?: $this->ipv6;

        return str_ends_with($network, '::') ? "{$network}1" : $network;
    }

    public function dockerArchitecture(): string
    {
        return $this->architecture->dockerPlatform();
    }

    public function isRunning(): bool
    {
        return $this->status === ServerStatus::Running;
    }
}
