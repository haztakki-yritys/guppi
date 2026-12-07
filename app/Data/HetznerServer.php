<?php

declare(strict_types=1);

namespace App\Data;

use App\Enums\Architecture;
use App\Enums\ServerStatus;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

readonly class HetznerServer
{
    private const string PROJECT_LABEL_PREFIX = 'guppi-project.';

    /**
     * @param  array<string, string>  $labels
     */
    public function __construct(
        public int $id,
        public string $name,
        public ServerStatus $status,
        public ?string $ipv4,
        public ?string $ipv6,
        public Architecture $architecture = Architecture::X86,
        public bool $isManagedByGuppi = false,
        public array $labels = [],
    ) {}

    /**
     * Hetzner allows label keys of up to 63 characters.
     */
    public static function projectLabel(string $project): string
    {
        return rtrim(substr(self::PROJECT_LABEL_PREFIX . Str::slug($project), 0, 63), '-.');
    }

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
            labels: $details['labels'] ?? [],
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

    public function isOff(): bool
    {
        return $this->status === ServerStatus::Off;
    }

    public function isLabelledFor(string $project): bool
    {
        return array_key_exists(self::projectLabel($project), $this->labels);
    }

    /**
     * Each project that creates or adopts the server labels it, so
     * the others can be named before anything changes for them all.
     *
     * @return list<string>
     */
    public function projectsOtherThan(string $project): array
    {
        return Collection::make(array_keys($this->labels))
            ->map(fn (int|string $label) => (string) $label)
            ->filter(fn (string $label) => str_starts_with($label, self::PROJECT_LABEL_PREFIX))
            ->reject(fn (string $label) => $label === self::projectLabel($project))
            ->map(fn (string $label) => substr($label, strlen(self::PROJECT_LABEL_PREFIX)))
            ->values()
            ->all();
    }
}
