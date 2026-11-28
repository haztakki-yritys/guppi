<?php

declare(strict_types=1);

namespace App\Enums;

enum SslMode: string
{
    case Off = 'off';
    case Flexible = 'flexible';
    case Full = 'full';
    case Strict = 'strict';
    case OriginPull = 'origin_pull';

    /**
     * Kamal's proxy redirects plain HTTP to HTTPS, so a mode
     * that reaches the server over HTTP loops forever.
     */
    public function usesHttpsToTheServer(): bool
    {
        return in_array($this, [self::Full, self::Strict, self::OriginPull], true);
    }

    public function label(): string
    {
        return match ($this) {
            self::Off => 'Off',
            self::Flexible => 'Flexible',
            self::Full => 'Full',
            self::Strict, self::OriginPull => 'Full strict',
        };
    }
}
