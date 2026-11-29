<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Sleep;

readonly class SshWaitService
{
    public function __construct(
        private int $attempts = 60,
    ) {}

    /**
     * Hetzner reports a server as running before it has finished
     * booting, so SSH refuses connections for a little while.
     */
    public function untilAnswering(string $address, int $port = 22): bool
    {
        for ($attempt = 1; $attempt <= $this->attempts; $attempt++) {
            if ($this->answers($address, $port)) {
                return true;
            }

            Sleep::for(2)->seconds();
        }

        return false;
    }

    private function answers(string $address, int $port): bool
    {
        $connection = @fsockopen($address, $port, timeout: 3);

        if ($connection === false) {
            return false;
        }

        fclose($connection);

        return true;
    }
}
