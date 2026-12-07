<?php

declare(strict_types=1);

namespace App\Commands;

use App\Console\GuppiCommand;
use App\Contracts\ReportedToUser;
use App\Data\StorageKeys;
use App\Enums\BucketAvailability;
use App\Files\SettingsFile;
use App\Services\BucketConnectionService;
use App\Services\BucketService;
use App\Services\SecretService;
use App\Settings\BackupDestination;
use App\Settings\BackupRetention;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Support\Str;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\error;
use function Laravel\Prompts\info;
use function Laravel\Prompts\note;
use function Laravel\Prompts\password;
use function Laravel\Prompts\spin;
use function Laravel\Prompts\text;
use function Laravel\Prompts\warning;

#[Signature('backup:destination {name : A short name for the destination, such as germany} {--region= : The Hetzner location, such as fsn1, nbg1 or hel1} {--endpoint= : The S3 endpoint, which defaults to Hetzner’s for the region} {--bucket= : The bucket name} {--reuse-bucket : Back up to a bucket of yours that already has this name} {--path-style : Use path-style addresses, which some S3 providers other than Hetzner need} {--hetzner-project= : The ID in the Hetzner Console address of the project with the server credentials}')]
#[Description('Add or change where backups are stored, create its bucket and limit the server’s credentials.')]
class BackupDestinationCommand extends GuppiCommand
{
    public function handle(BucketConnectionService $bucketConnectionService, SecretService $secretService): int
    {
        $existing = $this->project()->backups()->destinations->get($this->argument('name'));

        $destination = $this->askForLocation($existing);

        $hadCredentials = $this->hasCredentials($destination, $secretService);

        $askForCredentials = ! $hadCredentials || $this->wantsNewCredentials();

        if ($askForCredentials) {
            $this->explainCredentials($destination);
        }

        if (! $this->checkAdminCredentials($destination, $askForCredentials, $bucketConnectionService, $secretService)) {
            return self::FAILURE;
        }

        $chosen = $this->chooseBucket($destination, $existing?->bucket, $bucketConnectionService);

        if ($chosen === null) {
            return self::FAILURE;
        }

        [$destination, $availability] = $chosen;

        $destination = $destination->withHetznerProjectId($this->askForHetznerProject($destination, $existing));

        if (! $this->checkServerCredentials($destination, $askForCredentials, $bucketConnectionService, $secretService)) {
            return self::FAILURE;
        }

        $bucketService = $bucketConnectionService->asAdmin($destination);

        if ($availability === BucketAvailability::Free && ! $this->createBucket($bucketService)) {
            return self::FAILURE;
        }

        $backupSettingsBefore = $this->project()->settings()['backups'] ?? null;

        $this->save($destination);

        if (! $this->finish($destination, $bucketService, $bucketConnectionService, $secretService)) {
            $this->explainUnfinished($destination, $bucketService, $availability === BucketAvailability::Free, $backupSettingsBefore);

            return self::FAILURE;
        }

        info("Saved “{$destination->name}”. Run guppi backup:install so the server uses it.");

        if ($askForCredentials && $hadCredentials) {
            $this->explainOldCredentials($destination);
        }

        return self::SUCCESS;
    }

    private function askForLocation(?BackupDestination $existing): BackupDestination
    {
        $region = $this->setting(
            'region',
            $existing?->region,
            'Region',
            'fsn1',
            'Hetzner’s are fsn1, hel1 and nbg1. Other providers list theirs next to the bucket’s address.',
        );

        $endpoint = $this->setting(
            'endpoint',
            $existing?->endpoint,
            'Endpoint',
            "https://{$region}.your-objectstorage.com",
            'The address S3 clients connect to, which your provider shows in its S3 settings.',
        );

        return new BackupDestination(
            $this->argument('name'),
            $endpoint,
            $region,
            $existing->bucket ?? '',
            $this->option('path-style') || ($existing->pathStyle ?? false),
        );
    }

    private function setting(string $option, ?string $existing, string $label, string $default, string $hint): string
    {
        $value = $this->option($option) ?? (! $this->input->isInteractive() ? $existing : null);

        return $value ?? text($label, default: $existing ?? $default, required: true, hint: $hint);
    }

    private function wantsNewCredentials(): bool
    {
        return $this->input->isInteractive() && confirm('Replace the saved credentials?', default: false);
    }

