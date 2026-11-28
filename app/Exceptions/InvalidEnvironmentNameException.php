<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Contracts\ReportedToUser;
use InvalidArgumentException;

class InvalidEnvironmentNameException extends InvalidArgumentException implements ReportedToUser
{
    public static function because(string $problem): self
    {
        return new self($problem);
    }
}
