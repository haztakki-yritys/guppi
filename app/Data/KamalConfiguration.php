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
     * @param  array<string, string>  $accessoryImages
     */
    public function __construct(
        public string $service,
        public array $roles,
        public array $hosts,
        public string $primaryHost,
        public string $sshUser,
        public int $sshPort,
        public string $version,
        private array $accessoryImages = [],
    ) {}

    public static function fromKamalOutput(string $output): self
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
            accessoryImages: array_map(
                fn (array $accessory) => $accessory['image'] ?? '',
                $settings['accessories'] ?? [],
            ),
        );
    }

    public function accessoryContainer(string $accessory): string
    {
        return "{$this->service}-{$accessory}";
    }

    public function accessoryImage(string $accessory): ?string
    {
        return $this->accessoryImages[$accessory] ?? null;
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
}
