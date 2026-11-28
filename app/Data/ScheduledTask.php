<?php

declare(strict_types=1);

namespace App\Data;

use Carbon\CarbonImmutable;

readonly class ScheduledTask
{
    public function __construct(
        public string $command,
        public ?string $description,
        public string $expression,
        public CarbonImmutable $nextDueAt,
    ) {}

    /**
     * @param  array{command: string, description?: string|null, expression: string, next_due_date: string}  $details
     */
    public static function fromScheduleDetails(array $details): self
    {
        return new self(
            command: $details['command'],
            description: $details['description'] ?? null,
            expression: $details['expression'],
            nextDueAt: CarbonImmutable::parse($details['next_due_date']),
        );
    }

    public function name(): string
    {
        return $this->description ?: $this->command;
    }
}
