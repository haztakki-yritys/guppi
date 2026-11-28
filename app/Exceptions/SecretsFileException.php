<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Contracts\ReportedToUser;
use RuntimeException;

class SecretsFileException extends RuntimeException implements ReportedToUser
{
    public static function at(string $path): self
    {
        return new self("{$path} has a line Guppi cannot read. Put any value with spaces in double quotes.");
    }

    public static function isALink(string $path): self
    {
        return new self("{$path} is a link to another file, so Guppi will not write secrets into it.");
    }

    public static function unwritable(string $path): self
    {
        return new self("Guppi could not save {$path}. Check that you can write to it.");
    }
}
