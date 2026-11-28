<?php

declare(strict_types=1);

use App\Services\BucketConnectionService;
use App\Services\SecretService;
use Aws\MockHandler;
use Aws\Result;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    $this->project = useProjectOnDisk(exampleSettings());

    writeSecrets($this->project, [
        'BACKUP_GERMANY_ACCESS_KEY' => 'access',
        'BACKUP_GERMANY_SECRET_KEY' => 'secret',
        'BACKUP_PRIVATE_KEY_FILE' => '/keys/backups.txt',
    ]);

    $this->storage = new MockHandler;

    App::instance(
        BucketConnectionService::class,
        new BucketConnectionService(App::make(SecretService::class), $this->storage),
    );

    $this->storage->append(new Result([
        'Versions' => [[
            'Key' => 'daily/files/app-files-20261127T030000Z.tar.zst.age',
            'VersionId' => 'original',
            'Size' => 10 * 1024 * 1024,
            'LastModified' => CarbonImmutable::parse('2026-11-27 03:00:00 UTC'),
        ]],
    ]), new Result);
});

function filesListing(): string
{
    return implode("\n", [
        'var/lib/docker/volumes/app-storage/_data/',
        'var/lib/docker/volumes/app-storage/_data/products/',
        'var/lib/docker/volumes/app-storage/_data/products/mug.jpg',
        'var/lib/docker/volumes/app-storage/_data/terms.pdf',
        '',
    ]);
}

/**
 * @param  array<string, mixed>  $fakes
 */
function fakeFilesRestore(array $fakes = []): void
{
    fakeServer(array_merge([
        '*restore-files*' => '',
        '*command -v*' => '/usr/bin/age',
        "'age' '--decrypt'*" => '',
        "'zstd' '--test'*" => '',
        '*tar -tf -*' => filesListing(),
        '*docker*volume*inspect*app-storage-qa*' => '',
        '*rm*-f*/var/tmp/guppi-restore-*' => '',
        "'bash' '-c'*" => '',
        '*kamal* *app* *stop*' => streamedOutput(''),
        '*kamal* *app* *start*' => streamedOutput(''),
    ], $fakes));
}

it('reads a files backup to its end and says what it holds', function () {
    fakeFilesRestore();

    $this
        ->artisan('backup:verify', ['what' => 'files', '--no-interaction' => true])
        ->expectsOutputToContain(
            'app-files-20261127T030000Z.tar.zst.age is whole and holds 2 files from “app-storage”.',
        )
        ->assertSuccessful();
});

it('fails a files backup that is cut off', function () {
    fakeFilesRestore(['*tar -tf -*' => Process::result(errorOutput: 'tar: Unexpected EOF in archive', exitCode: 2)]);

    $this
        ->artisan('backup:verify', ['what' => 'files', '--no-interaction' => true])
        ->expectsOutputToContain('The files backup is damaged.')
        ->assertFailed();
});

it('restores files into the environment’s own volume while its app is stopped', function () {
    fakeFilesRestore();

    $this
        ->artisan('backup:restore', ['-e' => 'qa', 'what' => 'files', '--force' => true, '--no-interaction' => true])
        ->expectsOutputToContain('“app-storage-qa” now holds the files from app-files-20261127T030000Z.tar.zst.age.')
        ->expectsOutputToContain('kept on the server at /var/lib/guppi/before-restore/qa-app-storage-qa-')
        ->assertSuccessful();

    Process::assertRan(fn ($process) => $process->command === ['kamal', 'app', 'stop', '--destination', 'qa']);

    Process::assertRan(
        fn ($process) => (
            str_contains(end($process->command), "'restore-files'")
            && str_contains(end($process->command), "'var/lib/docker/volumes/app-storage/_data' '6' 'app-storage-qa'")
        ),
    );

    Process::assertRan(fn ($process) => $process->command === ['kamal', 'app', 'start', '--destination', 'qa']);

    Process::assertRan(fn ($process) => str_contains(end($process->command), "'rm' '-f' '/var/tmp/guppi-restore-"));
});

it('starts the app again when the restore fails', function () {
    fakeFilesRestore(['*restore-files*' => Process::result(errorOutput: 'No space left on device', exitCode: 1)]);

    $this
        ->artisan('backup:restore', ['-e' => 'qa', 'what' => 'files', '--force' => true, '--no-interaction' => true])
        ->expectsOutputToContain('“app-storage-qa” could not be replaced. No space left on device')
        ->assertFailed();

    Process::assertRan(fn ($process) => $process->command === ['kamal', 'app', 'start', '--destination', 'qa']);
});

it('never guesses that another environment uses production’s volume', function () {
    fakeFilesRestore(['*docker*volume*inspect*app-storage-qa*' => Process::result(exitCode: 1)]);

    $this
        ->artisan('backup:restore', ['-e' => 'qa', 'what' => 'files', '--force' => true, '--no-interaction' => true])
        ->expectsOutputToContain('Name it with --into-volume.')
        ->assertFailed();

    Process::assertNotRan(fn ($process) => in_array('stop', $process->command, true));
});

it('restores into a volume named on the command line', function () {
    fakeFilesRestore();

    $this
        ->artisan('backup:restore', [
            '-e' => 'qa',
            'what' => 'files',
            '--into-volume' => 'qa-uploads',
            '--force' => true,
            '--no-interaction' => true,
        ])
        ->assertSuccessful();

    Process::assertRan(fn ($process) => str_contains(end($process->command), "'6' 'qa-uploads'"));
});

it('refuses a files backup with paths that climb out of the volume', function () {
    fakeFilesRestore(['*tar -tf -*' => "var/lib/docker/volumes/app-storage/_data/../../../../etc/cron.d/x\n"]);

    $this
        ->artisan('backup:restore', ['-e' => 'qa', 'what' => 'files', '--force' => true, '--no-interaction' => true])
        ->expectsOutputToContain('which points outside its volume')
        ->assertFailed();

    Process::assertNotRan(fn ($process) => in_array('stop', $process->command, true));
});

it('needs a named backup to restore files into a protected environment without a terminal', function () {
    fakeFilesRestore();

    $this
        ->artisan('backup:restore', [
            '-e' => 'production',
            'what' => 'files',
            '--into-protected' => true,
            '--force' => true,
            '--no-interaction' => true,
        ])
        ->expectsOutputToContain('Name the backup with --backup')
        ->assertFailed();
});

it('asks whether to check the database or the files when the project backs up files', function () {
    fakeFilesRestore();

    $this
        ->artisan('backup:verify')
        ->expectsChoice('Check the database or the files?', 'files', [
            'database' => 'The database',
            'files' => 'The files in its volumes',
        ])
        ->expectsOutputToContain('is whole and holds 2 files')
        ->assertSuccessful();
});

it('says what can be backed up when the name is wrong', function () {
    $this
        ->artisan('backup:verify', ['what' => 'photos', '--no-interaction' => true])
        ->expectsOutputToContain('Guppi doesn’t back up anything called “photos”. Choose database or files.')
        ->assertFailed();
});
