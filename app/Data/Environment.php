<?php

declare(strict_types=1);

namespace App\Data;

use App\Exceptions\InvalidProjectSettingsException;
use Illuminate\Support\Str;

readonly class Environment
{
    /**
     * @param  list<string>  $branches
     * @param  array<string, string>  $kamalVariables
     */
    public function __construct(
        public string $name,
        public ?string $destination,
        private bool $protected,
        private array $branches = [],
        public array $kamalVariables = [],
    ) {}

    /**
     * @param  array{destination?: string|null, protected?: bool, branch?: string|list<string>|null}  $settings
     */
    public static function fromSettings(string $name, array $settings): self
    {
        $protected = $settings['protected'] ?? false;

        if (! is_bool($protected)) {
            throw InvalidProjectSettingsException::invalid("environments.{$name}.protected", 'true or false');
        }

        return new self(
            name: $name,
            destination: $settings['destination'] ?? null,
            protected: $protected,
            branches: (array) ($settings['branch'] ?? []),
        );
    }

    public function previewDatabase(): ?string
    {
        return $this->kamalVariables['GUPPI_PREVIEW_DATABASE'] ?? null;
    }

    public function isProtected(): bool
    {
        return $this->protected;
    }

    public function deploysFromBranch(string $branch): bool
    {
        return Str::is($this->branches, $branch);
    }

    /**
     * @return list<string>
     */
    public function kamalDestinationArguments(): array
    {
        if ($this->destination === null) {
            return [];
        }

        return ['--destination', $this->destination];
    }
}
