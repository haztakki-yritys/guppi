<?php

declare(strict_types=1);

namespace App\Data;

use App\Enums\BackupContent;
use App\Enums\BackupResult;
use Carbon\CarbonImmutable;
use Illuminate\Support\Fluent;

readonly class BackupStatus
{
    /**
     * @param  list<string>  $failedDestinations
     */
    public function __construct(
        public BackupContent $content,
        public BackupResult $result,
        public CarbonImmutable $finishedAt,
        public ?string $file,
        public int $sizeInBytes,
        public array $failedDestinations,
        public ?CarbonImmutable $startedAt = null,
    ) {}

    /**
     * The server writes this file, so anything missing or unexpected
     * is read as a failed backup rather than one that looks fine.
     *
     * @param  Fluent<string, mixed>  $details
     */
    public static function fromStatusFile(BackupContent $content, Fluent $details): self
    {
        return new self(
            content: $content,
            result: $details->enum('result', BackupResult::class) ?? BackupResult::Failed,
            finishedAt: CarbonImmutable::instance(
                $details->date('finished_at') ?? CarbonImmutable::createFromTimestamp(0),
            ),
            file: $details->string('file')->toString() ?: null,
            sizeInBytes: $details->integer('size'),
            failedDestinations: array_values(array_map(strval(...), $details->array('failed_destinations'))),
            startedAt: $details->date('started_at')?->toImmutable(),
        );
    }

    public function succeeded(): bool
    {
        return $this->result === BackupResult::Succeeded;
    }
}
