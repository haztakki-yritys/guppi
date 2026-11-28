<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Contracts\ReportedToUser;
use RuntimeException;

class InvalidPreviewNameException extends RuntimeException implements ReportedToUser
{
    public static function for(string $name): self
    {
        return new self(
            "“{$name}” cannot be a preview name. Use letters, numbers and dashes, such as a branch name or pr-12.",
        );
    }
}
