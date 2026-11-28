<?php

declare(strict_types=1);

namespace App\Enums;

use App\Settings\BackupSettings;

enum BackupContent: string
{
    case Database = 'database';
    case Files = 'files';

    /**
     * The database always comes first, so it is what a
     * command uses when it can't ask.
     *
     * @return non-empty-list<self>
     */
    public static function setUpIn(BackupSettings $settings): array
    {
        return array_values(array_filter(
            self::cases(),
            fn (self $content) => $content !== self::Files || $settings->volumes !== [],
        ));
    }

    public function schedule(BackupSettings $settings): string
    {
        return match ($this) {
            self::Database => $settings->databaseSchedule,
            self::Files => $settings->filesSchedule,
        };
    }

    public function serviceName(): string
    {
        return "guppi-backup-{$this->value}.service";
    }

    public function timerName(): string
    {
        return "guppi-backup-{$this->value}.timer";
    }

    public function serviceFile(): string
    {
        return "/etc/systemd/system/{$this->serviceName()}";
    }

    public function timerFile(): string
    {
        return "/etc/systemd/system/{$this->timerName()}";
    }

    public function statusFile(): string
    {
        return "/var/lib/guppi/backup-{$this->value}.json";
    }

    public function label(): string
    {
        return match ($this) {
            self::Database => 'The database',
            self::Files => 'The files in its volumes',
        };
    }
}
