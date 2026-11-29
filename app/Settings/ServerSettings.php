<?php

declare(strict_types=1);

namespace App\Settings;

use App\Exceptions\InvalidProjectSettingsException;

readonly class ServerSettings
{
    /**
     * @param  list<string>  $sshKeyNames
     * @param  list<string>  $sshAllowedFrom
     */
    public function __construct(
        public ?string $name,
        public ?string $type,
        public ?string $location,
        public string $image,
        public array $sshKeyNames,
        public string $user,
        public string $swapSize,
        public string $rebootTime,
        public ?string $firewallName,
        public array $sshAllowedFrom,
        public ?string $address = null,
    ) {}

    /**
     * @param  array<string, mixed>  $settings
     */
    public static function fromSettings(array $settings): self
    {
        $settings = [
            ...$settings,
            'user' => self::ensureUserIsSafe($settings['user'] ?? 'guppi'),
            'swap' => self::ensureMatches(
                'server.swap',
                $settings['swap'] ?? '2G',
                '/^\d+[MG]$/D',
                'a size such as 2G',
            ),
            'reboot_time' => self::ensureMatches(
                'server.reboot_time',
                $settings['reboot_time'] ?? '04:00',
                '/^([01]\d|2[0-3]):[0-5]\d$/D',
                'a time such as 04:00',
            ),
        ];

        return new self(
            name: $settings['name'] ?? null,
            type: $settings['type'] ?? null,
            location: $settings['location'] ?? null,
            image: $settings['image'] ?? 'ubuntu-24.04',
            sshKeyNames: $settings['ssh_keys'] ?? [],
            user: $settings['user'],
            swapSize: $settings['swap'],
            rebootTime: $settings['reboot_time'],
            firewallName: $settings['firewall'] ?? null,
            sshAllowedFrom: self::ensureAddressRanges($settings['ssh_from'] ?? []),
            address: $settings['address'] ?? null,
        );
    }

    /**
     * Provisioning turns root sign-in off once
     * this user can sign in, so root would
     * lock everyone out of the server.
     */
    private static function ensureUserIsSafe(mixed $user): string
    {
        if (! is_string($user) || $user === 'root' || preg_match('/^[a-z_][a-z0-9_-]{0,31}$/D', $user) !== 1) {
            throw InvalidProjectSettingsException::invalid('server.user', 'a Linux user name other than root, such as guppi');
        }

        return $user;
    }

    /**
     * @return list<string>
     */
    private static function ensureAddressRanges(mixed $ranges): array
    {
        $valid = is_array($ranges) && array_is_list($ranges) && array_all($ranges, self::isAddressRange(...));

        if (! $valid) {
            throw InvalidProjectSettingsException::invalid(
                'server.ssh_from',
                'a list of address ranges, such as 203.0.113.7/32',
            );
        }

        return $ranges;
    }

    private static function isAddressRange(mixed $range): bool
    {
        if (! is_string($range) || substr_count($range, '/') !== 1) {
            return false;
        }

        [$address, $prefix] = explode('/', $range);

        $longest = filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false ? 32 : 128;

        return filter_var($address, FILTER_VALIDATE_IP) !== false && ctype_digit($prefix) && (int) $prefix <= $longest;
    }

    private static function ensureMatches(string $key, mixed $value, string $pattern, string $expected): string
    {
        if (! is_string($value) || preg_match($pattern, $value) !== 1) {
            throw InvalidProjectSettingsException::invalid($key, $expected);
        }

        return $value;
    }
}
