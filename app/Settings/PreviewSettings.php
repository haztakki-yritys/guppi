<?php

declare(strict_types=1);

namespace App\Settings;

use App\Exceptions\InvalidProjectSettingsException;

readonly class PreviewSettings
{
    public function __construct(
        private string $source,
        public string $destination,
        private ?string $baseEnvironmentName,
        private ?string $hostPattern,
        private ?string $reverbHostPattern,
        public ?string $seeder,
        public string $mysqlAccessory,
    ) {}

    /**
     * @param  array<string, mixed>  $settings
     */
    public static function fromSettings(array $settings, string $source): self
    {
        return new self(
            source: $source,
            destination: $settings['destination'] ?? 'preview',
            baseEnvironmentName: $settings['base'] ?? null,
            hostPattern: $settings['host'] ?? null,
            reverbHostPattern: $settings['reverb_host'] ?? null,
            seeder: $settings['seeder'] ?? null,
            mysqlAccessory: $settings['mysql_accessory'] ?? 'mysql',
        );
    }

    public function baseEnvironmentName(): string
    {
        return $this->baseEnvironmentName ?? throw InvalidProjectSettingsException::missing($this->source, 'previews.base');
    }

    public function host(string $previewName): string
    {
        $pattern = $this->hostPattern ?? throw InvalidProjectSettingsException::missing($this->source, 'previews.host');

        return str_replace('{name}', $previewName, $pattern);
    }

    public function reverbHost(string $previewName): ?string
    {
        if ($this->reverbHostPattern === null) {
            return null;
        }

        return str_replace('{name}', $previewName, $this->reverbHostPattern);
    }
}
