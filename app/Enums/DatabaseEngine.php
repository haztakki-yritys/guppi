<?php

declare(strict_types=1);

namespace App\Enums;

enum DatabaseEngine
{
    case MySql;
    case PostgreSql;

    public static function fromImage(string $image): ?self
    {
        $name = strtolower(basename(explode('@', $image)[0]));

        return match (true) {
            str_contains($name, 'mariadb'), str_contains($name, 'mysql') => self::MySql,
            str_contains($name, 'postgis'), str_contains($name, 'postgres') => self::PostgreSql,
            default => null,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::MySql => 'MySQL',
            self::PostgreSql => 'PostgreSQL',
        };
    }

    public function port(): int
    {
        return match ($this) {
            self::MySql => 3306,
            self::PostgreSql => 5432,
        };
    }
}
