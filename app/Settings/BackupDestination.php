<?php

declare(strict_types=1);

namespace App\Settings;

use App\Exceptions\InvalidProjectSettingsException;
use Illuminate\Support\Str;

readonly class BackupDestination
{
    public function __construct(
        public string $name,
        public string $endpoint,
        public string $region,
        public string $bucket,
        public bool $pathStyle = false,
        public ?string $hetznerProjectId = null,
    ) {
        $this->ensureNameIsSafe();
    }

    /**
     * @param  array{endpoint: string, region: string, bucket: string, path_style?: bool, hetzner_project?: string|int}  $settings
     */
    public static function fromSettings(string $name, array $settings): self
    {
        return new self(
            name: $name,
            endpoint: $settings['endpoint'],
            region: $settings['region'],
            bucket: $settings['bucket'],
            pathStyle: $settings['path_style'] ?? false,
            hetznerProjectId: isset($settings['hetzner_project']) ? (string) $settings['hetzner_project'] : null,
        );
    }

    /**
     * @return array{endpoint: string, region: string, bucket: string, path_style?: bool}
     */
    public function toSettings(): array
    {
        $settings = ['endpoint' => $this->endpoint, 'region' => $this->region, 'bucket' => $this->bucket];

        if ($this->pathStyle) {
            $settings['path_style'] = true;
        }

        if ($this->hetznerProjectId !== null) {
            $settings['hetzner_project'] = $this->hetznerProjectId;
        }

        return $settings;
    }

    public function withBucket(string $bucket): self
    {
        return new self($this->name, $this->endpoint, $this->region, $bucket, $this->pathStyle, $this->hetznerProjectId);
    }

    public function withHetznerProjectId(?string $hetznerProjectId): self
    {
        return new self($this->name, $this->endpoint, $this->region, $this->bucket, $this->pathStyle, $hetznerProjectId);
    }

    public function isHetzner(): bool
    {
        return str_ends_with((string) parse_url($this->endpoint, PHP_URL_HOST), '.your-objectstorage.com');
    }

    public function accessKeySecretName(): string
    {
        return "BACKUP_{$this->secretPrefix()}_ACCESS_KEY";
    }

    public function secretKeySecretName(): string
    {
        return "BACKUP_{$this->secretPrefix()}_SECRET_KEY";
    }

    public function uploadAccessKeySecretName(): string
    {
        return "BACKUP_{$this->secretPrefix()}_UPLOAD_ACCESS_KEY";
    }

    public function uploadSecretKeySecretName(): string
    {
        return "BACKUP_{$this->secretPrefix()}_UPLOAD_SECRET_KEY";
    }

    public function rcloneRemoteName(): string
    {
        return $this->secretPrefix();
    }

    public function variableName(): string
    {
        return $this->secretPrefix();
    }

    /**
     * The name ends up in variable names in a file the
     * server's root user reads, so it can only hold
     * letters, digits, dashes and underscores.
     */
    private function ensureNameIsSafe(): void
    {
        if (preg_match('/^[A-Za-z][A-Za-z0-9_-]*$/D', $this->name) !== 1) {
            throw InvalidProjectSettingsException::invalid(
                "backups.destinations.{$this->name}",
                'named with letters, digits, dashes and underscores, starting with a letter',
            );
        }
    }

    private function secretPrefix(): string
    {
        return Str::upper(Str::snake(Str::camel($this->name)));
    }
}
