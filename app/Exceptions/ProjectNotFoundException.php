<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Contracts\ReportedToUser;
use RuntimeException;

class ProjectNotFoundException extends RuntimeException implements ReportedToUser
{
    public static function above(string $directory, string $fileName): self
    {
        return new self(
            "No {$fileName} was found in {$directory} or any folder above it. Run guppi init to set one up.",
        );
    }
}
