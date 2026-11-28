<?php

declare(strict_types=1);

namespace App\Data;

use App\Services\SecretService;
use App\Settings\BackupDestination;
use SensitiveParameter;

readonly class StorageKeys
{
    public function __construct(
        public string $accessKey,
        #[SensitiveParameter]
        public string $secretKey,
    ) {}

    public static function admin(BackupDestination $destination, SecretService $secrets): self
    {
        return new self(
            $secrets->get($destination->accessKeySecretName()),
            $secrets->get($destination->secretKeySecretName()),
        );
    }

    public static function upload(BackupDestination $destination, SecretService $secrets): self
    {
        return new self(
            $secrets->get($destination->uploadAccessKeySecretName()),
            $secrets->get($destination->uploadSecretKeySecretName()),
        );
    }

    /**
     * @return array{key: string, secret: string}
     */
    public function toCredentials(): array
    {
        return ['key' => $this->accessKey, 'secret' => $this->secretKey];
    }
}
