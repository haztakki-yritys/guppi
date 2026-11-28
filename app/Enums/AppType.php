<?php

declare(strict_types=1);

namespace App\Enums;

enum AppType
{
    case Laravel;
    case StaticSite;
    case Other;

    public static function in(string $root): self
    {
        return match (true) {
            is_file("{$root}/artisan") => self::Laravel,
            is_file("{$root}/index.html") => self::StaticSite,
            default => self::Other,
        };
    }

    public function healthCheckPath(): string
    {
        return $this === self::Laravel ? '/up' : '/';
    }
}
