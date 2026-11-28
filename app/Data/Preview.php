<?php

declare(strict_types=1);

namespace App\Data;

use App\Exceptions\InvalidPreviewNameException;
use App\Settings\PreviewSettings;
use Illuminate\Support\Str;

readonly class Preview
{
    public function __construct(
        public string $name,
        private PreviewSettings $settings,
    ) {}

    public static function named(string $name, PreviewSettings $settings): self
    {
        $slug = self::slug($name);

        if ($slug === '') {
            throw InvalidPreviewNameException::for($name);
        }

        return new self($slug, $settings);
    }

    public static function slug(string $name): string
    {
        return Str::of($name)
            ->lower()
            ->replaceMatches('/[^a-z0-9]+/', '-')
            ->trim('-')
            ->limit(30, '')
            ->trim('-')
            ->toString();
    }

    public function host(): string
    {
        return $this->settings->host($this->name);
    }

    public function databaseName(): string
    {
        return 'preview_' . str_replace('-', '_', $this->name);
    }

    public function environment(): Environment
    {
        return new Environment(
            name: "preview:{$this->name}",
            destination: $this->settings->destination,
            protected: false,
            kamalVariables: $this->kamalVariables(),
        );
    }

    /**
     * @return array<string, string>
     */
    public function kamalVariables(): array
    {
        return array_filter(
            [
                'GUPPI_PREVIEW_NAME' => $this->name,
                'GUPPI_PREVIEW_HOST' => $this->host(),
                'GUPPI_PREVIEW_REVERB_HOST' => $this->settings->reverbHost($this->name),
                'GUPPI_PREVIEW_DATABASE' => $this->databaseName(),
                'GUPPI_PREVIEW_REDIS_PREFIX' => "preview-{$this->name}-",
                'GUPPI_PREVIEW_VOLUME' => $this->volumeName(),
            ],
            fn (?string $value) => $value !== null,
        );
    }

    public function volumeName(): string
    {
        return "guppi-preview-{$this->name}-storage";
    }
}
