<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Contracts\ReportedToUser;
use RuntimeException;

class ConfirmationRequiredException extends RuntimeException implements ReportedToUser
{
    public static function for(string $action, string $environmentName): self
    {
        return new self("“{$environmentName}” is protected. Pass --force to {$action} without a prompt.");
    }

    public static function forEnvironmentChoice(): self
    {
        return new self('Choose an environment with --environment, or set “default” in guppi.yml.');
    }

    public static function forAnswer(string $answer): self
    {
        return new self("Pass {$answer}, or run this in a terminal so Guppi can ask.");
    }

    public static function forReplacing(string $record): self
    {
        return new self("{$record} already exist. Run this in a terminal so Guppi can ask before replacing them.");
    }

    public static function declined(): self
    {
        return new self('Nothing was changed.');
    }

    public static function forDeleting(string $server, ?string $sharingWarning = null): self
    {
        return new self(implode(' ', array_filter([
            "Deleting “{$server}” cannot be undone.",
            $sharingWarning,
            'Pass --force to delete it without a prompt.',
        ])));
    }
}
