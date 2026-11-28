<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Contracts\ReportedToUser;
use RuntimeException;

class NotALaravelAppException extends RuntimeException implements ReportedToUser
{
    public static function named(string $project, string $settingsPath): self
    {
        return new self(
            "“{$project}” is not a Laravel app, so it has no Artisan. If it is one, add a “laravel” section to {$settingsPath}.",
        );
    }
}
