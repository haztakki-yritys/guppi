<?php

declare(strict_types=1);

namespace App\Data;

readonly class AccessApplication
{
    /**
     * @param  list<string>  $policyIds
     */
    public function __construct(
        public string $name,
        public string $domain,
        public bool $allowsServiceTokens = false,
        public ?string $id = null,
        public array $policyIds = [],
    ) {}

    /**
     * @param  string|array{domain: string, service_tokens?: bool}  $settings
     */
    public static function fromSettings(string $name, string|array $settings): self
    {
        if (is_string($settings)) {
            return new self($name, $settings);
        }

        return new self($name, $settings['domain'], $settings['service_tokens'] ?? false);
    }

    /**
     * @param  array<string, mixed>  $details
     */
    public static function fromApi(array $details, string $prefix): self
    {
        return new self(
            name: substr($details['name'], strlen($prefix)),
            domain: $details['domain'],
            id: $details['id'],
            policyIds: array_column($details['policies'] ?? [], 'id'),
        );
    }

    /**
     * The project's name is part of the prefix, so two projects in one Cloudflare
     * account never touch each other's applications. The name can't hold the
     * separator, or one project's prefix could start another's.
     */
    public static function namePrefix(string $projectName): string
    {
        $nameWithoutSeparator = str_replace('·', '-', $projectName);

        return "Guppi · {$nameWithoutSeparator} · ";
    }
}
