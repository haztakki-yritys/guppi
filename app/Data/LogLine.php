<?php

declare(strict_types=1);

namespace App\Data;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

readonly class LogLine
{
    public function __construct(
        public ?CarbonImmutable $loggedAt,
        public string $message,
    ) {}

    public static function fromDockerLine(string $line): self
    {
        if (! preg_match('/^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})\S*Z (.*)$/s', $line, $matches)) {
            return new self(null, $line);
        }

        return new self(CarbonImmutable::parse($matches[1], 'UTC'), $matches[2]);
    }

    public function contains(string $search): bool
    {
        return Str::contains($this->message, $search, ignoreCase: true);
    }
}
