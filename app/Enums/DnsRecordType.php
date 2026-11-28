<?php

declare(strict_types=1);

namespace App\Enums;

enum DnsRecordType: string
{
    case A = 'A';
    case Aaaa = 'AAAA';
    case Cname = 'CNAME';

    /**
     * @return list<self>
     */
    public static function addresses(): array
    {
        return [self::A, self::Aaaa];
    }
}
