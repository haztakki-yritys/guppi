<?php

declare(strict_types=1);

namespace App\Commands;

use App\Console\GuppiCommand;
use App\Files\SettingsFile;
use App\Services\BucketConnectionService;
use App\Services\BucketService;
use App\Services\SecretService;
use App\Settings\BackupDestination;
use App\Settings\BackupRetention;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\error;
use function Laravel\Prompts\info;
use function Laravel\Prompts\note;
use function Laravel\Prompts\password;
use function Laravel\Prompts\spin;
use function Laravel\Prompts\text;
use function Laravel\Prompts\warning;

#[Signature('backup:destination {name : A short name for the destination, such as germany} {--region= : The Hetzner location, such as fsn1, nbg1 or hel1} {--endpoint= : The S3 endpoint, which defaults to Hetzner’s for the region} {--bucket= : The bucket name} {--path-style : Use path-style addresses, which some S3 providers other than Hetzner need} {--hetzner-project= : The ID in the Hetzner Console address of the project with the upload key}')]
#[Description('Add or change where backups are stored, create its bucket and limit the server’s key.')]
class BackupDestinationCommand extends GuppiCommand
{
    public function handle(SecretService $secrets, BucketConnectionService $storages): int
    {
        $destination = $this->askForDestination(
            $this->project()->backups()->destinations->get($this->argument('name')),
        );

        $this->askForKeys($destination, $secrets);

        $storage = $storages->asAdmin($destination);

        if (! $this->ensureBucketExists($storage)) {
            return self::FAILURE;
        }

        $retention = $this->project()->backups()->retention;

        $locked = spin(function () use ($storage, $retention) {
            $storage->applyLifecycle($retention);

            return $storage->applyObjectLock($retention);
        }, 'Applying the retention…');

        if (! $locked) {
            error(
                "“{$destination->bucket}” was created without object lock, and every backup is uploaded with a lock, so uploads there would fail. Object lock can only be turned on when a bucket is created, so choose a new bucket name.",
            );

            return self::FAILURE;
        }

        if (! $this->limitUploadKey($destination, $storage, $storages, $secrets)) {
            return self::FAILURE;
        }

        new SettingsFile($this->project())->update(function (array $settings) use ($destination) {
            $settings['backups']['destinations'][$destination->name] = $destination->toSettings();

            return $settings;
        });

        info("Saved “{$destination->name}”. Run guppi backup:install so the server uses it.");

        return self::SUCCESS;
    }

    private function askForDestination(?BackupDestination $existing): BackupDestination
    {
        $region = $this->setting('region', $existing?->region, 'Region', 'fsn1');

        $endpoint = $this->setting(
            'endpoint',
            $existing?->endpoint,
            'Endpoint',
            "https://{$region}.your-objectstorage.com",
        );

        $bucket = $this->setting('bucket', $existing?->bucket, 'Bucket', '');

        $destination = new BackupDestination(
            $this->argument('name'),
            $endpoint,
            $region,
            $bucket,
            $this->option('path-style') || ($existing->pathStyle ?? false),
        );

        $projectId = $this->option('hetzner-project') ?? $existing?->hetznerProjectId;

        if ($projectId === null && $destination->isHetzner() && $this->input->isInteractive()) {
            $projectId = text(
                'Hetzner project ID',
                required: true,
                hint: 'The number in the Hetzner Console address of the project that holds the upload key.',
            );
        }

        return new BackupDestination(
            $destination->name,
            $endpoint,
            $region,
            $bucket,
            $destination->pathStyle,
            $projectId,
        );
    }

    private function setting(string $option, ?string $existing, string $label, string $default): string
    {
        $value = $this->option($option) ?? (! $this->input->isInteractive() ? $existing : null);

        return $value ?? text($label, default: $existing ?? $default, required: true);
    }

    private function askForKeys(BackupDestination $destination, SecretService $secrets): void
    {
        $hasKeys =
            $secrets->find($destination->accessKeySecretName()) !== null
            && $secrets->find($destination->uploadAccessKeySecretName()) !== null;

        if ($hasKeys && (! $this->input->isInteractive() || ! confirm('Replace the saved keys?', default: false))) {
            return;
        }

        note(
            'Use two keys. The admin key stays on this machine and manages the bucket. The upload key goes to the server and can only add backups.',
        );

        $secrets->put($destination->accessKeySecretName(), password('Admin access key', required: true));
        $secrets->put($destination->secretKeySecretName(), password('Admin secret key', required: true));
        $secrets->put($destination->uploadAccessKeySecretName(), password('Upload access key', required: true));
        $secrets->put($destination->uploadSecretKeySecretName(), password('Upload secret key', required: true));

        if ($hasKeys) {
            note('Delete the old keys in the Hetzner Console, so they stop working everywhere.');
        }
    }

    private function ensureBucketExists(BucketService $storage): bool
    {
        if (spin(fn () => $storage->bucketExists(), "Checking {$storage->destination->bucket}…")) {
            return true;
        }

        if (! confirm("Create the bucket “{$storage->destination->bucket}” with object lock?")) {
            warning('Nothing was saved.');

            return false;
        }

        spin(fn () => $storage->createBucketWithObjectLock(), "Creating {$storage->destination->bucket}…");

        return true;
    }

    private function limitUploadKey(
        BackupDestination $destination,
        BucketService $storage,
        BucketConnectionService $storages,
        SecretService $secrets,
    ): bool {
        $uploadKey = $secrets->get($destination->uploadAccessKeySecretName());

        if ($uploadKey === $secrets->get($destination->accessKeySecretName())) {
            error(
                'The upload key is the admin key, so anyone who breaks into the server could delete backups once their lock runs out. Create a separate upload key.',
            );

            return false;
        }

        if ($destination->hetznerProjectId === null) {
            warning(
                "Without a Hetzner project ID, Guppi cannot limit the upload key, so it can still change the rules of “{$destination->bucket}”.",
            );

            return true;
        }

        $retention = $this->project()->backups()->retention;

        spin(fn () => $storage->limitUploadKey(
            $destination->hetznerProjectId,
            $uploadKey,
            $retention,
        ), 'Limiting the upload key…');

        $uploads = $storages->asUploader($destination);

        $limited = spin(fn () => $uploads->blocksChanges($retention), 'Checking the limit works…');

        if (! $limited) {
            error(
                "The bucket policy was saved, but “{$destination->bucket}” still lets the upload key change its rules or delete files. Check the policy in the Hetzner Console, then run this again.",
            );

            return false;
        }

        info('The upload key can add backups, but cannot delete them or change the bucket.');

        $this->warnUnlessLocksAreLimited($uploads, $retention);

        return true;
    }

    private function warnUnlessLocksAreLimited(BucketService $uploads, BackupRetention $retention): void
    {
        if (! spin(fn () => $uploads->blocksLongerLocks($retention), 'Checking locks are limited…')) {
            warning(
                'The bucket accepted a lock longer than your retention from the upload key, so a leaked upload key could keep backups locked for longer than you want. Check the bucket policy in the Hetzner Console.',
            );
        }
    }
}
