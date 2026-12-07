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
     * one. A DNS only name is visited straight on the server,
     * so a stale DNS answer on this machine can't get in the
     * way. A proxied name goes through Cloudflare, since the
     * firewall may only let Cloudflare reach the server.
     */
    public function answers(string $domain, string $address, bool $proxied): bool
    {
        foreach (range(1, $this->attempts()) as $attempt) {
            if ($proxied ? $this->visitThroughCloudflare($domain) : $this->visit($domain, $address)) {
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

    /**
     * Cloudflare answers with a 52x status of its own
     * when it can't reach the server or trust its
     * certificate, so those count as no answer.
     */
    private function visitThroughCloudflare(string $domain): bool
    {
        try {
            $status = Http::timeout(20)->get("https://{$domain}/")->status();

            return $status < 520 || $status > 530;
        } catch (ConnectionException) {
            return false;
        }
    }

    private function attempts(): int
    {
        return 30;
    }
}
