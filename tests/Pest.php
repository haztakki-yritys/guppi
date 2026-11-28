<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Tests\TestCase;

uses(TestCase::class)
    ->beforeEach(fn () => CarbonImmutable::setTestNow('2026-11-27 14:00:00 UTC'))
    ->in('Feature', 'Unit');
