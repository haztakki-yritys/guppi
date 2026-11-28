<?php

declare(strict_types=1);

namespace App\Data;

readonly class Zone
{
    public function __construct(
        public string $id,
        public string $name,
    ) {}
}
