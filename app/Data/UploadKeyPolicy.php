<?php

declare(strict_types=1);

namespace App\Data;

use App\Settings\BackupRetention;

class UploadKeyPolicy
{
    public static function statementId(): string
    {
        return 'GuppiUploadKeyCannotDeleteOrReconfigure';
    }

    public static function lockLimitStatementId(): string
    {
        return 'GuppiUploadKeyCannotLockForLonger';
    }

    /**
     * @return list<string>
     */
    public static function statementIds(): array
    {
        return [self::statementId(), self::lockLimitStatementId()];
    }

    /**
     * @param  list<string>  $principals
     * @return list<array<string, mixed>>
     */
    public static function statements(string $bucket, array $principals, BackupRetention $retention): array
    {
        $principal = ['AWS' => array_values(array_unique($principals))];

        return [
            [
                'Sid' => self::statementId(),
                'Effect' => 'Deny',
                'Principal' => $principal,
                'Action' => self::deniedActions(),
                'Resource' => ["arn:aws:s3:::{$bucket}", "arn:aws:s3:::{$bucket}/*"],
            ],
            [
                'Sid' => self::lockLimitStatementId(),
                'Effect' => 'Deny',
                'Principal' => $principal,
                'Action' => ['s3:PutObject', 's3:PutObjectRetention'],
                'Resource' => ["arn:aws:s3:::{$bucket}/*"],
                'Condition' => [
                    'NumericGreaterThan' => [
                        's3:object-lock-remaining-retention-days' => (string) self::longestLockDays($retention),
                    ],
                ],
            ],
        ];
    }

    /**
     * Uploading with a lock needs s3:PutObjectRetention, which also lets a key
     * make an existing lock longer. A compliance lock can't be shortened, so
     * a leaked key could lock backups for years, with you paying for them.
     * The extra day covers rounding.
     */
    public static function longestLockDays(BackupRetention $retention): int
    {
        return max($retention->daysToKeep()) + 1;
    }

    public static function principal(string $hetznerProjectId, string $uploadAccessKey): string
    {
        return "arn:aws:iam:::user/p{$hetznerProjectId}:{$uploadAccessKey}";
    }

    /**
     * @return list<string>
     */
    private static function deniedActions(): array
    {
        return [
            's3:DeleteObject',
            's3:DeleteObjectVersion',
            's3:DeleteBucket',
            's3:DeleteBucketPolicy',
            's3:PutBucketPolicy',
            's3:PutLifecycleConfiguration',
            's3:PutBucketObjectLockConfiguration',
            's3:PutBucketVersioning',
            's3:BypassGovernanceRetention',
            's3:PutBucketAcl',
            's3:PutObjectAcl',
            's3:PutObjectLegalHold',
        ];
    }
}
