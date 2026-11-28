<?php

declare(strict_types=1);

namespace App\Data;

use Symfony\Component\Yaml\Yaml;

readonly class CloudConfig
{
    public function __construct(
        private HostKey $hostKey,
    ) {}

    public static function rotationMarker(): string
    {
        return '/etc/guppi/host-key-from-cloud-init';
    }

    /**
     * Hetzner keeps user data in its metadata service, which anything on the
     * server can read, so provisioning replaces this host key once SSH has
     * used it to prove it reached the right server, and the marker
     * tells provisioning that the key still needs replacing.
     */
    public function toUserData(): string
    {
        return "#cloud-config\n"
        . Yaml::dump(
            [
                'ssh_deletekeys' => true,
                'ssh_genkeytypes' => [],
                'ssh_keys' => [
                    'ed25519_private' => $this->hostKey->privateKey,
                    'ed25519_public' => $this->hostKey->publicKey,
                ],
                'write_files' => [
                    ['path' => self::rotationMarker(), 'content' => "replace\n", 'permissions' => '0600'],
                ],
            ],
            4,
            2,
            Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK | Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE,
        );
    }
}
