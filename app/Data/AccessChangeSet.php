<?php

declare(strict_types=1);

namespace App\Data;

use App\Settings\AccessSettings;
use Illuminate\Support\Collection;

readonly class AccessChangeSet
{
    /**
     * @param  Collection<string, AccessApplication>  $toCreate
     * @param  Collection<string, array{AccessApplication, AccessApplication}>  $toUpdate
     * @param  Collection<string, AccessApplication>  $toDelete
     */
    public function __construct(
        public Collection $toCreate,
        public Collection $toUpdate,
        public Collection $toDelete,
    ) {}

    /**
     * @param  Collection<string, AccessApplication>  $existing
     */
    public static function between(AccessSettings $settings, Collection $existing, ?AccessPolicySet $policies): self
    {
        $wanted = Collection::make($settings->applications)->map(
            fn (string|array $application, string $name) => AccessApplication::fromSettings($name, $application),
        );

        return new self(
            toCreate: $wanted->diffKeys($existing),
            toUpdate: $wanted
                ->intersectByKeys($existing)
                ->filter(fn (AccessApplication $application, string $name) => self::differs(
                    $existing[$name],
                    $application,
                    $policies,
                ))
                ->map(fn (AccessApplication $application, string $name) => [$existing[$name], $application]),
            toDelete: $existing->diffKeys($wanted),
        );
    }

    public function isEmpty(): bool
    {
        return $this->toCreate->isEmpty() && $this->toUpdate->isEmpty() && $this->toDelete->isEmpty();
    }

    /**
     * Updating an application replaces settings Guppi doesn't manage,
     * such as its session length, so an application is only updated
     * when its address or its policies have actually changed.
     */
    private static function differs(
        AccessApplication $existing,
        AccessApplication $wanted,
        ?AccessPolicySet $policies,
    ): bool {
        $wantedPolicyIds = $policies === null ? [] : array_column($policies->forApplication($wanted), 'id');

        return $existing->domain !== $wanted->domain || $existing->policyIds !== $wantedPolicyIds;
    }
}
