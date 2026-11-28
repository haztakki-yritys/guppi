<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Contracts\ReportedToUser;
use RuntimeException;

class NothingCommittedException extends RuntimeException implements ReportedToUser
{
    public static function in(string $directory): self
    {
        return new self(
            "Kamal labels each release with a git commit, and {$directory} has none yet. Commit your work, then deploy.",
        );
    }
}
