<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\LifecycleRule;
use App\Data\StorageKeys;
use App\Data\StoredBackup;
use App\Data\UploadKeyPolicy;
use App\Exceptions\BackupException;
use App\Settings\BackupDestination;
use App\Settings\BackupRetention;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Collection;

readonly class BucketService
{
    public function __construct(
        public BackupDestination $destination,
        private S3Client $client,
    ) {}

    public static function connect(BackupDestination $destination, StorageKeys $keys, ?callable $handler = null): self
    {
        return new self(
            $destination,
            new S3Client(array_filter([
                'version' => 'latest',
                'region' => $destination->region,
                'endpoint' => $destination->endpoint,
                'credentials' => $keys->toCredentials(),
                'use_path_style_endpoint' => $destination->pathStyle,
                'handler' => $handler,
            ])),
        );
    }

    public function bucketExists(): bool
    {
        return $this->client->doesBucketExistV2($this->destination->bucket);
    }

    public function createBucketWithObjectLock(): void
    {
        $this->attempt(fn () => $this->client->createBucket([
            'Bucket' => $this->destination->bucket,
            'ObjectLockEnabledForBucket' => true,
        ]));
    }

    public function applyLifecycle(BackupRetention $retention): void
    {
        $this->attempt(fn () => $this->client->putBucketLifecycleConfiguration([
            'Bucket' => $this->destination->bucket,
            'LifecycleConfiguration' => ['Rules' => LifecycleRule::for($retention)],
        ]));
    }

    public function applyObjectLock(BackupRetention $retention): bool
    {
        try {
            $this->client->putObjectLockConfiguration([
                'Bucket' => $this->destination->bucket,
                'ObjectLockConfiguration' => [
                    'ObjectLockEnabled' => 'Enabled',
                    'Rule' => ['DefaultRetention' => ['Mode' => 'COMPLIANCE', 'Days' => $retention->shortestDays()]],
                ],
            ]);

            return true;
        } catch (S3Exception $exception) {
            if ($exception->getStatusCode() === 409 || $exception->getAwsErrorCode() === 'InvalidBucketState') {
                return false;
            }

            throw BackupException::storageRefused(
                $this->destination->name,
                $exception->getAwsErrorMessage() ?? $exception->getMessage(),
            );
        }
    }

    /**
     * Lists the first version of every backup. A backup key is only ever written
     * once, so a later version or a delete marker can only come from someone
     * tampering with the bucket, and the first version is the real backup.
     *
     * @return Collection<int, StoredBackup>
     */
    public function backups(): Collection
    {
        $pages = $this->attempt(fn () => $this->client->getPaginator('ListObjectVersions', [
            'Bucket' => $this->destination->bucket,
        ]));

        $versions = [];

        foreach ($pages as $page) {
            foreach ($page['Versions'] ?? [] as $version) {
                $versions[] = new StoredBackup(
                    key: $version['Key'],
                    sizeInBytes: (int) $version['Size'],
                    storedAt: CarbonImmutable::instance($version['LastModified']),
                    versionId: $this->realVersionId($version['VersionId'] ?? null),
                );
            }
        }

        return Collection::make($versions)
            ->filter(fn (StoredBackup $backup) => $backup->hasBackupName())
            ->sortBy(fn (StoredBackup $backup) => $backup->storedAt->getTimestamp())
            ->unique(fn (StoredBackup $backup) => $backup->key)
            ->sortByDesc(fn (StoredBackup $backup) => $backup->storedAt->getTimestamp())
            ->values();
    }

    public function download(StoredBackup $backup, string $path): void
    {
        $this->attempt(fn () => $this->client->getObject([
            'Bucket' => $this->destination->bucket,
            'Key' => $backup->key,
            'SaveAs' => $path,
            ...($backup->versionId === null ? [] : ['VersionId' => $backup->versionId]),
        ]));
    }

    /**
     * Stops the server's upload key from deleting backups, shortening or
     * lengthening locks, or changing the bucket's rules. Keys limited
     * before stay limited, so a replaced key that leaked can't undo
     * anything. Other statements, such as another company's, stay.
     */
    public function limitUploadKey(string $hetznerProjectId, string $uploadAccessKey, BackupRetention $retention): void
    {
        $current = $this->currentPolicyStatements();

        $this->writeUploadKeyPolicy(
            $current,
            [...$this->limitedPrincipals($current), UploadKeyPolicy::principal($hetznerProjectId, $uploadAccessKey)],
            $retention,
        );
    }

    /**
     * Longer retention needs a longer lock, so the limit moves with it.
     */
    public function limitLockLength(BackupRetention $retention): void
    {
        $current = $this->currentPolicyStatements();

        $principals = $this->limitedPrincipals($current);

        if ($principals !== []) {
            $this->writeUploadKeyPolicy($current, $principals, $retention);
        }
    }

    /**
     * Run with the upload key. Both requests would be harmless
     * if they succeeded, and they should both be refused.
     */
    public function blocksChanges(BackupRetention $retention): bool
    {
        return
            $this->isRefused(fn () => $this->client->putBucketLifecycleConfiguration([
                'Bucket' => $this->destination->bucket,
                'LifecycleConfiguration' => ['Rules' => LifecycleRule::for($retention)],
            ]))
            && $this->isRefused(fn () => $this->client->deleteObject([
                'Bucket' => $this->destination->bucket,
                'Key' => $this->permissionCheckKey(),
            ]));
    }

    /**
     * Run with the upload key. The object doesn't exist, so a store
     * that ignores the limit answers 404 and locks nothing.
     */
    public function blocksLongerLocks(BackupRetention $retention): bool
    {
        return $this->isRefused(fn () => $this->client->putObjectRetention([
            'Bucket' => $this->destination->bucket,
            'Key' => $this->permissionCheckKey(),
            'Retention' => [
                'Mode' => 'COMPLIANCE',
                'RetainUntilDate' => CarbonImmutable::now()->addDays(UploadKeyPolicy::longestLockDays($retention) + 30),
            ],
        ]));
    }

    /**
     * @param  list<array<string, mixed>>  $current
     * @param  list<string>  $principals
     */
    private function writeUploadKeyPolicy(array $current, array $principals, BackupRetention $retention): void
    {
        $statements = [
            ...array_values(array_filter(
                $current,
                fn (array $statement) => ! in_array($statement['Sid'] ?? null, UploadKeyPolicy::statementIds(), true),
            )),
            ...UploadKeyPolicy::statements($this->destination->bucket, $principals, $retention),
        ];

        $this->attempt(fn () => $this->client->putBucketPolicy([
            'Bucket' => $this->destination->bucket,
            'Policy' => json_encode(['Version' => '2012-10-17', 'Statement' => $statements], JSON_THROW_ON_ERROR),
        ]));
    }

    /**
     * @param  list<array<string, mixed>>  $current
     * @return list<string>
     */
    private function limitedPrincipals(array $current): array
    {
        $statement = Collection::make($current)->firstWhere('Sid', UploadKeyPolicy::statementId());

        return array_values((array) ($statement['Principal']['AWS'] ?? []));
    }

    private function permissionCheckKey(): string
    {
        return 'guppi-permission-check';
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function currentPolicyStatements(): array
    {
        try {
            $policy = (string) $this->client->getBucketPolicy(['Bucket' => $this->destination->bucket])['Policy'];
        } catch (S3Exception $exception) {
            if ($exception->getStatusCode() === 404) {
                return [];
            }

            throw BackupException::storageRefused(
                $this->destination->name,
                $exception->getAwsErrorMessage() ?? $exception->getMessage(),
            );
        }

        if ($policy === '') {
            return [];
        }

        return json_decode($policy, true, flags: JSON_THROW_ON_ERROR)['Statement'] ?? [];
    }

    private function isRefused(Closure $request): bool
    {
        try {
            $request();

            return false;
        } catch (S3Exception $exception) {
            return $exception->getStatusCode() === 403;
        }
    }

    private function realVersionId(?string $versionId): ?string
    {
        return $versionId === null || $versionId === 'null' ? null : $versionId;
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $request
     * @return TResult
     */
    private function attempt(Closure $request): mixed
    {
        try {
            return $request();
        } catch (S3Exception $exception) {
            throw BackupException::storageRefused(
                $this->destination->name,
                $exception->getAwsErrorMessage() ?? $exception->getMessage(),
            );
        }
    }
}
