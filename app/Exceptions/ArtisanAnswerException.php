<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Contracts\ReportedToUser;
use Illuminate\Support\Str;
use RuntimeException;

class ArtisanAnswerException extends RuntimeException implements ReportedToUser
{
    public static function from(string $environment, string $command, string $output): self
    {
        $start = Str::limit(trim($output), 200);

        return new self(
            "Artisan’s {$command} on “{$environment}” did not answer with JSON, often because PHP printed a warning first. It began with “{$start}”.",
        );
    }
}
