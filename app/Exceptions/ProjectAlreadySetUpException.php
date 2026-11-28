<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Contracts\ReportedToUser;
use RuntimeException;

class ProjectAlreadySetUpException extends RuntimeException implements ReportedToUser
{
    public static function in(string $directory): self
    {
        return new self("{$directory} already has a guppi.yml.");
    }
}
