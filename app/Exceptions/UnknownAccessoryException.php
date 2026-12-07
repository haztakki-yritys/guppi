<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Contracts\ReportedToUser;
use Illuminate\Support\Arr;
use RuntimeException;

class UnknownAccessoryException extends RuntimeException implements ReportedToUser
{
    /**
     * @param  list<string>  $knownNames
     */
    public static function named(string $name, string $environmentName, array $knownNames): self
    {
        if ($knownNames === []) {
            return new self("“{$environmentName}” has no accessories in Kamal’s configuration, so there is no “{$name}” to boot.");
        }

        $known = Arr::join(array_map(fn (string $known) => "“{$known}”", $knownNames), ', ', ' and ');

        return new self("“{$environmentName}” has no accessory called “{$name}”. It has {$known}.");
    }
}