    private function hasCredentials(BackupDestination $destination, SecretService $secretService): bool
    {
        $names = [
            $destination->accessKeySecretName(),
            $destination->secretKeySecretName(),
            $destination->uploadAccessKeySecretName(),
            $destination->uploadSecretKeySecretName(),
        ];

        return array_all($names, fn (string $name) => $secretService->find($name) !== null);
    }

    private function explainCredentials(BackupDestination $destination): void
    {
        $names = "Name them “{$this->project()->name()}-backups-admin” and “{$this->project()->name()}-backups-server”, for example.";

        if (! $destination->isHetzner()) {
            note(implode(' ', [
                'Guppi needs two sets of S3 credentials from your storage provider.',
                $names,
                'The bucket admin credentials manage the bucket and stay on this machine.',
                'The server credentials go to the server and should only be able to add backups.',
            ]));

            return;
        }

        note(implode(' ', [
            'Guppi needs two sets of S3 credentials.',
            'Make them in the Hetzner Console, in the project for your backups, under Security, then S3 credentials.',
            $names,
            'The bucket admin credentials manage the bucket and stay on this machine.',
            'The server credentials go to the server, and Guppi limits them so they can only add backups, never delete them.',
            'Hetzner shows each secret key only once, so copy it before you close the dialog.',
        ]));
    }

    private function checkAdminCredentials(
        BackupDestination $destination,
        bool $ask,
        BucketConnectionService $bucketConnectionService,
        SecretService $secretService,
    ): bool {
        while (true) {
            $keys = $ask
                ? $this->askForKeys($destination, 'bucket admin credentials')
                : StorageKeys::admin($destination, $secretService);

            $recognised = spin(
                fn () => $bucketConnectionService->with($destination, $keys)->credentialsAreRecognised(),
                'Checking the bucket admin credentials…',
            );

            if ($recognised) {
                if ($ask) {
                    $this->saveKeys($destination->accessKeySecretName(), $destination->secretKeySecretName(), $keys, $secretService);
                }

                return true;
            }

            error('The bucket admin credentials were not recognised. Check that both keys come from the same set.');

            if (! $this->input->isInteractive()) {
                return false;
            }

            $ask = true;
        }
    }

    private function checkServerCredentials(
        BackupDestination $destination,
        bool $ask,
        BucketConnectionService $bucketConnectionService,
        SecretService $secretService,
    ): bool {
        while (true) {
            $keys = $ask
                ? $this->askForKeys($destination, 'server credentials')
                : StorageKeys::upload($destination, $secretService);

            $problem = $this->serverCredentialsProblem($destination, $keys, $bucketConnectionService, $secretService);

            if ($problem === null) {
                if ($ask) {
                    $this->saveKeys(
                        $destination->uploadAccessKeySecretName(),
                        $destination->uploadSecretKeySecretName(),
                        $keys,
                        $secretService,
                    );
                }

                return true;
            }

            error($problem);

            if (! $this->input->isInteractive()) {
                return false;
            }

            $ask = true;
        }
    }

    private function serverCredentialsProblem(
        BackupDestination $destination,
        StorageKeys $keys,
        BucketConnectionService $bucketConnectionService,
        SecretService $secretService,
    ): ?string {
        if ($keys->accessKey === $secretService->get($destination->accessKeySecretName())) {
            return 'The server credentials have the same access key as the bucket admin credentials, so anyone who broke into the server could delete backups once their lock runs out. Make a separate set for the server.';
        }

        $recognised = spin(
            fn () => $bucketConnectionService->with($destination, $keys)->credentialsAreRecognised(),
            'Checking the server credentials…',
        );

        return $recognised ? null : 'The server credentials were not recognised. Check that both keys come from the same set.';
    }

    private function askForKeys(BackupDestination $destination, string $set): StorageKeys
    {
        return new StorageKeys(
            password(
                "Access key for the {$set}",
                required: true,
                hint: $destination->isHetzner()
                    ? 'In the Hetzner Console, under Security, then S3 credentials.'
                    : 'From the S3 credentials you made with your storage provider.',
            ),
            password(
                "Secret key for the {$set}",
                required: true,
                hint: $destination->isHetzner()
                    ? 'Hetzner shows the secret key only once, when the credentials are made.'
                    : 'It was made together with the access key.',
            ),
        );
    }

    private function saveKeys(
        string $accessKeySecretName,
        string $secretKeySecretName,
        StorageKeys $keys,
        SecretService $secretService,
    ): void {
        $secretService->put($accessKeySecretName, $keys->accessKey);

        $secretService->put($secretKeySecretName, $keys->secretKey);
    }

