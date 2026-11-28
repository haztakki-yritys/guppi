<?php

declare(strict_types=1);

namespace App\Data;

use App\Enums\BackupContent;
use App\Support\FileSize;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

readonly class StoredBackup
{
    public function __construct(
        public string $key,
        public int $sizeInBytes,
        public CarbonImmutable $storedAt,
        public ?string $versionId = null,
    ) {}

    public function keptAs(): string
    {
        return Str::before($this->key, '/');
    }

    public function holds(BackupContent $content): bool
    {
        return Str::between($this->key, '/', '/') === $content->value;
    }

    public function fileName(): string
    {
        return Str::afterLast($this->key, '/');
    }

    public function isDatabase(): bool
    {
        return $this->holds(BackupContent::Database);
    }

    /**
     * The server's key can add files, so anything that isn't named the way the backup
     * script names its files is ignored, and never offered as a backup to restore.
     */
    public function hasBackupName(): bool
    {
        return
            preg_match(
                '#^(hourly|daily|monthly)/(database|files)/[A-Za-z0-9._-]+-\2-\d{8}T\d{6}Z\.(sql|tar)\.zst\.age$#',
                $this->key,
            ) === 1;
    }

    public function sizeForHumans(): string
    {
        return FileSize::forHumans($this->sizeInBytes);
    }
}
