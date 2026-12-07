<?php

declare(strict_types=1);

namespace App\Enums;

enum BucketAvailability
{
    case Free;
    case Ours;
    case Taken;
}
