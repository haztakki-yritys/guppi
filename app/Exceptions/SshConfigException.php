<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Contracts\ReportedToUser;
use RuntimeException;

class SshConfigException extends RuntimeException implements ReportedToUser
{
    public static function aliasTaken(string $alias, string $path): self
    {
        return new self("{$path} already has a Host “{$alias}” that Guppi didn’t add. Choose another alias.");
    }

    public static function unwritable(string $path): self
    {
        return new self("Guppi could not save {$path}. Check that you can write to it.");
    }

    public static function invalidAlias(string $alias): self
    {
        return new self("“{$alias}” cannot be an SSH alias. Use letters, numbers, dots, dashes and underscores.");
    }

    public static function multiLineValue(string $setting): self
    {
        return new self("{$setting} must fit on one line in ~/.ssh/config.");
    }
}
