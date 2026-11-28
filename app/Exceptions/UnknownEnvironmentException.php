<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Contracts\ReportedToUser;
use Illuminate\Support\Arr;
use RuntimeException;

class UnknownEnvironmentException extends RuntimeException implements ReportedToUser
{
    /**
     * @param  list<string>  $knownNames
     */
    public static function named(string $name, array $knownNames): self
    {
        $known = Arr::join(array_map(fn (string $known) => "“{$known}”", $knownNames), ', ', ' and ');

        return new self("There is no environment called “{$name}”. This project has {$known}.");
    }
}
