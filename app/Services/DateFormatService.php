<?php

declare(strict_types=1);

namespace App\Services;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

readonly class DateFormatService
{
    public function __construct(
        private string $timezone,
    ) {}

    public static function fallbackTimezone(): string
    {
        return 'UTC';
    }

    public function relative(CarbonInterface $moment): string
    {
        return $moment->diffForHumans();
    }

    public function exact(CarbonInterface $moment): string
    {
        $local = $this->inDisplayTimezone($moment);

        $format = $local->year === CarbonImmutable::now($this->timezone)->year
            ? $this->exactFormat()
            : $this->exactFormatWithYear();

        return $local->format($format);
    }

    public function relativeWithExact(CarbonInterface $moment): string
    {
        return "{$this->relative($moment)} ({$this->exact($moment)})";
    }

    public function clock(CarbonInterface $moment): string
    {
        return $this->inDisplayTimezone($moment)->format($this->clockFormat());
    }

    private function inDisplayTimezone(CarbonInterface $moment): CarbonImmutable
    {
        return CarbonImmutable::instance($moment)->setTimezone($this->timezone);
    }

    private function exactFormat(): string
    {
        return 'j M, H:i';
    }

    private function exactFormatWithYear(): string
    {
        return 'j M Y, H:i';
    }

    private function clockFormat(): string
    {
        return 'j M H:i:s';
    }
}
