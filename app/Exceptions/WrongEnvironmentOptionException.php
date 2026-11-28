<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Contracts\ReportedToUser;
use RuntimeException;

class WrongEnvironmentOptionException extends RuntimeException implements ReportedToUser
{
    public static function used(): self
    {
        return new self('Use --environment or -e to choose an environment. The --env option belongs to Laravel Zero.');
    }
}
