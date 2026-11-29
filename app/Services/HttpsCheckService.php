<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

readonly class HttpsCheckService
{
    /**
     * Kamal's proxy only asks Let's Encrypt for a certificate
     * on the first HTTPS visit, so this visit is what gets
     * one. It connects straight to the server, so a stale
     * DNS answer on this machine can't get in the way.
     */
    public function answers(string $domain, string $address): bool
    {
        foreach (range(1, $this->attempts()) as $attempt) {
            if ($this->visit($domain, $address)) {
                return true;
            }

            Sleep::for(3)->seconds();
        }

        return false;
    }

    private function visit(string $domain, string $address): bool
    {
        try {
            Http::timeout(20)
                ->withOptions(['curl' => [CURLOPT_RESOLVE => ["{$domain}:443:{$address}"]]])
                ->get("https://{$domain}/");

            return true;
        } catch (ConnectionException) {
            return false;
        }
    }

    private function attempts(): int
    {
        return 30;
    }
}
