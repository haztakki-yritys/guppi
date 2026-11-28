<?php

declare(strict_types=1);

use App\Data\Project;
use App\Services\BucketConnectionService;
use App\Services\SecretService;
use Aws\CommandInterface;
use Aws\MockHandler;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use Carbon\CarbonImmutable;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Yaml\Yaml;

beforeEach(function () {
    $this->project = useProjectOnDisk(exampleSettings());

    writeSecrets($this->project, [
        'BACKUP_GERMANY_ACCESS_KEY' => 'access',
        'BACKUP_GERMANY_SECRET_KEY' => 'secret',
        'BACKUP_GERMANY_UPLOAD_ACCESS_KEY' => 'upload-access',
        'BACKUP_GERMANY_UPLOAD_SECRET_KEY' => 'upload-secret',
        'ALERT_FROM' => 'system@example.com',
        'ALERT_SMTP_URL' => 'smtps://smtp.example.com:465',
        'ALERT_SMTP_USERNAME' => 'api_token',
        'ALERT_SMTP_PASSWORD' => 'smtp-password',
        'BACKUP_PRIVATE_KEY_FILE' => '/keys/backups.txt',
    ]);

    $this->storage = new MockHandler;

    App::instance(
        BucketConnectionService::class,
        new BucketConnectionService(App::make(SecretService::class), $this->storage),
    );
});

/**
 * @param  list<string>  $keys
 * @param  list<array<string, mixed>>  $extraVersions
 */
function listedObjects(array $keys, array $extraVersions = []): Result
{
    $versions = array_map(
        fn (string $key, int $index) => [
            'Key' => $key,
            'VersionId' => "original-{$index}",
            'Size' => 5 * 1024 * 1024,
            'LastModified' => CarbonImmutable::parse('2026-11-27 13:00:00 UTC')->subHours($index),
        ],
        $keys,
        array_keys($keys),
    );

    return new Result(['Versions' => [...$versions, ...$extraVersions]]);
}

it('installs the script, its settings and its timers', function () {
    fakeServer(['*ssh*' => '']);

    $this->storage->append(new Result);

    $this
        ->artisan('backup:install')
        ->expectsOutputToContain('Backups are installed and scheduled.')
        ->assertSuccessful();

    Process::assertRan(
        fn ($process) => (
            str_contains(end($process->command), "'/etc/guppi/backup.env'")
            && str_contains((string) $process->input, "MYSQL_CONTAINER='app-mysql'")
            && str_contains($process->input, "BACKUP_VOLUMES='app-storage'")
            && str_contains($process->input, "BACKUP_PUBLIC_KEY='age1examplepublickey'")
            && str_contains($process->input, "BACKUP_DESTINATIONS='GERMANY'")
            && str_contains($process->input, "RCLONE_CONFIG_GERMANY_ACCESS_KEY_ID='upload-access'")
            && str_contains($process->input, "ALERT_RECIPIENTS='ops@example.com'")
        ),
    );

    Process::assertRan(
        fn ($process) => (
            str_contains(end($process->command), "'/etc/systemd/system/guppi-backup-files.timer'")
            && str_contains($process->input, 'OnCalendar=*-*-* 03:00:00')
        ),
    );

    Process::assertRan(fn ($process) => str_contains(
        end($process->command),
        "'enable' '--now' 'guppi-backup-database.timer'",
    ));
});

it('connects to production for backups whatever the default environment is', function () {
    fakeServer(['*ssh*' => '']);

    $this->storage->append(new Result);

    $this->artisan('backup:install')->assertSuccessful();

    Process::assertRan(fn ($process) => $process->command === ['kamal', 'config']);
});

