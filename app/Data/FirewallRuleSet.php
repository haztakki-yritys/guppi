<?php

declare(strict_types=1);

namespace App\Data;

readonly class FirewallRuleSet
{
    /**
     * @param  list<string>  $cloudflareRanges
     * @param  list<string>  $sshAllowedFrom
     */
    public function __construct(
        private array $cloudflareRanges,
        private array $sshAllowedFrom,
        private string $webSource = 'Cloudflare',
    ) {}

    /**
     * Let's Encrypt has to reach the web ports until Cloudflare proxies
     * the domains, so only SSH is limited while the server is new.
     *
     * @param  list<string>  $sshAllowedFrom
     */
    public static function forNewServer(array $sshAllowedFrom): self
    {
        return new self(['0.0.0.0/0', '::/0'], $sshAllowedFrom, 'anywhere');
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function toApi(): array
    {
        $rules = [
            $this->inbound('tcp', '80', $this->cloudflareRanges, "Web traffic from {$this->webSource}"),
            $this->inbound('tcp', '443', $this->cloudflareRanges, "Secure web traffic from {$this->webSource}"),
            $this->inbound('icmp', null, $this->everywhere(), 'Ping'),
        ];

        if ($this->sshAllowedFrom !== []) {
            $rules[] = $this->inbound('tcp', '22', $this->sshAllowedFrom, 'SSH from allowed addresses');
        }

        return $rules;
    }

    /**
     * @param  list<string>  $sources
     * @return array<string, mixed>
     */
    private function inbound(string $protocol, ?string $port, array $sources, string $description): array
    {
        return array_filter(
            [
                'direction' => 'in',
                'protocol' => $protocol,
                'port' => $port,
                'source_ips' => $sources,
                'description' => $description,
            ],
            fn (mixed $value) => $value !== null,
        );
    }

    /**
     * @return list<string>
     */
    private function everywhere(): array
    {
        return ['0.0.0.0/0', '::/0'];
    }
}
