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
use Illuminate\Support\Arr;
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

function storageRefusal(string $code, ?int $status = null, string $message = ''): Closure
{
    return fn (CommandInterface $command) => new S3Exception($message, $command, [
        'code' => $code,
        'response' => $status === null ? null : new Response($status),
    ]);
}

function objectLockEnabled(): Result
{
    return new Result(['ObjectLockConfiguration' => ['ObjectLockEnabled' => 'Enabled']]);
}

it('installs the script, its settings and its timers', function () {
    fakeServer(['*ssh*' => '']);

    $this->storage->append(new Result);

    $this
        ->artisan('backup:install')
        ->doesntExpectOutputToContain('The server restarts')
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

it('shows the next run in the project’s time zone and says when a volume isn’t backed up', function () {
    file_put_contents("{$this->project->root}/config/deploy.yml", "volumes:\n  - app-storage:/storage\n  - app_uploads:/uploads\n");

    fakeServer([
        '*backup-database.json*' => json_encode([
            'backed_up' => 'database',
            'result' => 'succeeded',
            'finished_at' => '2026-11-27T13:00:00Z',
            'file' => 'app-database.sql.zst.age',
            'size' => 5_242_880,
            'failed_destinations' => [],
        ]),
        '*backup-files.json*' => '',
        '*list-timers*' => json_encode([[
            'unit' => 'guppi-backup-database.timer',
            'next' => 1_795_788_000_000_000,
            'last' => null,
        ]]),
    ]);

    $this
        ->artisan('backup:status')
        ->expectsOutputToContain('│ 27 Nov, 16:00 │')
        ->expectsOutputToContain('“app_uploads” isn’t backed up.')
        ->doesntExpectOutputToContain('“app-storage” isn’t backed up.')
        ->assertSuccessful();
});

it('offers to back up the volumes in deploy.yml', function () {
    $settings = exampleSettings();

    unset($settings['backups']['files']);

    $project = useProjectOnDisk($settings);

    writeSecrets($project, [
        'BACKUP_GERMANY_UPLOAD_ACCESS_KEY' => 'upload-access',
        'BACKUP_GERMANY_UPLOAD_SECRET_KEY' => 'upload-secret',
        'BACKUP_GERMANY_ACCESS_KEY' => 'access',
        'BACKUP_GERMANY_SECRET_KEY' => 'secret',
        'ALERT_FROM' => 'system@example.com',
        'ALERT_SMTP_URL' => 'smtps://smtp.example.com:465',
        'ALERT_SMTP_USERNAME' => 'api_token',
        'ALERT_SMTP_PASSWORD' => 'smtp-password',
    ]);

    file_put_contents("{$project->root}/config/deploy.yml", "volumes:\n  - app_uploads:/uploads\n  - /srv/cache:/cache\n");

    App::instance(BucketConnectionService::class, new BucketConnectionService(App::make(SecretService::class), $this->storage));

    $this->storage->append(new Result);

    fakeServer(['*ssh*' => '']);

    $this
        ->artisan('backup:install')
        ->expectsChoice('Which volumes should the files backup include?', ['app_uploads'], ['app_uploads'])
        ->assertSuccessful();

    expect(Yaml::parseFile($project->settingsPath())['backups']['files']['volumes'])->toBe(['app_uploads']);

    Process::assertRan(fn ($process) => str_contains((string) $process->input, "BACKUP_VOLUMES='app_uploads'"));
});

it('remembers volumes left out of the files backup', function () {
    $project = useBackupProject(exampleSettings());

    file_put_contents("{$project->root}/config/deploy.yml", "volumes:\n  - app-storage:/storage\n  - app_cache:/cache\n");

    fakeServer([
        '*backup-database.json*' => json_encode([
            'backed_up' => 'database',
            'result' => 'succeeded',
            'finished_at' => '2026-11-27T13:00:00Z',
            'size' => 5_242_880,
            'failed_destinations' => [],
        ]),
        '*backup-files.json*' => '',
        '*list-timers*' => json_encode([[
            'unit' => 'guppi-backup-database.timer',
            'next' => 1_795_788_000_000_000,
            'last' => null,
        ]]),
        '*ssh*' => '',
    ]);

    $this
        ->artisan('backup:install')
        ->expectsChoice('Which volumes should the files backup include?', ['app-storage'], ['app-storage', 'app_cache'])
        ->assertSuccessful();

    expect(Yaml::parseFile($project->settingsPath())['backups']['files'])->toBe([
        'volumes' => ['app-storage'],
        'excluded_volumes' => ['app_cache'],
    ]);

    $this->storage->append(new Result);

    $this
        ->artisan('backup:install', ['--no-interaction' => true])
        ->doesntExpectOutputToContain('isn’t backed up')
        ->assertSuccessful();

    $this->artisan('backup:status')->doesntExpectOutputToContain('isn’t backed up')->assertSuccessful();
});

it('asks before choosing no volumes turns files backups off', function () {
    $project = useBackupProject(exampleSettings());

    file_put_contents("{$project->root}/config/deploy.yml", "volumes:\n  - app-storage:/storage\n  - app_cache:/cache\n");

    fakeServer(['*ssh*' => '']);

    $this
        ->artisan('backup:install')
        ->expectsChoice('Which volumes should the files backup include?', [], ['app-storage', 'app_cache'])
        ->expectsConfirmation('Stop backing up files?', 'no')
        ->assertSuccessful();

    expect(Yaml::parseFile($project->settingsPath())['backups']['files'])->toBe(['volumes' => ['app-storage']]);
});

it('doesn’t guess the volumes when a destination’s deploy file makes them with ERB', function () {
    $settings = exampleSettings();

    $settings['backups']['environment'] = 'qa';

    $project = useBackupProject($settings);

    file_put_contents("{$project->root}/config/deploy.yml", "volumes:\n  - app_uploads:/uploads\n");

    file_put_contents(
        "{$project->root}/config/deploy.qa.yml",
        "volumes:\n<% %w[app-storage app_qa].each do |volume| %>\n  - <%= volume %>:/<%= volume %>\n<% end %>\n",
    );

    fakeServer(['*ssh*' => '']);

    $this
        ->artisan('backup:install', ['--no-interaction' => true])
        ->doesntExpectOutputToContain('isn’t backed up')
        ->assertSuccessful();
});

it('doesn’t guess the volumes when ERB decides which of them apply', function () {
    $settings = exampleSettings();

    $settings['backups']['environment'] = 'qa';

    $project = useBackupProject($settings);

    file_put_contents(
        "{$project->root}/config/deploy.qa.yml",
        "volumes:\n<% if ENV[\"PRODUCTION\"] %>\n  - app-storage:/storage\n<% else %>\n  - app_qa:/qa\n<% end %>\nbuilder:\n  arch: amd64\n",
    );

    fakeServer(['*ssh*' => '']);

    $this
        ->artisan('backup:install', ['--no-interaction' => true])
        ->doesntExpectOutputToContain('isn’t backed up')
        ->assertSuccessful();
});

it('reads a destination’s volumes when ERB is only in its other settings', function () {
    $settings = exampleSettings();

    $settings['backups']['environment'] = 'qa';

    $project = useBackupProject($settings);

    file_put_contents(
        "{$project->root}/config/deploy.qa.yml",
        "image: <%= ENV[\"IMAGE\"] %>\n<% if ENV[\"CI\"] %>\nbuilder:\n  arch: amd64\n<% end %>\nvolumes:\n  - app-storage:/storage\n  - app_qa:/qa\n",
    );

    fakeServer(['*ssh*' => '']);

    $this
        ->artisan('backup:install', ['--no-interaction' => true])
        ->expectsOutputToContain('“app_qa” isn’t backed up.')
        ->assertSuccessful();
});

/**
 * @param  array<string, mixed>  $settings
 */
function useBackupProject(array $settings): Project
{
    $project = useProjectOnDisk($settings);

    writeSecrets($project, [
        'BACKUP_GERMANY_UPLOAD_ACCESS_KEY' => 'upload-access',
        'BACKUP_GERMANY_UPLOAD_SECRET_KEY' => 'upload-secret',
        'BACKUP_GERMANY_ACCESS_KEY' => 'access',
        'BACKUP_GERMANY_SECRET_KEY' => 'secret',
        'ALERT_FROM' => 'system@example.com',
        'ALERT_SMTP_URL' => 'smtps://smtp.example.com:465',
        'ALERT_SMTP_USERNAME' => 'api_token',
        'ALERT_SMTP_PASSWORD' => 'smtp-password',
    ]);

    App::instance(BucketConnectionService::class, new BucketConnectionService(App::make(SecretService::class), test()->storage));

    test()->storage->append(new Result);

    return $project;
}

it('warns when a backup starts within an hour before the server’s reboot', function () {
    $settings = exampleSettings();

    $settings['backups']['files']['schedule'] = '*-*-* 03:30:00';

    useBackupProject($settings);

    fakeServer(['*ssh*' => '']);

    $this
        ->artisan('backup:install', ['--no-interaction' => true])
        ->expectsOutputToContain('The files backup could still be running when the server restarts for updates at 04:00 UTC')
        ->doesntExpectOutputToContain('The database backup')
        ->assertSuccessful();
});

it('doesn’t warn about a backup that starts just after the server’s reboot', function () {
    $settings = exampleSettings();

    $settings['backups']['files']['schedule'] = '*-*-* 04:30:00';

    useBackupProject($settings);

    fakeServer(['*ssh*' => '']);

    $this
        ->artisan('backup:install', ['--no-interaction' => true])
        ->doesntExpectOutputToContain('The files backup could still be running')
        ->assertSuccessful();
});

it('warns when the last backup took long enough to run past the server’s reboot', function () {
    $settings = exampleSettings();

    $settings['backups']['files']['schedule'] = '*-*-* 01:00:00';

    useBackupProject($settings);

    fakeServer([
        '*backup-files.json*' => json_encode([
            'backed_up' => 'files',
            'result' => 'succeeded',
            'started_at' => '2026-11-27T01:00:00Z',
            'finished_at' => '2026-11-27T04:10:00Z',
            'size' => 1_048_576,
            'failed_destinations' => [],
        ]),
        '*ssh*' => '',
    ]);

    $this
        ->artisan('backup:install', ['--no-interaction' => true])
        ->expectsOutputToContain('The files backup could still be running when the server restarts for updates at 04:00 UTC')
        ->assertSuccessful();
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

    $rules = null;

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
        new Result(['Rules' => [
            ['ID' => 'their-own', 'Prefix' => 'logs/', 'Status' => 'Enabled', 'Expiration' => ['Days' => 7]],
            ['ID' => 'guppi-daily', 'Prefix' => 'daily/', 'Status' => 'Enabled', 'Expiration' => ['Days' => 14]],
        ]]),
        function (CommandInterface $command) use (&$rules) {
            $rules = $command['LifecycleConfiguration']['Rules'];

            return new Result;
        },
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
        ->and(array_column($rules, 'ID'))
        ->toBe(['their-own', 'guppi-hourly', 'guppi-daily', 'guppi-monthly', 'guppi-clean-up'])
        ->and($rules[2]['Expiration'])
        ->toBe(['Days' => 30])
        ->and($this->storage->count())
        ->toBe(0);
});

it('explains that uploads fail when a bucket has no object lock', function () {
    fakeServer(['*grep*BACKUP_KEEP_*' => Process::result(exitCode: 2)]);

    $this->storage->append(
        new Result,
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
            '│ app-database-20261127T130000Z.sql.zst.age │ hourly  │ 5 MB │ 1 hour ago (27 Nov, 15:00) │',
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

it('creates a missing bucket and limits what the server credentials can do', function () {
    $policy = null;

    $this->storage->append(
        new Result,
        storageRefusal('NotFound', 404),
        new Result,
        function (CommandInterface $command) {
            expect($command['ObjectLockEnabledForBucket'])->toBeTrue()->and($command['Bucket'])->toBe('other-backups');

            return new Result;
        },
        storageRefusal('NoSuchLifecycleConfiguration', 404),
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
        new Result(['Rules' => [['ID' => 'their-own-rule', 'Status' => 'Enabled']]]),
        function (CommandInterface $command) {
            expect($command->getName())->toBe('PutBucketLifecycleConfiguration')
                ->and($command['LifecycleConfiguration']['Rules'])->toBe([['ID' => 'their-own-rule', 'Status' => 'Enabled']]);

            return new S3Exception('Denied', $command, ['code' => 'AccessDenied', 'response' => new Response(403)]);
        },
        storageRefusal('AccessDenied', 403),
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
        ->expectsOutputToContain('Name them “example-backups-admin” and “example-backups-server”')
        ->expectsQuestion('Access key for the bucket admin credentials', 'finland-admin')
        ->expectsQuestion('Secret key for the bucket admin credentials', 'finland-admin-secret')
        ->expectsQuestion('Access key for the server credentials', 'finland-upload')
        ->expectsQuestion('Secret key for the server credentials', 'finland-upload-secret')
        ->expectsConfirmation('Create the bucket “other-backups” with object lock?', 'yes')
        ->expectsOutputToContain('The server credentials can add backups, but cannot delete them or change the bucket.')
        ->doesntExpectOutputToContain('backups could stay locked for longer')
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
        ->toBe('finland-upload-secret')
        ->and($this->storage->count())
        ->toBe(0);
});

it('checks the bucket name before asking for the server credentials', function () {
    $this->storage->append(
        new Result,
        storageRefusal('Forbidden', 403),
        function (CommandInterface $command) {
            expect($command->getName())->toBe('HeadBucket')->and($command['Bucket'])->toBe('nuremberg-2026');

            return new S3Exception('Not found', $command, ['code' => 'NotFound', 'response' => new Response(404)]);
        },
        new Result,
    );

    $this
        ->artisan('backup:destination', [
            'name' => 'nuremberg',
            '--region' => 'nbg1',
            '--endpoint' => 'https://nbg1.your-objectstorage.com',
            '--bucket' => 'nuremberg',
            '--hetzner-project' => '1234',
        ])
        ->expectsQuestion('Access key for the bucket admin credentials', 'admin')
        ->expectsQuestion('Secret key for the bucket admin credentials', 'admin-secret')
        ->expectsOutputToContain('The bucket name “nuremberg” is taken.')
        ->expectsQuestion('Bucket', 'nuremberg-2026')
        ->expectsQuestion('Access key for the server credentials', 'server')
        ->expectsQuestion('Secret key for the server credentials', 'server-secret')
        ->expectsConfirmation('Create the bucket “nuremberg-2026” with object lock?', 'no')
        ->assertFailed();

    expect($this->storage->count())->toBe(0);
});

it('says the bucket name is taken without a terminal', function () {
    $this->storage->append(new Result, storageRefusal('Forbidden', 403));

    $this
        ->artisan('backup:destination', [
            'name' => 'germany',
            '--bucket' => 'taken',
            '--no-interaction' => true,
        ])
        ->expectsOutputToContain('The bucket name “taken” is taken. Choose another name with --bucket.')
        ->assertFailed();

    expect($this->storage->count())->toBe(0);
});

it('refuses a bucket of yours that has no object lock', function () {
    $this->storage->append(
        new Result,
        new Result,
        storageRefusal('ObjectLockConfigurationNotFoundError', 404),
    );

    $this
        ->artisan('backup:destination', ['name' => 'germany', '--no-interaction' => true])
        ->expectsOutputToContain('You already have a bucket called “app-backups”, but it has no object lock')
        ->assertFailed();
});

it('refuses bucket admin credentials that are not recognised', function () {
    $this->storage->append(storageRefusal('InvalidAccessKeyId', 403));

    $this
        ->artisan('backup:destination', ['name' => 'germany', '--no-interaction' => true])
        ->expectsOutputToContain('The bucket admin credentials were not recognised.')
        ->assertFailed();
});

it('refuses the same access key for both sets of credentials', function () {
    $this->storage->append(new Result, storageRefusal('NotFound', 404), new Result, new Result);

    $this
        ->artisan('backup:destination', [
            'name' => 'finland',
            '--region' => 'hel1',
            '--endpoint' => 'https://hel1.your-objectstorage.com',
            '--bucket' => 'finland-backups',
            '--hetzner-project' => '1234',
        ])
        ->expectsQuestion('Access key for the bucket admin credentials', 'admin')
        ->expectsQuestion('Secret key for the bucket admin credentials', 'admin-secret')
        ->expectsQuestion('Access key for the server credentials', 'admin')
        ->expectsQuestion('Secret key for the server credentials', 'admin-secret')
        ->expectsOutputToContain('The server credentials have the same access key as the bucket admin credentials')
        ->expectsQuestion('Access key for the server credentials', 'server')
        ->expectsQuestion('Secret key for the server credentials', 'server-secret')
        ->expectsConfirmation('Create the bucket “finland-backups” with object lock?', 'no')
        ->assertFailed();

    expect(new SecretService($this->project)->get('BACKUP_FINLAND_UPLOAD_ACCESS_KEY'))->toBe('server');
});

it('says why a bucket could not be created', function () {
    writeFinlandCredentials($this->project);

    $this->storage->append(
        new Result,
        storageRefusal('NotFound', 404),
        new Result,
        storageRefusal('BucketAlreadyExists', 409),
    );

    $this
        ->artisan('backup:destination', finlandOptions())
        ->expectsOutputToContain('“finland” refused the request. The bucket name “finland-backups” is taken.')
        ->assertFailed();
});

it('fails when the server credentials can still change the bucket', function () {
    $this->storage->append(
        new Result,
        new Result,
        objectLockEnabled(),
        new Result,
        new Result,
        new Result,
        new Result,
        storageRefusal('NoSuchBucketPolicy', 404),
        new Result,
        new Result,
        new Result,
    );

    $this
        ->artisan('backup:destination', [
            'name' => 'germany',
            '--hetzner-project' => '1234',
            '--no-interaction' => true,
        ])
        ->expectsOutputToContain('still lets the server credentials change its rules or delete files')
        ->expectsOutputToContain('“germany” is saved in guppi.yml but not ready for backups yet.')
        ->assertFailed();

    expect($this->storage->count())->toBe(0);
});

it('saves a new bucket straight away and says how to finish when a later step fails', function () {
    writeFinlandCredentials($this->project);

    $this->storage->append(
        new Result,
        storageRefusal('NotFound', 404),
        new Result,
        new Result,
        new Result,
        storageRefusal('InvalidRequest', 400),
    );

    $this
        ->artisan('backup:destination', finlandOptions())
        ->expectsOutputToContain('It answered with status 400 and gave no reason.')
        ->expectsOutputToContain(
            'The bucket “finland-backups” was created and saved as “finland” in guppi.yml, but it is not ready for backups yet. Fix the problem above, then run guppi backup:destination finland again to finish.',
        )
        ->assertFailed();

    expect(Project::fromFile($this->project->settingsPath())->backups()->destination('finland')->bucket)->toBe(
        'finland-backups',
    );
});

it('picks up a saved bucket rather than creating another', function () {
    writeFinlandCredentials($this->project);

    $this->storage->append(
        new Result,
        storageRefusal('NotFound', 404),
        new Result,
        new Result,
        new Result,
        new Result,
        storageRefusal('InvalidRequest', 400),
    );

    $this->artisan('backup:destination', finlandOptions())->assertFailed();

    $this->storage->append(
        new Result,
        new Result,
        objectLockEnabled(),
        new Result,
        new Result,
        function (CommandInterface $command) {
            expect($command->getName())->toBe('PutBucketLifecycleConfiguration');

            return new Result;
        },
        new Result,
        storageRefusal('NoSuchBucketPolicy', 404),
        new Result,
        new Result,
        storageRefusal('AccessDenied', 403),
        storageRefusal('AccessDenied', 403),
        storageRefusal('AccessDenied', 403),
    );

    $this
        ->artisan('backup:destination', ['name' => 'finland', '--no-interaction' => true])
        ->expectsOutputToContain('Saved “finland”.')
        ->assertSuccessful();

    expect($this->storage->count())->toBe(0);
});

it('offers to delete a new bucket that could not be finished', function () {
    writeFinlandCredentials($this->project);

    $this->storage->append(
        new Result,
        storageRefusal('NotFound', 404),
        new Result,
        new Result,
        new Result,
        storageRefusal('InvalidRequest', 400),
        new Result(['DeleteMarkers' => [['Key' => 'guppi-permission-check', 'VersionId' => 'marker']]]),
        function (CommandInterface $command) {
            expect($command->getName())
                ->toBe('DeleteObjects')
                ->and($command['Delete']['Objects'])
                ->toBe([['Key' => 'guppi-permission-check', 'VersionId' => 'marker']]);

            return new Result;
        },
        function (CommandInterface $command) {
            expect($command->getName())->toBe('DeleteBucket')->and($command['Bucket'])->toBe('finland-backups');

            return new Result;
        },
    );

    $this
        ->artisan('backup:destination', Arr::except(finlandOptions(), '--no-interaction'))
        ->expectsConfirmation('Replace the saved credentials?', 'no')
        ->expectsConfirmation('Create the bucket “finland-backups” with object lock?', 'yes')
        ->expectsConfirmation('Delete “finland-backups” instead, while it is still empty?', 'yes')
        ->expectsOutputToContain('Deleted “finland-backups” and put guppi.yml back as it was.')
        ->assertFailed();

    expect(Project::fromFile($this->project->settingsPath())->backups()->destinations->keys()->all())
        ->toBe(['germany'])
        ->and($this->storage->count())
        ->toBe(0);
});

it('names the object a bucket wouldn’t delete, and keeps the destination saved', function () {
    writeFinlandCredentials($this->project);

    $this->storage->append(
        new Result,
        storageRefusal('NotFound', 404),
        new Result,
        new Result,
        new Result,
        storageRefusal('InvalidRequest', 400),
        new Result(['Versions' => [['Key' => 'locked-object', 'VersionId' => 'v1']]]),
        new Result(['Errors' => [['Key' => 'locked-object', 'Code' => 'AccessDenied', 'Message' => 'Object is locked']]]),
    );

    $this
        ->artisan('backup:destination', Arr::except(finlandOptions(), '--no-interaction'))
        ->expectsConfirmation('Replace the saved credentials?', 'no')
        ->expectsConfirmation('Create the bucket “finland-backups” with object lock?', 'yes')
        ->expectsConfirmation('Delete “finland-backups” instead, while it is still empty?', 'yes')
        ->expectsOutputToContain('It wouldn’t delete locked-object, and said “Object is locked”.')
        ->assertFailed();

    expect(Project::fromFile($this->project->settingsPath())->backups()->destinations->keys()->all())
        ->toContain('finland')
        ->and($this->storage->count())
        ->toBe(0);
});

it('keeps working credentials until their replacements are recognised', function () {
    $this->storage->append(
        storageRefusal('InvalidAccessKeyId', 403),
        function (CommandInterface $command) {
            expect(file_get_contents($this->project->secretsPath()))
                ->not->toContain('typo')
                ->toContain('BACKUP_GERMANY_ACCESS_KEY="access"');

            return new Result;
        },
        storageRefusal('InvalidRequest', 400),
    );

    $this
        ->artisan('backup:destination', [
            'name' => 'germany',
            '--region' => 'fsn1',
            '--endpoint' => 'https://fsn1.your-objectstorage.com',
            '--bucket' => 'app-backups',
        ])
        ->expectsConfirmation('Replace the saved credentials?', 'yes')
        ->expectsQuestion('Access key for the bucket admin credentials', 'typo')
        ->expectsQuestion('Secret key for the bucket admin credentials', 'typo-secret')
        ->expectsOutputToContain('The bucket admin credentials were not recognised.')
        ->expectsQuestion('Access key for the bucket admin credentials', 'new-admin')
        ->expectsQuestion('Secret key for the bucket admin credentials', 'new-admin-secret')
        ->expectsOutputToContain('It answered with status 400 and gave no reason.')
        ->doesntExpectOutputToContain('delete the old ones')
        ->assertFailed();

    expect(new SecretService($this->project)->get('BACKUP_GERMANY_ACCESS_KEY'))
        ->toBe('new-admin')
        ->and($this->storage->count())
        ->toBe(0);
});

it('checks the first bucket admin credentials before saving them', function () {
    $this->storage->append(
        storageRefusal('InvalidAccessKeyId', 403),
        function (CommandInterface $command) {
            expect(file_get_contents($this->project->secretsPath()))->not->toContain('BACKUP_FINLAND');

            return new Result;
        },
        storageRefusal('InvalidRequest', 400),
    );

    $this
        ->artisan('backup:destination', Arr::except(finlandOptions(), '--no-interaction'))
        ->expectsQuestion('Access key for the bucket admin credentials', 'typo')
        ->expectsQuestion('Secret key for the bucket admin credentials', 'typo-secret')
        ->expectsOutputToContain('The bucket admin credentials were not recognised.')
        ->expectsQuestion('Access key for the bucket admin credentials', 'finland-admin')
        ->expectsQuestion('Secret key for the bucket admin credentials', 'finland-admin-secret')
        ->assertFailed();

    expect(new SecretService($this->project)->get('BACKUP_FINLAND_ACCESS_KEY'))->toBe('finland-admin');
});

it('refuses an excluded volume name that could reach the server’s shell', function () {
    $settings = exampleSettings();

    $settings['backups']['files']['excluded_volumes'] = ['cache;rm'];

    useBackupProject($settings);

    $this
        ->artisan('backup:install', ['--no-interaction' => true])
        ->expectsOutputToContain('a list of Docker volume names')
        ->assertFailed();
});

it('asks for every key again when a set is only partly saved', function () {
    file_put_contents($this->project->secretsPath(), "BACKUP_FINLAND_ACCESS_KEY=\"finland-admin\"\n", FILE_APPEND);

    App::forgetInstance(SecretService::class);

    $this->storage->append(new Result, storageRefusal('NotFound', 404), new Result);

    $this
        ->artisan('backup:destination', Arr::except(finlandOptions(), '--no-interaction'))
        ->expectsQuestion('Access key for the bucket admin credentials', 'finland-admin')
        ->expectsQuestion('Secret key for the bucket admin credentials', 'finland-admin-secret')
        ->expectsQuestion('Access key for the server credentials', 'finland-server')
        ->expectsQuestion('Secret key for the server credentials', 'finland-server-secret')
        ->expectsConfirmation('Create the bucket “finland-backups” with object lock?', 'no')
        ->assertFailed();

    expect(new SecretService($this->project)->get('BACKUP_FINLAND_UPLOAD_SECRET_KEY'))->toBe('finland-server-secret');
});

it('says to delete replaced credentials only once the destination works', function () {
    $this->storage->append(
        new Result,
        new Result,
        objectLockEnabled(),
        new Result,
        new Result,
        new Result,
        new Result,
        storageRefusal('NoSuchBucketPolicy', 404),
        new Result,
        new Result,
        storageRefusal('AccessDenied', 403),
        storageRefusal('AccessDenied', 403),
        storageRefusal('AccessDenied', 403),
    );

    $this
        ->artisan('backup:destination', [
            'name' => 'germany',
            '--region' => 'fsn1',
            '--endpoint' => 'https://fsn1.your-objectstorage.com',
            '--bucket' => 'app-backups',
            '--hetzner-project' => '1234',
        ])
        ->expectsConfirmation('Replace the saved credentials?', 'yes')
        ->expectsQuestion('Access key for the bucket admin credentials', 'new-admin')
        ->expectsQuestion('Secret key for the bucket admin credentials', 'new-admin-secret')
        ->expectsQuestion('Access key for the server credentials', 'new-server')
        ->expectsQuestion('Secret key for the server credentials', 'new-server-secret')
        ->expectsOutputToContain('Saved “germany”.')
        ->expectsOutputToContain('Once guppi backup:install has moved the server to the new credentials, delete the old ones in the Hetzner Console')
        ->assertSuccessful();

    expect($this->storage->count())->toBe(0);
});

it('asks before backing up to a bucket of yours that already exists', function () {
    writeFinlandCredentials($this->project);

    $this->storage->append(
        new Result,
        new Result,
        objectLockEnabled(),
        storageRefusal('NoSuchLifecycleConfiguration', 404),
        storageRefusal('NotFound', 404),
        new Result,
    );

    $this
        ->artisan('backup:destination', Arr::except(finlandOptions(), '--no-interaction'))
        ->expectsConfirmation('Replace the saved credentials?', 'no')
        ->expectsConfirmation('You already have a bucket called “finland-backups”. Back up there?', 'no')
        ->expectsOutputToContain('Choose a name for a new bucket.')
        ->expectsQuestion('Bucket', 'finland-backups-2026')
        ->expectsConfirmation('Create the bucket “finland-backups-2026” with object lock?', 'no')
        ->assertFailed();

    expect($this->storage->count())->toBe(0);
});

it('needs an option to back up to a bucket of yours that already exists without a terminal', function () {
    writeFinlandCredentials($this->project);

    $this->storage->append(new Result, new Result, objectLockEnabled(), new Result);

    $this
        ->artisan('backup:destination', finlandOptions())
        ->expectsOutputToContain('You already have a bucket called “finland-backups”. Pass --reuse-bucket to back up there.')
        ->assertFailed();

    expect($this->storage->count())->toBe(0);
});

it('never shares a bucket that already holds Guppi’s retention rules', function () {
    writeFinlandCredentials($this->project);

    $this->storage->append(
        new Result,
        new Result,
        objectLockEnabled(),
        new Result(['Rules' => [['ID' => 'guppi-daily', 'Prefix' => 'daily/', 'Status' => 'Enabled']]]),
    );

    $this
        ->artisan('backup:destination', [...finlandOptions(), '--reuse-bucket' => true])
        ->expectsOutputToContain('Destinations can’t share a bucket')
        ->assertFailed();

    expect($this->storage->count())->toBe(0);
});

function writeFinlandCredentials(Project $project): void
{
    file_put_contents($project->secretsPath(), implode("\n", [
        'BACKUP_FINLAND_ACCESS_KEY="finland-admin"',
        'BACKUP_FINLAND_SECRET_KEY="finland-admin-secret"',
        'BACKUP_FINLAND_UPLOAD_ACCESS_KEY="finland-server"',
        'BACKUP_FINLAND_UPLOAD_SECRET_KEY="finland-server-secret"',
        '',
    ]), FILE_APPEND);

    App::forgetInstance(SecretService::class);
}

/**
 * @return array<string, mixed>
 */
function finlandOptions(): array
{
    return [
        'name' => 'finland',
        '--region' => 'hel1',
        '--endpoint' => 'https://hel1.your-objectstorage.com',
        '--bucket' => 'finland-backups',
        '--hetzner-project' => '1234',
        '--no-interaction' => true,
    ];
}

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
