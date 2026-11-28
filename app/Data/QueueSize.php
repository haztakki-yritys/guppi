<?php

declare(strict_types=1);

namespace App\Data;

use Carbon\CarbonImmutable;

readonly class QueueSize
{
    public function __construct(
        public string $queue,
        public int $pending,
        public int $delayed,
        public int $reserved,
        public ?CarbonImmutable $oldestPendingAt,
    ) {}

    /**
     * @param  array{queue: string, size: int, pending?: int|null, delayed?: int|null, reserved?: int|null, oldest_pending?: int|null}  $details
     */
    public static function fromMonitorDetails(array $details): self
    {
        $oldestPending = $details['oldest_pending'] ?? null;

        return new self(
            queue: $details['queue'],
            pending: $details['pending'] ?? $details['size'],
            delayed: $details['delayed'] ?? 0,
            reserved: $details['reserved'] ?? 0,
            oldestPendingAt: $oldestPending ? CarbonImmutable::createFromTimestamp($oldestPending) : null,
        );
    }
}
