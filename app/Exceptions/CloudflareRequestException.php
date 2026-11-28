<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Contracts\ReportedToUser;
use Illuminate\Http\Client\Response;
use RuntimeException;

class CloudflareRequestException extends RuntimeException implements ReportedToUser
{
    public static function from(Response $response): self
    {
        $message = $response->json('errors.0.message') ?? "Cloudflare answered with status {$response->status()}.";

        return new self("Cloudflare refused the request. {$message}");
    }

    public static function tokenRefused(string $location): self
    {
        return new self(
            "Cloudflare refused the API token, so it may have been mistyped, deleted or missing a permission. Replace it in {$location}, or delete that file so Guppi asks for a new one.",
        );
    }

    /**
     * Cloudflare answers an unknown or revoked token with 401, or with
     * 403 and error code 9109 or 10000 depending on the endpoint.
     */
    public static function isTokenProblem(Response $response): bool
    {
        return
            $response->status() === 401
            || $response->status() === 403
            && in_array($response->json('errors.0.code'), [9109, 10000], true);
    }

    public static function noZoneFor(string $domain): self
    {
        return new self(
            "None of your Cloudflare domains holds {$domain}. Add the domain to Cloudflare first, or check that CLOUDFLARE_API_TOKEN can read its zone.",
        );
    }
}
