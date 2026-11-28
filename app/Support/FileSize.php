<?php

declare(strict_types=1);

namespace App\Support;

class FileSize
{
    public static function forHumans(int $bytes): string
    {
        $megabytes = ($bytes / 1024) / 1024;

        if ($megabytes < 1) {
            return max(1, (int) round($bytes / 1024)) . ' KB';
        }

        if ($megabytes >= 1024) {
            return round($megabytes / 1024, 1) . ' GB';
        }

        return round($megabytes, 1) . ' MB';
    }
}