it('keeps the upload key’s lock limit long enough for the server’s current retention', function () {
    fakeServer([
        '*grep*BACKUP_KEEP_*' => "BACKUP_KEEP_HOURLY_DAYS='2'\nBACKUP_KEEP_DAILY_DAYS='14'\nBACKUP_KEEP_MONTHLY_DAYS='730'\n",
        '*ssh*' => '',
    ]);

    $policy = null;

    $this->storage->append(
        new Result(['Policy' => json_encode([
            'Version' => '2012-10-17',
            'Statement' => [
                [
                    'Sid' => 'GuppiUploadKeyCannotDeleteOrReconfigure',
                    'Principal' => ['AWS' => ['arn:aws:iam:::user/p1234:upload']],
                ],
            ],
        ])]),
        function (CommandInterface $command) use (&$policy) {
            $policy = json_decode($command['Policy'], true);

            return new Result;
        },
    );

    $this->artisan('backup:install')->assertSuccessful();

    expect($policy['Statement'][1]['Condition']['NumericGreaterThan'])->toBe([
        's3:object-lock-remaining-retention-days' => '731',
    ]);
});

it('shows how the latest backups went', function () {
    fakeServer([
        '*backup-database.json*' => json_encode([
            'backed_up' => 'database',
            'result' => 'succeeded',
            'finished_at' => '2026-11-27T13:00:00Z',
            'file' => 'app-database.sql.zst.age',
            'size' => 5_242_880,
            'failed_destinations' => [],
        ]),
        '*backup-files.json*' => json_encode([
            'backed_up' => 'files',
            'result' => 'partial',
            'finished_at' => '2026-11-27T03:00:00Z',
            'file' => 'app-files.tar.zst.age',
            'size' => 1_048_576,
            'failed_destinations' => ['FINLAND'],
        ]),
        '*list-timers*' => json_encode([[
            'unit' => 'guppi-backup-database.timer',
            'next' => 1_795_788_000_000_000,
            'last' => null,
        ]]),
    ]);

    $this
        ->artisan('backup:status')
        ->expectsOutputToContain('Not uploaded to FINLAND')
        ->assertFailed();
});

it('prints the journal when a backup fails', function () {
    fakeServer([
        '*systemctl*start*--wait*' => Process::result(exitCode: 1),
        '*journalctl*' => 'mysqldump stopped before the end of the database.',
    ]);

    $this
        ->artisan('backup:run', ['--no-interaction' => true])
        ->expectsOutputToContain('mysqldump stopped before the end of the database.')
        ->assertFailed();
});

it('changes the retention and applies it to every bucket', function () {
    fakeServer(['*grep*BACKUP_KEEP_*' => Process::result(exitCode: 2)]);

    $policy = null;

    $this->storage->append(
        new Result(['Policy' => json_encode([
            'Version' => '2012-10-17',
            'Statement' => [
                [
                    'Sid' => 'GuppiUploadKeyCannotDeleteOrReconfigure',
                    'Principal' => ['AWS' => ['arn:aws:iam:::user/p1234:upload']],
                ],
            ],
        ])]),
        function (CommandInterface $command) use (&$policy) {
            $policy = json_decode($command['Policy'], true);

            return new Result;
        },
        new Result,
        new Result,
    );

    $this
        ->artisan('backup:retention', [
            '--hourly' => 3,
            '--daily' => 30,
            '--monthly' => 730,
            '--no-interaction' => true,
        ])
        ->expectsOutputToContain('“germany” keeps backups for the new times.')
        ->assertSuccessful();

    expect(Yaml::parseFile($this->project->settingsPath())['backups']['retention'])
        ->toBe(['hourly' => 3, 'daily' => 30, 'monthly' => 730])
        ->and($policy['Statement'][1]['Principal'])
        ->toBe(['AWS' => ['arn:aws:iam:::user/p1234:upload']])
        ->and($policy['Statement'][1]['Condition']['NumericGreaterThan'])
        ->toBe(['s3:object-lock-remaining-retention-days' => '731'])
        ->and($this->storage->count())
        ->toBe(0);
});

it('explains that uploads fail when a bucket has no object lock', function () {
    fakeServer(['*grep*BACKUP_KEEP_*' => Process::result(exitCode: 2)]);

    $this->storage->append(
        new Result,
        new Result,
        fn (CommandInterface $command) => new S3Exception('Object Lock configuration does not exist', $command, [
            'code' => 'InvalidBucketState',
            'response' => null,
        ]),
    );

    $this
        ->artisan('backup:retention', ['--no-interaction' => true])
        ->expectsOutputToContain('its bucket has no object lock, so uploads there fail')
        ->assertSuccessful();
});

