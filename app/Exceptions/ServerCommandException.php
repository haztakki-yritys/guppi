<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Contracts\ReportedToUser;
use Illuminate\Support\Str;
use RuntimeException;

class ServerCommandException extends RuntimeException implements ReportedToUser
{
    /**
     * @param  list<string>  $command
     */
    public static function on(string $host, array $command, int $exitCode, string $errorOutput): self
    {
        $shownCommand = Str::limit(implode(' ', $command), 100);

        $reason = trim($errorOutput) ?: 'It printed no reason.';

        return new self("“{$shownCommand}” failed on {$host} with exit code {$exitCode}. {$reason}");
    }
}
