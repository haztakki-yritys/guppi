<?php

declare(strict_types=1);

namespace App\Data;

use App\Enums\Architecture;
use Illuminate\Support\Collection;

readonly class ServerType
{
    public function __construct(
        public string $name,
        public int $cores,
        public string $cpuType,
        public float $memoryInGigabytes,
        public int $diskInGigabytes,
        public Architecture $architecture,
        public ?float $monthlyPrice,
        private bool $deprecated,
    ) {}

    /**
     * Hetzner only lists a price for the locations a type can be ordered in.
     *
     * @param  array<string, mixed>  $details
     */
    public static function fromApi(array $details, string $location): self
    {
        $price = Collection::make($details['prices'] ?? [])->firstWhere('location', $location);

        return new self(
            name: $details['name'],
            cores: (int) $details['cores'],
            cpuType: $details['cpu_type'] ?? 'shared',
            memoryInGigabytes: (float) $details['memory'],
            diskInGigabytes: (int) $details['disk'],
            architecture: Architecture::tryFrom($details['architecture'] ?? '') ?? Architecture::X86,
            monthlyPrice: $price === null ? null : (float) $price['price_monthly']['gross'],
            deprecated: self::isDeprecatedIn($details, $location),
        );
    }

    public function canBeOrdered(): bool
    {
        return ! $this->deprecated && $this->monthlyPrice !== null;
    }

    public function description(): string
    {
        $memory = rtrim(rtrim(number_format($this->memoryInGigabytes, 1), '0'), '.');

        $price = number_format((float) $this->monthlyPrice, 2);

        return "{$this->name} · {$this->cores} {$this->cpuType} vCPU, {$memory} GB memory, {$this->diskInGigabytes} GB disk, {$this->architecture->value} · €{$price} a month";
    }

    /**
     * Hetzner now retires types one location at a
     * time, and lists that under each location.
     *
     * @param  array<string, mixed>  $details
     */
    private static function isDeprecatedIn(array $details, string $location): bool
    {
        if (($details['deprecated'] ?? false) === true || ($details['deprecation'] ?? null) !== null) {
            return true;
        }

        $locations = Collection::make($details['locations'] ?? []);

        if ($locations->isEmpty()) {
            return false;
        }

        $here = $locations->firstWhere('name', $location);

        return $here === null || ($here['deprecation'] ?? null) !== null;
    }
}
