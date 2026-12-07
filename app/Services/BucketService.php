<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\LifecycleRule;
use App\Data\StorageKeys;
use App\Data\StoredBackup;
use App\Data\UploadKeyPolicy;
use App\Enums\BucketAvailability;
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

    /**
     * Credentials that may not list buckets, such as ones limited
     * to a single bucket, are still recognised, so only an
     * unknown access key or a wrong secret key fails.
     */
    public function credentialsAreRecognised(): bool
    {
        try {
            $this->client->listBuckets();

            return true;
        } catch (S3Exception $exception) {
            return match ($exception->getAwsErrorCode()) {
                'AccessDenied' => true,
                'InvalidAccessKeyId', 'SignatureDoesNotMatch' => false,
                default => throw $this->refusal($exception),
            };
        }
    }

    /**
     * Run with the admin credentials, which have already been
     * recognised, so a refusal means someone else has it.
     */
    public function availability(): BucketAvailability
    {
        try {
            $this->client->headBucket(['Bucket' => $this->destination->bucket]);

            return BucketAvailability::Ours;
        } catch (S3Exception $exception) {
            return match ($exception->getStatusCode()) {
                403 => BucketAvailability::Taken,
                404 => BucketAvailability::Free,
                default => throw $this->refusal($exception),
            };
        }
    }

    public function hasObjectLock(): bool
    {
        try {
            $configuration = $this->client->getObjectLockConfiguration(['Bucket' => $this->destination->bucket]);
        } catch (S3Exception $exception) {
            if ($exception->getStatusCode() === 404 || $exception->getAwsErrorCode() === 'InvalidBucketState') {
                return false;
            }

            throw $this->refusal($exception);
        }

        return ($configuration['ObjectLockConfiguration']['ObjectLockEnabled'] ?? null) === 'Enabled';
    }

    public function createBucketWithObjectLock(): void
    {
        $this->attempt(fn () => $this->client->createBucket([
            'Bucket' => $this->destination->bucket,
            'ObjectLockEnabledForBucket' => true,
        ]));
    }

    /**
     * Object lock turns on versioning, so even a bucket that looks empty can
     * hold old versions and delete markers, and those have to go first.
     */
    public function deleteUnfinishedBucket(): void
    {
        $pages = $this->attempt(fn () => $this->client->getPaginator('ListObjectVersions', [
            'Bucket' => $this->destination->bucket,
        ]));

        $versions = [];

        foreach ($pages as $page) {
            foreach ([...$page['Versions'] ?? [], ...$page['DeleteMarkers'] ?? []] as $version) {
                $versions[] = ['Key' => $version['Key'], 'VersionId' => $version['VersionId']];
            }
        }

        foreach (array_chunk($versions, 1000) as $chunk) {
            $result = $this->attempt(fn () => $this->client->deleteObjects([
                'Bucket' => $this->destination->bucket,
                'Delete' => ['Objects' => $chunk, 'Quiet' => true],
            ]));

            $failed = $result['Errors'] ?? [];

            if ($failed !== []) {
                throw BackupException::storageRefused(
                    $this->destination->name,
                    "It wouldn’t delete {$failed[0]['Key']}, and said “" . ($failed[0]['Message'] ?? $failed[0]['Code'] ?? 'no reason') . '”.',
                );
            }
        }

        $this->attempt(fn () => $this->client->deleteBucket(['Bucket' => $this->destination->bucket]));
    }

    /**
     * Rules that aren't Guppi's, such as your own, stay.
     */
    public function applyLifecycle(BackupRetention $retention): void
    {
        $theirs = array_values(array_filter(
            $this->lifecycleRules(),
            fn (array $rule) => ! $this->isGuppiRule($rule),
        ));

        $this->attempt(fn () => $this->client->putBucketLifecycleConfiguration([
            'Bucket' => $this->destination->bucket,
            'LifecycleConfiguration' => ['Rules' => [...$theirs, ...LifecycleRule::for($retention)]],
        ]));
    }

    /**
     * Guppi's rules set the retention for every backup in the
     * bucket, so a bucket that has them already belongs
     * to another destination, or another project.
     */
    public function hasGuppiLifecycle(): bool
    {
        return Collection::make($this->lifecycleRules())->contains(fn (array $rule) => $this->isGuppiRule($rule));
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

            throw $this->refusal($exception);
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
     * Run with the upload key. Both requests would be harmless if they
     * succeeded, since the rules are the bucket's own, read with the
     * admin key, and they should both be refused.
     *
     * @param  list<array<string, mixed>>  $currentLifecycleRules
     */
    public function blocksChanges(array $currentLifecycleRules): bool
    {
        return
            $this->isRefused(fn () => $this->client->putBucketLifecycleConfiguration([
                'Bucket' => $this->destination->bucket,
                'LifecycleConfiguration' => ['Rules' => $currentLifecycleRules],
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
     * @return list<array<string, mixed>>
     */
    public function lifecycleRules(): array
    {
        try {
            return $this->client->getBucketLifecycleConfiguration(['Bucket' => $this->destination->bucket])['Rules'] ?? [];
        } catch (S3Exception $exception) {
            if ($exception->getStatusCode() === 404) {
                return [];
            }

            throw $this->refusal($exception);
        }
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

    /**
     * @param  array<string, mixed>  $rule
     */
    private function isGuppiRule(array $rule): bool
    {
        return str_starts_with((string) ($rule['ID'] ?? ''), 'guppi-');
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

            throw $this->refusal($exception);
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

    private function refusal(S3Exception $exception): BackupException
    {
        return BackupException::storageRefused($this->destination->name, $this->reason($exception));
    }

    private function reason(S3Exception $exception): string
    {
        $bucket = $this->destination->bucket;

        return match ($exception->getAwsErrorCode()) {
            'AccessDenied' => 'The credentials are not allowed to do this.',
            'BucketAlreadyExists' => "The bucket name “{$bucket}” is taken.",
            'BucketAlreadyOwnedByYou' => "You already have a bucket called “{$bucket}”.",
            'BucketNotEmpty' => "The bucket “{$bucket}” is not empty.",
            'InvalidAccessKeyId' => 'The access key is not recognised.',
            'InvalidBucketName' => "“{$bucket}” is not a valid bucket name. Use lowercase letters, digits and dashes.",
            'NoSuchBucket' => "There is no bucket called “{$bucket}”.",
            'SignatureDoesNotMatch' => 'The secret key does not belong to the access key.',
            'TooManyBuckets' => 'The project already has as many buckets as it may.',
            default => $this->unexplainedReason($exception),
        };
    }

    private function unexplainedReason(S3Exception $exception): string
    {
        if (($exception->getAwsErrorMessage() ?? '') !== '') {
            return $exception->getAwsErrorMessage();
        }

        if ($exception->getStatusCode() !== null) {
            return "It answered with status {$exception->getStatusCode()} and gave no reason.";
        }

        return $exception->getMessage();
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
            throw $this->refusal($exception);
        }
    }
}
