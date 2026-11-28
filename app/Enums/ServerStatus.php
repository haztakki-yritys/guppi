<?php

declare(strict_types=1);

namespace App\Enums;

enum ServerStatus: string
{
    case Initializing = 'initializing';
    case Starting = 'starting';
    case Running = 'running';
    case Stopping = 'stopping';
    case Off = 'off';
    case Deleting = 'deleting';
    case Migrating = 'migrating';
    case Rebuilding = 'rebuilding';
    case Unknown = 'unknown';
}
