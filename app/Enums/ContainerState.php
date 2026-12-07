<?php

declare(strict_types=1);

namespace App\Enums;

enum ContainerState: string
{
    case Created = 'created';
    case Running = 'running';
    case Paused = 'paused';
    case Restarting = 'restarting';
    case Removing = 'removing';
    case Exited = 'exited';
    case Dead = 'dead';

    public function isStopped(): bool
    {
        return in_array($this, [self::Created, self::Dead, self::Exited], true);
    }

    public function needsAttention(): bool
    {
        return in_array($this, [self::Paused, self::Removing, self::Restarting], true);
    }

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