it('lists the newest backups first', function () {
    $this->storage->append(listedObjects([
        'hourly/database/app-database-20261127T130000Z.sql.zst.age',
        'daily/files/app-files-20261127T030000Z.tar.zst.age',
    ]));

    $this
        ->artisan('backup:list', ['what' => 'database', '--no-interaction' => true])
        ->expectsOutputToContain(
            '│ app-database-20261127T130000Z.sql.zst.age │ hourly  │ 5 MB │ 1 hour ago (27 Nov, 13:00) │',
        )
        ->doesntExpectOutputToContain('app-files')
        ->assertSuccessful();
});

it('refuses to restore into a protected environment without permission', function () {
    $this
        ->artisan('backup:restore', ['-e' => 'production', '--no-interaction' => true])
        ->expectsOutputToContain('Pass --into-protected if you really mean to.')
        ->assertFailed();
});

it('checks a backup is whole before restoring it into an environment', function () {
    $this->storage->append(listedObjects(['hourly/database/app-database-20261127T130000Z.sql.zst.age']), new Result);

    fakeServer([
        '*command -v*' => '/usr/bin/age',
        "'age' '--decrypt'*" => '',
        "'zstd' '--test'*" => '',
        '*tail -c 200*' => '-- Dump completed on 2026-11-27 13:00:00',
        '*before-restore*' => '',
        "'bash' '-c'*" => '',
    ]);

    $this
        ->artisan('backup:restore', ['-e' => 'qa', '--force' => true, '--no-interaction' => true])
        ->expectsOutputToContain('“qa” now has the data from app-database-20261127T130000Z.sql.zst.age.')
        ->expectsOutputToContain('kept on the server at /var/lib/guppi/before-restore/qa-20261127T140000Z.sql.zst')
        ->assertSuccessful();

    Process::assertRan(
        fn ($process) => $process->command[0] === 'age' && in_array('/keys/backups.txt', $process->command, true),
    );

    Process::assertRan(
        fn ($process) => (
            $process->command[0] === 'bash'
            && str_contains($process->command[2], 'zstd --decompress --stdout')
            && str_contains($process->command[2], 'app-mysql')
        ),
    );
});

it('refuses to restore a backup that stops part way', function () {
    $this->storage->append(listedObjects(['hourly/database/app-database-20261127T130000Z.sql.zst.age']), new Result);

    fakeServer([
        '*command -v*' => '/usr/bin/age',
        "'age' '--decrypt'*" => '',
        "'zstd' '--test'*" => '',
        '*tail -c 200*' => 'INSERT INTO `orders` VALUES (1',
    ]);

    $this
        ->artisan('backup:restore', ['-e' => 'qa', '--force' => true, '--no-interaction' => true])
        ->expectsOutputToContain('The backup stops before the end of the database.')
        ->assertFailed();

    Process::assertNotRan(fn ($process) => str_contains(implode(' ', $process->command), 'app-mysql'));
});

it('restores the first version of a backup, not one written over it later', function () {
    $this->storage->append(
        listedObjects(['hourly/database/app-database-20261127T130000Z.sql.zst.age'], [[
            'Key' => 'hourly/database/app-database-20261127T130000Z.sql.zst.age',
            'VersionId' => 'tampered',
            'Size' => 10,
            'LastModified' => CarbonImmutable::parse('2026-11-27 13:30:00 UTC'),
        ]]),
        function (CommandInterface $command) {
            expect($command['VersionId'])->toBe('original-0');

            return new Result;
        },
    );

    fakeServer([
        '*command -v*' => '/usr/bin/age',
        "'age' '--decrypt'*" => '',
        "'zstd' '--test'*" => '',
        '*tail -c 200*' => '-- Dump completed',
        '*before-restore*' => '',
        "'bash' '-c'*" => '',
    ]);

    $this->artisan('backup:restore', ['-e' => 'qa', '--force' => true, '--no-interaction' => true])->assertSuccessful();
});

