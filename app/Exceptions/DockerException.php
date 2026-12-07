<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Contracts\ReportedToUser;
use RuntimeException;

class DockerException extends RuntimeException implements ReportedToUser
{
    public static function notRunning(string $startHint): self
    {
        return new self("Docker is not running on this machine, and Kamal needs it to build the image. {$startHint}.");
    }

    public static function notInstalled(): self
    {
        return new self('Docker is not installed on this machine, and Kamal needs it to build the image. Install it, then try again.');
    }
}
