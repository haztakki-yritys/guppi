<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\CloudflareRequestException;
use Illuminate\Support\Facades\Http;

class IpRangeService
{
    /**
     * @return list<string>
     */
    public function all(): array
    {
        $response = Http::acceptJson()->get('https://api.cloudflare.com/client/v4/ips');

        if ($response->failed()) {
            throw CloudflareRequestException::from($response);
        }

        return [...$response->json('result.ipv4_cidrs'), ...$response->json('result.ipv6_cidrs')];
    }
}
