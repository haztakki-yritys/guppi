<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Throwable;

class PublicAddressService
{
    /**
     * Phones and laptops change the last half of an IPv6 address
     * often, so the whole /64 network is allowed instead.
     *
     * @return list<string>
     */
    public function ranges(): array
    {
        $ipv4 = $this->ipv4();

        $ipv6 = $this->ipv6();

        return array_values(array_filter([
            $ipv4 === null ? null : "{$ipv4}/32",
            $ipv6 === null ? null : $this->network($ipv6) . '/64',
        ]));
    }

    public function ipv4(): ?string
    {
        return $this->askCloudflare('https://1.1.1.1/cdn-cgi/trace', FILTER_FLAG_IPV4);
    }

    public function ipv6(): ?string
    {
        return $this->askCloudflare('https://[2606:4700:4700::1111]/cdn-cgi/trace', FILTER_FLAG_IPV6);
    }

    private function network(string $ipv6): string
    {
        $bytes = (string) inet_pton($ipv6);

        return (string) inet_ntop(substr($bytes, 0, 8) . str_repeat("\0", 8));
    }

    /**
     * Cloudflare's trace page reports the address a request came from, and
     * asking its resolver by address picks which kind of address that is.
     */
    private function askCloudflare(string $url, int $family): ?string
    {
        try {
            $trace = Http::timeout(10)->get($url);
        } catch (Throwable) {
            return null;
        }

        if ($trace->failed() || preg_match('/^ip=(.+)$/m', $trace->body(), $matches) !== 1) {
            return null;
        }

        $address = trim($matches[1]);

        return filter_var($address, FILTER_VALIDATE_IP, $family) === false ? null : $address;
    }
}
