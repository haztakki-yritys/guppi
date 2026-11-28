<?php

declare(strict_types=1);

namespace App\Data;

readonly class AccessPolicySet
{
    public function __construct(
        private string $peopleId,
        private string $serviceTokensId,
    ) {}

    public static function peopleName(string $prefix): string
    {
        return "{$prefix}People";
    }

    public static function serviceTokensName(string $prefix): string
    {
        return "{$prefix}Service tokens";
    }

    /**
     * @return list<array{id: string, precedence: int}>
     */
    public function forApplication(AccessApplication $application): array
    {
        $policies = [['id' => $this->peopleId, 'precedence' => 1]];

        if ($application->allowsServiceTokens) {
            $policies[] = ['id' => $this->serviceTokensId, 'precedence' => 2];
        }

        return $policies;
    }
}
