<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Contracts\ReportedToUser;
use RuntimeException;

class InvalidDomainException extends RuntimeException implements ReportedToUser
{
    public static function named(string $name): self
    {
        return new self("“{$name}” is not a domain. Give a name such as shop.example.com, without https:// or a path.");
    }
}
