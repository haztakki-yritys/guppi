<?php

declare(strict_types=1);

namespace App\Data;

use App\Settings\BackupRetention;

class LifecycleRule
{
    /**
     * Object lock turns on versioning, so an expired backup only gets a
     * delete marker. The noncurrent version rule and the delete marker
     * rule are what actually remove it once its lock runs out.
     *
     * @return list<array<string, mixed>>
     */
    public static function for(BackupRetention $retention): array
    {
        $rules = [];

        foreach ($retention->daysToKeep() as $copy => $days) {
            $rules[] = [
                'ID' => "guppi-{$copy}",
                'Prefix' => "{$copy}/",
                'Status' => 'Enabled',
                'Expiration' => ['Days' => $days],
                'NoncurrentVersionExpiration' => ['NoncurrentDays' => 1],
            ];
        }

        $rules[] = [
            'ID' => 'guppi-clean-up',
            'Prefix' => '',
            'Status' => 'Enabled',
            'Expiration' => ['ExpiredObjectDeleteMarker' => true],
            'AbortIncompleteMultipartUpload' => ['DaysAfterInitiation' => 1],
        ];

        return $rules;
    }
}
