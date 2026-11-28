<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Contracts\ReportedToUser;
use RuntimeException;

class NoRunningContainerException extends RuntimeException implements ReportedToUser
{
    public static function forRole(string $role, string $environmentName): self
    {
        return new self("No {$role} container is running in “{$environmentName}”.");
    }
}
