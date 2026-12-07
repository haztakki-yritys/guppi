<?php

declare(strict_types=1);

namespace App\Data;

use Illuminate\Support\Str;
use Symfony\Component\Yaml\Yaml;

readonly class KamalConfiguration
{
    /**
     * @param  list<string>  $roles
     * @param  list<string>  $hosts
     * @param  array<string, array<string, mixed>>  $accessorySettings
     */
    public function __construct(
        public string $service,
        public array $roles,
        public array $hosts,
        public string $primaryHost,
        public string $sshUser,
        public int $sshPort,
        public string $version,
        private array $accessorySettings = [],
        private mixed $servers = null,
    ) {}

    /**
     * Kamal leaves out which hosts each role has, so the servers come
     * from the deploy files, as Kamal merges them for the destination.
     */
    public static function fromKamalOutput(string $output, mixed $servers = null): self
    {
        $settings = self::withoutRubySymbolKeys(Yaml::parse($output, Yaml::PARSE_CUSTOM_TAGS) ?? []);

        return new self(
            service: Str::beforeLast($settings['service_with_version'], '-' . $settings['version']),
            roles: $settings['roles'] ?? [],
            hosts: $settings['hosts'] ?? [],
            primaryHost: $settings['primary_host'],
            sshUser: $settings['ssh_options']['user'] ?? 'root',
            sshPort: (int) ($settings['ssh_options']['port'] ?? 22),
            version: $settings['version'],
            accessorySettings: array_filter($settings['accessories'] ?? [], is_array(...)),
            servers: $servers,
        );
    }

    public function accessoryContainer(string $accessory): string
    {
        return (string) ($this->accessorySettings[$accessory]['service'] ?? "{$this->service}-{$accessory}");
    }

    /**
     * @return list<string>
     */
    public function accessories(): array
    {
        $accessories = array_map(strval(...), array_keys($this->accessorySettings));

        sort($accessories);

        return $accessories;
    }

    /**
     * Hosts Kamal doesn't list, such as placeholders for ERB
     * in the deploy files, are left out.
     *
     * @return list<string>
     */
    public function accessoryHosts(string $accessory): array
    {
        $settings = $this->accessorySettings[$accessory] ?? [];

        $hosts = match (true) {
            array_key_exists('host', $settings) => [$settings['host']],
            array_key_exists('hosts', $settings) => (array) $settings['hosts'],
            array_key_exists('role', $settings) => $this->roleHosts([$settings['role']]),
            array_key_exists('roles', $settings) => $this->roleHosts((array) $settings['roles']),
            array_key_exists('tag', $settings) => $this->taggedHosts([$settings['tag']]),
            array_key_exists('tags', $settings) => $this->taggedHosts((array) $settings['tags']),
            default => [],
        };

        $known = array_values(array_intersect(array_unique(array_map(strval(...), $hosts)), $this->hosts));

        return $known ?: [$this->primaryHost];
    }

    public function accessoryImage(string $accessory): ?string
    {
        return $this->accessorySettings[$accessory]['image'] ?? null;
    }

    /**
     * The Kamal secret behind one of the accessory's environment variables. A secret
     * listed as MYSQL_PASSWORD:DB_PASSWORD sets MYSQL_PASSWORD from DB_PASSWORD.
     */
    public function accessorySecret(string $accessory, string $variable): ?string
    {
        foreach ((array) ($this->accessorySettings[$accessory]['env']['secret'] ?? []) as $secret) {
            [$name, $source] = array_pad(explode(':', (string) $secret, 2), 2, null);

            if ($name === $variable) {
                return $source ?? $name;
            }
        }

        return null;
    }

    /**
     * Kamal prints its settings with Ruby symbols as keys, such as ":roles".
     *
     * @param  array<mixed>  $settings
     * @return array<mixed>
     */
    private static function withoutRubySymbolKeys(array $settings): array
    {
        $cleaned = [];

        foreach ($settings as $key => $value) {
            $cleanKey = is_string($key) ? ltrim($key, ':') : $key;

            $cleaned[$cleanKey] = is_array($value) ? self::withoutRubySymbolKeys($value) : $value;
        }

        return $cleaned;
    }

    /**
     * @param  list<mixed>  $roles
     * @return list<string>
     */
    private function roleHosts(array $roles): array
    {
        return array_merge(...array_map(
            fn (mixed $role) => array_keys($this->taggedHostsOfRole((string) $role)),
            $roles,
        ));
    }

    /**
     * @param  list<mixed>  $tags
     * @return list<string>
     */
    private function taggedHosts(array $tags): array
    {
        if (! is_array($this->servers) || array_is_list($this->servers)) {
            return [];
        }

        $hosts = [];

        foreach (array_keys($this->servers) as $role) {
            foreach ($this->taggedHostsOfRole((string) $role) as $host => $hostTags) {
                if (array_intersect(array_map(strval(...), $tags), $hostTags) !== []) {
                    $hosts[] = (string) $host;
                }
            }
        }

        return $hosts;
    }

    /**
     * @return array<string, list<string>>
     */
    private function taggedHostsOfRole(string $role): array
    {
        $entries = match (true) {
            ! is_array($this->servers) => [],
            array_is_list($this->servers) => $role === 'web' ? $this->servers : [],
            default => $this->servers[$role] ?? [],
        };

        if (is_array($entries) && ! array_is_list($entries)) {
            $entries = $entries['hosts'] ?? [];
        }

        $hosts = [];

        foreach ((array) $entries as $entry) {
            if (is_string($entry)) {
                $hosts[$entry] = [];
            } elseif (is_array($entry) && $entry !== []) {
                $hosts[(string) array_key_first($entry)] = array_map(strval(...), (array) reset($entry));
            }
        }

        return $hosts;
    }
}
