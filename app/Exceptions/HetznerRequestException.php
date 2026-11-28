<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Contracts\ReportedToUser;
use Illuminate\Http\Client\Response;
use RuntimeException;

class HetznerRequestException extends RuntimeException implements ReportedToUser
{
    public static function from(Response $response): self
    {
        $message = $response->json('error.message') ?? "Hetzner answered with status {$response->status()}.";

        return new self("Hetzner refused the request. {$message}");
    }

    public static function tokenRefused(string $location): self
    {
        return new self(
            "Hetzner refused the API token, so it may have been mistyped or deleted. Replace it in {$location}, or delete that file so Guppi asks for a new one.",
        );
    }

    public static function noSshKeys(): self
    {
        return new self(
            'Your Hetzner project has no SSH keys, and there is no key in ~/.ssh to add. Create one with ssh-keygen -t ed25519, then run this again.',
        );
    }

    /**
     * @param  list<string>  $orderable
     */
    public static function typeNotAvailable(string $type, string $location, array $orderable): self
    {
        $choices = implode(', ', $orderable);

        return new self("Hetzner cannot create a {$type} in {$location}. You can choose from {$choices}.");
    }

    public static function serverNotFound(string $name): self
    {
        return new self("Hetzner has no server called “{$name}”. Create it with guppi server:create.");
    }

    public static function serverDidNotStart(string $name): self
    {
        return new self("The server “{$name}” was created but did not start in time. Check it in the Hetzner Console.");
    }

    public static function firewallNotGuppis(string $name): self
    {
        return new self(
            "Your Hetzner project already has a firewall called “{$name}” that Guppi didn’t make. Set server.firewall in guppi.yml to another name.",
        );
    }

    /**
     * @param  list<string>  $locations
     */
    public static function unknownLocation(string $location, array $locations): self
    {
        $choices = implode(', ', $locations);

        return new self("Hetzner has no location called “{$location}”. You can choose from {$choices}.");
    }

    public static function serverNotGuppis(string $name): self
    {
        return new self(
            "Guppi didn’t make the server “{$name}”, so it won’t use it without asking. Run this in a terminal, or choose another server.name.",
        );
    }
}
