<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\ServerTimer;
use Illuminate\Support\Collection;

class TimerService
{
    /**
     * @return Collection<int, ServerTimer>
     */
    public function for(SshService $server): Collection
    {
        $output = $server->output(['systemctl', 'list-timers', '--all', '--output=json', 'guppi-*']);

        return Collection::make(json_decode($output ?: '[]', true, flags: JSON_THROW_ON_ERROR))
            ->map(ServerTimer::fromSystemd(...))
            ->values();
    }
}