    /**
     * @return array{BackupDestination, BucketAvailability}|null
     */
    private function chooseBucket(
        BackupDestination $destination,
        ?string $existingBucket,
        BucketConnectionService $bucketConnectionService,
    ): ?array {
        $name = $this->setting('bucket', $existingBucket, 'Bucket', '', 'Guppi creates it if it doesn’t exist. Bucket names are shared by everyone on the same storage, so pick one unlikely to be taken.');

        while (true) {
            $candidate = $destination->withBucket($name);

            $bucketService = $bucketConnectionService->asAdmin($candidate);

            $availability = spin(fn () => $bucketService->availability(), "Checking “{$name}”…");

            $problem = $this->bucketProblem($bucketService, $availability, $existingBucket);

            if ($problem === null) {
                return [$candidate, $availability];
            }

            if (! $this->input->isInteractive()) {
                error("{$problem} Choose another name with --bucket.");

                return null;
            }

            warning($problem);

            $name = text('Bucket', default: $this->suggestedBucketName($name), required: true);
        }
    }

    private function bucketProblem(
        BucketService $bucketService,
        BucketAvailability $availability,
        ?string $existingBucket,
    ): ?string {
        $bucket = $bucketService->destination->bucket;

        return match ($availability) {
            BucketAvailability::Free => null,
            BucketAvailability::Taken => "The bucket name “{$bucket}” is taken.",
            BucketAvailability::Ours => $this->ownBucketProblem($bucketService, $existingBucket),
        };
    }

    /**
     * Guppi sets a bucket’s retention for every backup in it,
     * so a bucket that isn’t this destination’s already is
     * only used when you say so, and never shared.
     */
    private function ownBucketProblem(BucketService $bucketService, ?string $existingBucket): ?string
    {
        $bucket = $bucketService->destination->bucket;

        if (! spin(fn () => $bucketService->hasObjectLock(), 'Checking its object lock…')) {
            return "You already have a bucket called “{$bucket}”, but it has no object lock, and every backup is uploaded with a lock. Object lock can only be turned on when a bucket is created.";
        }

        if ($bucket === $existingBucket) {
            return null;
        }

        if (spin(fn () => $bucketService->hasGuppiLifecycle(), 'Checking its rules…')) {
            return "You already have a bucket called “{$bucket}”, and it holds Guppi’s retention rules for other backups. Destinations can’t share a bucket, because each one sets the retention for everything in it.";
        }

        if ($this->option('reuse-bucket')) {
            return null;
        }

        if (! $this->input->isInteractive()) {
            return "You already have a bucket called “{$bucket}”. Pass --reuse-bucket to back up there.";
        }

        $reuse = confirm(
            "You already have a bucket called “{$bucket}”. Back up there?",
            default: false,
            hint: 'Guppi sets its object lock retention and adds its own lifecycle rules, keeping any others.',
        );

        return $reuse ? null : 'Choose a name for a new bucket.';
    }

    private function suggestedBucketName(string $taken): string
    {
        $year = (string) CarbonImmutable::now()->year;

        if (! str_ends_with($taken, "-{$year}")) {
            return "{$taken}-{$year}";
        }

        return "{$taken}-" . Str::lower(Str::random(4));
    }

    private function askForHetznerProject(BackupDestination $destination, ?BackupDestination $existing): ?string
    {
        $projectId = $this->option('hetzner-project') ?? $existing?->hetznerProjectId;

        if ($projectId !== null || ! $destination->isHetzner() || ! $this->input->isInteractive()) {
            return $projectId;
        }

        return text(
            'Hetzner project ID',
            required: true,
            hint: 'The number in the Hetzner Console address of the project that holds the server credentials.',
        );
    }

    private function createBucket(BucketService $bucketService): bool
    {
        $bucket = $bucketService->destination->bucket;

        if ($this->input->isInteractive() && ! confirm("Create the bucket “{$bucket}” with object lock?")) {
            warning('No bucket was created. The credentials are saved for next time.');

            return false;
        }

        spin(fn () => $bucketService->createBucketWithObjectLock(), "Creating {$bucket}…");

        return true;
    }

    private function save(BackupDestination $destination): void
    {
        new SettingsFile($this->project())->update(function (array $settings) use ($destination) {
            $settings['backups']['destinations'][$destination->name] = $destination->toSettings();

            return $settings;
        });
    }

