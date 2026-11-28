<?php

declare(strict_types=1);

namespace App\Settings;

readonly class AccessSettings
{
    /**
     * @param  array<string, string|array{domain: string, service_tokens?: bool}>  $applications
     * @param  list<string>  $emails
     * @param  list<string>  $emailDomains
     */
    public function __construct(
        public array $applications,
        public array $emails,
        public array $emailDomains,
        public string $sessionDuration,
    ) {}

    /**
     * @param  array<string, mixed>  $settings
     */
    public static function fromSettings(array $settings): self
    {
        return new self(
            applications: $settings['applications'] ?? [],
            emails: $settings['emails'] ?? [],
            emailDomains: $settings['email_domains'] ?? [],
            sessionDuration: $settings['session_duration'] ?? '24h',
        );
    }
}
