<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\StorageKeys;
use App\Settings\BackupDestination;

readonly class BucketConnectionService
{
    /**
     * @param  (callable(): mixed)|null  $handler
     */
    public function __construct(
        private SecretService $secretService,
        private mixed $handler = null,
    ) {}

    public function asAdmin(BackupDestination $destination): BucketService
    {
        return BucketService::connect($destination, StorageKeys::admin($destination, $this->secretService), $this->handler);
    }

    public function asUploader(BackupDestination $destination): BucketService
    {
        return BucketService::connect($destination, StorageKeys::upload($destination, $this->secretService), $this->handler);
    }

    /**
     * Keys that aren’t saved yet, so they can be tried first.
     */
    public function with(BackupDestination $destination, StorageKeys $keys): BucketService
    {
        return BucketService::connect($destination, $keys, $this->handler);
    }
}
