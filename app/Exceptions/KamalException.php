<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Contracts\ReportedToUser;
use RuntimeException;

class KamalException extends RuntimeException implements ReportedToUser
{
    public static function whileReadingConfiguration(string $environmentName, string $errorOutput): self
    {
        $reason = trim($errorOutput) ?: 'Kamal gave no reason.';

        return new self("Kamal could not read the configuration for “{$environmentName}”. {$reason}");
    }

    public static function hostKeyNotChecked(string $host, string $knownHosts, string $reason): self
    {
        return new self(
            "Guppi could not reach {$host} to check its host key, so it stopped before Kamal could trust whatever key it sees. If the host key is the problem, run guppi status on your own machine and commit {$knownHosts}. {$reason}",
        );
    }

    public static function deployFileUnreadable(string $reason): self
    {
        return new self(
            "Guppi could not read config/deploy.yml, so it made no destination file, because one made without it would share production’s volumes and database. {$reason}",
        );
    }
}
