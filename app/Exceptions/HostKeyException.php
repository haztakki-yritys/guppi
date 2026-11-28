<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Contracts\ReportedToUser;
use RuntimeException;

class HostKeyException extends RuntimeException implements ReportedToUser
{
    public static function withSshKeygen(): self
    {
        return new self('ssh-keygen could not make a host key for the new server. Check that OpenSSH is installed.');
    }
}
