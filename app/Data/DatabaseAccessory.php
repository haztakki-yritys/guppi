<?php

declare(strict_types=1);

namespace App\Data;

use App\Enums\DatabaseEngine;
use App\Services\SshService;

readonly class DatabaseAccessory
{
    public function __construct(
        public DatabaseEngine $engine,
        public SshService $server,
        public string $address,
        public ?string $database,
        public string $user,
        public string $passwordVariable,
        public ?string $passwordSecret,
        public ?string $secretsFile,
    ) {}
}
