<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Contracts\ReportedToUser;
use RuntimeException;

class DatabaseTunnelException extends RuntimeException implements ReportedToUser
{
    public static function noContainer(string $container, string $environmentName): self
    {
        return new self(
            "The server for “{$environmentName}” has no {$container} container. Name the database accessory with guppi db:tunnel <accessory>.",
        );
    }

    public static function inspectFailed(string $container, string $environmentName, string $reason): self
    {
        return new self(trim("Guppi could not look up the {$container} container on the server for “{$environmentName}”. {$reason}"));
    }

    public static function notRunning(string $container): self
    {
        return new self("The {$container} container is not running.");
    }

    public static function noAddress(string $container): self
    {
        return new self("The {$container} container has no address on a Docker network.");
    }

    public static function unsupportedImage(string $container, string $image): self
    {
        return new self("Guppi can open a tunnel to MySQL, MariaDB and PostgreSQL, but {$container} runs {$image}.");
    }

    public static function invalidPort(string $port): self
    {
        return new self("“{$port}” is not a port. Use a number from 1 to 65535.");
    }

    public static function noFreePort(): self
    {
        return new self('Guppi could not find a free port on this machine. Choose one with --port.');
    }

    public static function failed(string $reason): self
    {
        return new self(trim("The tunnel could not open. {$reason}"));
    }

    public static function closed(string $reason): self
    {
        return new self(trim("The tunnel closed. {$reason}"));
    }
}
