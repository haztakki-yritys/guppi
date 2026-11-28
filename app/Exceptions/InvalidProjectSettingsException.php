<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Contracts\ReportedToUser;
use RuntimeException;

class InvalidProjectSettingsException extends RuntimeException implements ReportedToUser
{
    public static function withoutEnvironments(string $path): self
    {
        return new self("{$path} must list at least one environment under “environments”.");
    }

    public static function unknownDefault(string $path, string $name): self
    {
        return new self("{$path} sets “default” to “{$name}”, which is not one of its environments.");
    }

    public static function missing(string $path, string $key): self
    {
        return new self("{$path} needs “{$key}” for this command.");
    }

    public static function invalid(string $key, string $expected): self
    {
        return new self("“{$key}” must be {$expected}.");
    }

    public static function unreadable(string $path, string $reason): self
    {
        return new self("{$path} is not valid YAML. {$reason}");
    }

    public static function unwritable(string $path): self
    {
        return new self("Guppi could not save {$path}. Check that you can write to it.");
    }
}