    private function finish(
        BackupDestination $destination,
        BucketService $bucketService,
        BucketConnectionService $bucketConnectionService,
        SecretService $secretService,
    ): bool {
        $retention = $this->project()->backups()->retention;

        try {
            $locked = spin(function () use ($bucketService, $retention) {
                $bucketService->applyLifecycle($retention);

                return $bucketService->applyObjectLock($retention);
            }, 'Applying the retention…');

            if (! $locked) {
                error(
                    "“{$destination->bucket}” has no object lock, and every backup is uploaded with a lock, so uploads there would fail. Object lock can only be turned on when a bucket is created, so choose a new bucket name.",
                );

                return false;
            }

            return $this->limitServerCredentials($destination, $bucketService, $bucketConnectionService, $secretService);
        } catch (ReportedToUser $problem) {
            error($problem->getMessage());

            return false;
        }
    }

    private function limitServerCredentials(
        BackupDestination $destination,
        BucketService $bucketService,
        BucketConnectionService $bucketConnectionService,
        SecretService $secretService,
    ): bool {
        if ($destination->hetznerProjectId === null) {
            warning(
                "Without a Hetzner project ID, Guppi cannot limit the server credentials, so they can still change the rules of “{$destination->bucket}”.",
            );

            return true;
        }

        $retention = $this->project()->backups()->retention;

        spin(fn () => $bucketService->limitUploadKey(
            $destination->hetznerProjectId,
            $secretService->get($destination->uploadAccessKeySecretName()),
            $retention,
        ), 'Limiting the server credentials…');

        $uploadBucketService = $bucketConnectionService->asUploader($destination);

        $limited = spin(
            fn () => $uploadBucketService->blocksChanges($bucketService->lifecycleRules()),
            'Checking the limit works…',
        );

        if (! $limited) {
            error(
                "The bucket policy was saved, but “{$destination->bucket}” still lets the server credentials change its rules or delete files. Check the policy in the Hetzner Console.",
            );

            return false;
        }

        info('The server credentials can add backups, but cannot delete them or change the bucket.');

        $this->warnUnlessLocksAreLimited($uploadBucketService, $retention);

        return true;
    }

    private function warnUnlessLocksAreLimited(BucketService $uploadBucketService, BackupRetention $retention): void
    {
        if (! spin(fn () => $uploadBucketService->blocksLongerLocks($retention), 'Checking locks are limited…')) {
            warning(
                'The bucket accepted a lock longer than your retention from the server credentials, so if they leaked, backups could stay locked for longer than you want. Check the bucket policy in the Hetzner Console.',
            );
        }
    }

    /**
     * @param  array<string, mixed>|null  $backupSettingsBefore
     */
    private function explainUnfinished(
        BackupDestination $destination,
        BucketService $bucketService,
        bool $created,
        ?array $backupSettingsBefore,
    ): void {
        $rerun = "guppi backup:destination {$destination->name}";

        if (! $created) {
            warning("“{$destination->name}” is saved in guppi.yml but not ready for backups yet. Fix the problem above, then run {$rerun} again to finish.");

            return;
        }

        warning("The bucket “{$destination->bucket}” was created and saved as “{$destination->name}” in guppi.yml, but it is not ready for backups yet. Fix the problem above, then run {$rerun} again to finish.");

        if (! $this->input->isInteractive() || ! confirm("Delete “{$destination->bucket}” instead, while it is still empty?", default: false)) {
            return;
        }

        try {
            spin(fn () => $bucketService->deleteUnfinishedBucket(), "Deleting {$destination->bucket}…");
        } catch (ReportedToUser $problem) {
            error("{$problem->getMessage()} “{$destination->bucket}” stays saved in guppi.yml, so run {$rerun} again to finish it.");

            return;
        }

        new SettingsFile($this->project())->update(function (array $settings) use ($backupSettingsBefore) {
            if ($backupSettingsBefore === null) {
                unset($settings['backups']);
            } else {
                $settings['backups'] = $backupSettingsBefore;
            }

            return $settings;
        });

        info("Deleted “{$destination->bucket}” and put guppi.yml back as it was.");
    }

    /**
     * The server keeps uploading with the old server credentials
     * until backup:install gives it the new ones.
     */
    private function explainOldCredentials(BackupDestination $destination): void
    {
        $where = $destination->isHetzner() ? 'in the Hetzner Console' : 'with your storage provider';

        note("Once guppi backup:install has moved the server to the new credentials, delete the old ones {$where}, so they stop working everywhere.");
    }
}
