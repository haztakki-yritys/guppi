<?php

declare(strict_types=1);

namespace App\Enums;

enum Architecture: string
{
    case X86 = 'x86';
    case Arm = 'arm';

    public function dockerPlatform(): string
    {
        return match ($this) {
            self::X86 => 'amd64',
            self::Arm => 'arm64',
        };
    }
}
