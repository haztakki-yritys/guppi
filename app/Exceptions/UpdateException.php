<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Contracts\ReportedToUser;
use RuntimeException;

class UpdateException extends RuntimeException implements ReportedToUser
{
    public static function notARelease(): self
    {
        return new self('This Guppi is neither a release nor a git checkout, so it cannot update itself.');
    }

    public static function stepFailed(string $step, string $reason): self
    {
        return new self("The update stopped because {$step} failed. {$reason}");
    }

    public static function checksumMismatch(): self
    {
        return new self('The downloaded release does not match its checksum, so Guppi kept the one you have.');
    }

    public static function cannotReplace(string $path): self
    {
        return new self("Guppi could not replace {$path}. Check that you may write to its folder.");
    }
}