it('creates a missing bucket and limits what the upload key can do', function () {
    $policy = null;

    $this->storage->append(
        fn (CommandInterface $command) => new S3Exception('Not found', $command, [
            'code' => 'NotFound',
            'response' => new Response(404),
        ]),
        function (CommandInterface $command) {
            expect($command['ObjectLockEnabledForBucket'])->toBeTrue()->and($command['Bucket'])->toBe('other-backups');

            return new Result;
        },
        new Result,
        new Result,
        new Result(['Policy' => json_encode([
            'Version' => '2012-10-17',
            'Statement' => [['Sid' => 'TheirOwnRule', 'Effect' => 'Allow']],
        ])]),
        function (CommandInterface $command) use (&$policy) {
            $policy = json_decode($command['Policy'], true);

            return new Result;
        },
        fn (CommandInterface $command) => new S3Exception('Denied', $command, [
            'code' => 'AccessDenied',
            'response' => new Response(403),
        ]),
        fn (CommandInterface $command) => new S3Exception('Denied', $command, [
            'code' => 'AccessDenied',
            'response' => new Response(403),
        ]),
        function (CommandInterface $command) {
            expect($command->getName())->toBe('PutObjectRetention');

            return new S3Exception('Denied', $command, [
                'code' => 'AccessDenied',
                'response' => new Response(403),
            ]);
        },
    );

    $this
        ->artisan('backup:destination', [
            'name' => 'finland',
            '--region' => 'hel1',
            '--bucket' => 'other-backups',
            '--hetzner-project' => '1234',
        ])
        ->expectsQuestion('Endpoint', 'https://hel1.your-objectstorage.com')
        ->expectsQuestion('Admin access key', 'finland-admin')
        ->expectsQuestion('Admin secret key', 'finland-admin-secret')
        ->expectsQuestion('Upload access key', 'finland-upload')
        ->expectsQuestion('Upload secret key', 'finland-upload-secret')
        ->expectsConfirmation('Create the bucket “other-backups” with object lock?', 'yes')
        ->expectsOutputToContain('The upload key can add backups, but cannot delete them or change the bucket.')
        ->doesntExpectOutputToContain('a leaked upload key could keep backups locked')
        ->expectsOutputToContain('Saved “finland”.')
        ->assertSuccessful();

    expect($policy['Statement'][0]['Sid'])
        ->toBe('TheirOwnRule')
        ->and($policy['Statement'][1]['Principal'])
        ->toBe(['AWS' => ['arn:aws:iam:::user/p1234:finland-upload']])
        ->and($policy['Statement'][1]['Action'])
        ->toContain('s3:DeleteObjectVersion', 's3:PutLifecycleConfiguration', 's3:PutBucketPolicy')
        ->and($policy['Statement'][2]['Condition'])
        ->toBe(['NumericGreaterThan' => ['s3:object-lock-remaining-retention-days' => '366']])
        ->and(Project::fromFile($this->project->settingsPath())->backups()->destination('finland')->hetznerProjectId)
        ->toBe('1234')
        ->and(new SecretService($this->project)->get('BACKUP_FINLAND_UPLOAD_SECRET_KEY'))
        ->toBe('finland-upload-secret');
});

it('fails when the upload key can still change the bucket', function () {
    $this->storage->append(
        new Result,
        new Result,
        new Result,
        fn (CommandInterface $command) => new S3Exception('No policy', $command, [
            'code' => 'NoSuchBucketPolicy',
            'response' => new Response(404),
        ]),
        new Result,
        new Result,
    );

    writeSecrets($this->project, [
        'BACKUP_GERMANY_ACCESS_KEY' => 'access',
        'BACKUP_GERMANY_SECRET_KEY' => 'secret',
        'BACKUP_GERMANY_UPLOAD_ACCESS_KEY' => 'upload-access',
        'BACKUP_GERMANY_UPLOAD_SECRET_KEY' => 'upload-secret',
    ]);

    $this
        ->artisan('backup:destination', [
            'name' => 'germany',
            '--hetzner-project' => '1234',
            '--no-interaction' => true,
        ])
        ->expectsOutputToContain('still lets the upload key change its rules or delete files')
        ->assertFailed();
});

it('refuses a destination name that could reach the server’s shell', function () {
    $this
        ->artisan('backup:destination', [
            'name' => 'a;rm',
            '--region' => 'fsn1',
            '--bucket' => 'b',
            '--endpoint' => 'https://fsn1.your-objectstorage.com',
        ])
        ->expectsOutputToContain('named with letters, digits, dashes and underscores')
        ->assertFailed();
});

