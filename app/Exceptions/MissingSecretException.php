<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Contracts\ReportedToUser;
use RuntimeException;

class MissingSecretException extends RuntimeException implements ReportedToUser
{
    public static function named(string $name, string $fileName): self
    {
        return new self(
            "{$name} is not set. Run this in a terminal so Guppi can ask for it, add it to {$fileName} or export it in your shell.",
        );
    }
}
