<?php

declare(strict_types=1);

namespace App\Data;

use App\Enums\DnsRecordType;

readonly class DnsRecord
{
    public function __construct(
        public string $id,
        public string $type,
        public string $name,
        public string $content,
        public bool $proxied,
        public ?string $zoneId = null,
    ) {}

    /**
     * @param  array<string, mixed>  $details
     */
    public static function fromApi(array $details): self
    {
        return new self(
            id: $details['id'],
            type: $details['type'],
            name: $details['name'],
            content: $details['content'],
            proxied: (bool) ($details['proxied'] ?? false),
            zoneId: $details['zone_id'] ?? null,
        );
    }

    public function label(): string
    {
        return "{$this->name} ({$this->type} {$this->content})";
    }

    public function pointsAt(string $address): bool
    {
        if (filter_var($this->content, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        return inet_pton($this->content) === inet_pton($address);
    }

    public function is(DnsRecordType $type): bool
    {
        return $this->type === $type->value;
    }

    public function isAddressRecord(): bool
    {
        return DnsRecordType::tryFrom($this->type) !== null;
    }
}
