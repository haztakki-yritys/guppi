<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Contracts\ReportedToUser;
use App\Enums\BackupContent;
use RuntimeException;

class BackupException extends RuntimeException implements ReportedToUser
{
    public static function storageRefused(string $destinationName, string $reason): self
    {
        return new self("“{$destinationName}” refused the request. {$reason}");
    }

    public static function noBackups(string $destinationName, string $content = 'database'): self
    {
        return new self("“{$destinationName}” has no {$content} backups yet.");
    }

    public static function backupNotFound(string $fileName, string $destinationName, string $content = 'database'): self
    {
        return new self("“{$destinationName}” has no {$content} backup called {$fileName}.");
    }

    public static function missingTool(string $tool): self
    {
        return new self("{$tool} is not installed on this machine. Run guppi doctor to see what is missing.");
    }

    public static function keyNotCreated(string $reason): self
    {
        return new self("The backup key could not be created. {$reason}");
    }

    public static function keyFileExists(string $path): self
    {
        return new self("{$path} already exists. Choose another path with --path.");
    }

    public static function decryptionFailed(string $reason): self
    {
        return new self("The backup could not be decrypted. {$reason}");
    }

    public static function restoreFailed(string $reason): self
    {
        return new self("The restore failed. {$reason}");
    }

    public static function intoProductionWithoutPermission(string $environmentName): self
    {
        return new self(
            "Restoring into “{$environmentName}” replaces its data. Pass --into-protected if you really mean to.",
        );
    }

    public static function protectedRestoreNeedsBackup(string $environment): self
    {
        return new self(
            "Name the backup with --backup to restore into “{$environment}” without a terminal. Run guppi backup:list to see them.",
        );
    }

    public static function unsafeArchive(string $member): self
    {
        return new self("The files backup holds “{$member}”, which points outside its volume, so Guppi won’t use it.");
    }

    /**
     * @param  list<string>  $inArchive
     */
    public static function volumeNotInBackup(string $volume, array $inArchive): self
    {
        if ($inArchive === []) {
            return new self('The files backup holds no volumes.');
        }

        $volumes = implode(', ', array_map(fn (string $name) => "“{$name}”", $inArchive));

        return new self("The files backup has no volume called “{$volume}”. It holds {$volumes}.");
    }

    public static function targetVolumeUnknown(string $volume, string $environment): self
    {
        return new self(
            "Guppi can’t tell which volume in “{$environment}” should get “{$volume}”. Name it with --into-volume.",
        );
    }

    public static function intoVolumeNeedsOneVolume(): self
    {
        return new self('--into-volume works with one volume at a time, so choose it with --volume.');
    }

    public static function appNotRestarted(string $environment): self
    {
        return new self(
            "The files were restored, but “{$environment}” did not start again. Run kamal app start for it, or guppi rollback -e {$environment}.",
        );
    }

    public static function volumesShareATarget(): self
    {
        return new self('Two backed up volumes would land in the same volume. Choose one with --volume.');
    }

    /**
     * @param  array<string, string>  $copies
     */
    public static function restoreFailedAfter(string $reason, array $copies): self
    {
        $kept = implode(' ', array_map(
            fn (
                string $volume,
                string $copy,
            ) => "“{$volume}” was already restored, and its old files are kept at {$copy}.",
            array_keys($copies),
            $copies,
        ));

        return new self(trim("{$reason} {$kept}"));
    }

    public static function volumeBelongsToAnotherEnvironment(string $volume, string $environment): self
    {
        return new self(
            "“{$volume}” is “{$environment}”’s volume, and restoring into it from another environment would replace its live files. Run this with -e {$environment} instead.",
        );
    }

    public static function retentionUnreadable(string $reason): self
    {
        return new self("Guppi could not read the retention the server uses, so it changed nothing. {$reason}");
    }

    public static function unknownBackupContent(string $name): self
    {
        $choices = implode(' or ', array_column(BackupContent::cases(), 'value'));

        return new self("Guppi doesn’t back up anything called “{$name}”. Choose {$choices}.");
    }
}
