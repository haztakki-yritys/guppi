<?php

declare(strict_types=1);

namespace App\Data;

use App\Enums\ContainerState;
use Carbon\CarbonImmutable;

readonly class RunningPreview
{
    /**
     * @param  list<string>  $states
     */
    public function __construct(
        public string $name,
        public array $states,
        public CarbonImmutable $deployedAt,
    ) {}

    public function isRunning(): bool
    {
        return in_array(ContainerState::Running->value, $this->states, true);
    }
}
