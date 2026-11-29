<?php

declare(strict_types=1);

namespace App\Data;

use Carbon\CarbonImmutable;

readonly class FailedJob
{
    public function __construct(
        public string $id,
        public string $connection,
        public string $job,
        public string $queue,
        public CarbonImmutable $failedAt,
    ) {}

    /**
     * Laravel lists failed jobs as bare rows, and the
     * uuid column is only there for some failed job
     * providers, so the row is read from the end.
     *
     * @param  list<string|int>  $row
     */
    public static function fromListedRow(array $row): self
    {
        $fromEnd = array_reverse($row);

        return new self(
            id: (string) $row[0],
            connection: (string) $fromEnd[3],
            job: (string) $fromEnd[2],
            queue: (string) $fromEnd[1],
            failedAt: CarbonImmutable::parse((string) $fromEnd[0], 'UTC'),
        );
    }
}
