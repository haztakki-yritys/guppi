<?php

declare(strict_types=1);

namespace App\Data;

use App\Enums\ContainerState;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

readonly class Container
{
    public function __construct(
        public string $name,
        public string $role,
        public string $destination,
        public string $version,
        public ?ContainerState $state,
        public string $status,
        public CarbonImmutable $createdAt,
    ) {}

    /**
     * @param  array{name: string, image: string, state: string, status: string, created: string, role: string, destination: string}  $details
     */
    public static function fromDockerDetails(array $details): self
    {
        return new self(
            name: $details['name'],
            role: $details['role'],
            destination: $details['destination'],
            version: Str::afterLast($details['image'], ':'),
            state: ContainerState::tryFrom($details['state']),
            status: $details['status'],
            createdAt: self::parseDockerDate($details['created']),
        );
    }

    public static function dockerFormat(): string
    {
        return
            '{"name":{{json .Names}},"image":{{json .Image}},"state":{{json .State}},'
            . '"status":{{json .Status}},"created":{{json .CreatedAt}},'
            . '"role":{{json (.Label "role")}},"destination":{{json (.Label "destination")}}}';
    }

    public function isRunning(): bool
    {
        return $this->state === ContainerState::Running;
    }

    public function isHealthy(): bool
    {
        return $this->isRunning() && ! str_contains($this->status, '(unhealthy)');
    }

    public function shortVersion(): string
    {
        return Str::limit($this->version, 12, '');
    }

    private static function parseDockerDate(string $created): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('Y-m-d H:i:s O', Str::beforeLast($created, ' '));
    }
}
