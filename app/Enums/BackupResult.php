<?php

declare(strict_types=1);

namespace App\Enums;

enum BackupResult: string
{
    case Succeeded = 'succeeded';
    case Partial = 'partial';
    case Failed = 'failed';
}
