<?php

declare(strict_types=1);

namespace App\Data;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

readonly class ServerTimer
{
    public function __construct(
        public string $unit,
        public ?CarbonImmutable $nextRunAt,
        public ?CarbonImmutable $lastRunAt,
    ) {}

    /**
     * @param  array{unit: string, next?: int|null, last?: int|null}  $details
     */
    public static function fromSystemd(array $details): self
    {
        return new self(
            unit: $details['unit'],
            nextRunAt: self::fromMicroseconds($details['next'] ?? null),
            lastRunAt: self::fromMicroseconds($details['last'] ?? null),
        );
    }

    public function name(): string
    {
        return Str::of($this->unit)
            ->before('.timer')
            ->after('guppi-')
            ->replace('-', ' ')
            ->ucfirst()
            ->toString();
    }

    private static function fromMicroseconds(?int $microseconds): ?CarbonImmutable
    {
        if ($microseconds === null || $microseconds === 0) {
            return null;
        }

        return CarbonImmutable::createFromTimestampUTC(intdiv($microseconds, 1_000_000));
    }
}