it('saves who gets backup alerts', function () {
    $this->artisan('backup:alerts', ['emails' => ['one@example.com', 'two@example.com']])->assertSuccessful();

    expect(Project::fromFile($this->project->settingsPath())->backups()->alertRecipients)->toBe([
        'one@example.com',
        'two@example.com',
    ]);
});

it('creates a backup key and saves the public half in guppi.yml', function () {
    $settings = exampleSettings();

    unset($settings['backups']['public_key']);

    $project = useProjectOnDisk($settings);

    Process::fake([
        '*command -v age-keygen*' => '/usr/bin/age-keygen',
        "'age-keygen'*" => Process::result(errorOutput: 'Public key: age1newpublickey'),
    ]);

    $this
        ->artisan('backup:key', ['--path' => "{$project->root}/key.txt"])
        ->expectsOutputToContain('Store a copy in your password manager')
        ->assertSuccessful();

    expect(Yaml::parseFile($project->settingsPath())['backups']['public_key'])
        ->toBe('age1newpublickey')
        ->and(new SecretService($project)->get('BACKUP_PRIVATE_KEY_FILE'))
        ->toBe("{$project->root}/key.txt");
});

it('needs a named backup to restore into a protected environment without a terminal', function () {
    $this->storage->append(listedObjects(['hourly/database/app-database-20261127T130000Z.sql.zst.age']));

    $this
        ->artisan('backup:restore', [
            '-e' => 'production',
            '--into-protected' => true,
            '--force' => true,
            '--no-interaction' => true,
        ])
        ->expectsOutputToContain('Name the backup with --backup')
        ->assertFailed();
});

it('asks for the mail settings alerts need the first time', function () {
    writeSecrets($this->project, []);

    $this
        ->artisan('backup:alerts', ['emails' => ['ops@example.com']])
        ->expectsQuestion('Send alerts from', 'system@example.com')
        ->expectsQuestion('SMTP server', 'smtps://smtp.example.com:465')
        ->expectsQuestion('SMTP username', 'api_token')
        ->expectsQuestion('SMTP password', 'smtp-password')
        ->assertSuccessful();

    expect(new SecretService($this->project)->get('ALERT_SMTP_PASSWORD'))->toBe('smtp-password');
});

it('refuses alert addresses that are not email addresses', function () {
    $this
        ->artisan('backup:alerts', ['emails' => ['nope']])
        ->expectsOutputToContain('Use valid email addresses')
        ->assertFailed();
});

it('turns alert emails off', function () {
    $this->artisan('backup:alerts', ['--none' => true])->assertSuccessful();

    expect(Yaml::parseFile($this->project->settingsPath())['backups']['alerts'])->toBe([]);
});

it('asks which environment to back up the first time it installs', function () {
    $settings = exampleSettings();

    unset($settings['backups']['environment']);

    $project = useProjectOnDisk($settings);

    writeSecrets($project, [
        'BACKUP_GERMANY_ACCESS_KEY' => 'access',
        'BACKUP_GERMANY_SECRET_KEY' => 'secret',
        'BACKUP_GERMANY_UPLOAD_ACCESS_KEY' => 'upload-access',
        'BACKUP_GERMANY_UPLOAD_SECRET_KEY' => 'upload-secret',
        'ALERT_FROM' => 'system@example.com',
        'ALERT_SMTP_URL' => 'smtps://smtp.example.com:465',
        'ALERT_SMTP_USERNAME' => 'api_token',
        'ALERT_SMTP_PASSWORD' => 'smtp-password',
    ]);

    App::instance(
        BucketConnectionService::class,
        new BucketConnectionService(
            App::make(SecretService::class),
            $this->storage,
        ),
    );

    $this->storage->append(new Result);

    fakeServer(['*ssh*' => '']);

    $this
        ->artisan('backup:install')
        ->expectsChoice(
            'Which environment’s database and files should be backed up?',
            'production',
            ['production', 'qa'],
        )
        ->assertSuccessful();

    expect(Yaml::parseFile($project->settingsPath())['backups']['environment'])->toBe('production');
});
