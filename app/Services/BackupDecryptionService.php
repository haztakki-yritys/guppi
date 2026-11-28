<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\VolumeArchive;
use App\Exceptions\BackupException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

readonly class BackupDecryptionService
{
    public function __construct(
        private SecretService $secrets,
    ) {}

    public function ensureToolsAreInstalled(): void
    {
        foreach (['age', 'zstd'] as $tool) {
            if (Process::run(['sh', '-c', 'command -v "$1"', 'check', $tool])->failed()) {
                throw BackupException::missingTool($tool);
            }
        }
    }

    /**
     * A folder only this user can read, because a decrypted backup holds the whole
     * database. A restore that was interrupted, such as with Ctrl-C, can't clean
     * up after itself, so folders left by earlier restores are removed first.
     */
    public function makePrivateFolder(): string
    {
        $this->removeFoldersLeftBehind();

        $folder = sys_get_temp_dir() . '/' . $this->folderPrefix() . bin2hex(random_bytes(8));

        mkdir($folder, 0700);

        return $folder;
    }

    public function removeFolder(string $folder): void
    {
        File::deleteDirectory($folder);
    }

    public function decryptDatabaseBackup(string $encrypted, string $compressed): void
    {
        $this->decrypt($encrypted, $compressed);

        $ending = Process::forever()->run($this->pipeline([
            $this->decompressCommand($compressed),
            'tail -c 200',
        ]));

        if (! str_contains($ending->output(), 'Dump completed')) {
            throw BackupException::restoreFailed('The backup stops before the end of the database.');
        }
    }

    /**
     * Listing every member reads the archive to its end,
     * so a cut off archive fails here, not on restore.
     */
    public function decryptVolumeBackup(string $encrypted, string $compressed): VolumeArchive
    {
        $this->decrypt($encrypted, $compressed);

        $listing = Process::forever()->run($this->pipeline([$this->decompressCommand($compressed), 'tar -tf -']));

        if ($listing->failed()) {
            throw BackupException::restoreFailed('The files backup is damaged. ' . trim($listing->errorOutput()));
        }

        return VolumeArchive::fromListing($listing->output());
    }

    public function decompressCommand(string $compressed): string
    {
        return 'zstd --decompress --stdout ' . escapeshellarg($compressed);
    }

    /**
     * @param  list<string>  $commands
     * @return list<string>
     */
    public function pipeline(array $commands): array
    {
        return ['bash', '-c', 'set -o pipefail; ' . implode(' | ', $commands)];
    }

    private function decrypt(string $encrypted, string $compressed): void
    {
        $decrypted = Process::forever()->run([
            'age',
            '--decrypt',
            ...$this->privateKeyArguments(),
            '--output',
            $compressed,
            $encrypted,
        ]);

        if ($decrypted->failed()) {
            throw BackupException::decryptionFailed(trim($decrypted->errorOutput()));
        }

        if (Process::forever()->run(['zstd', '--test', '--quiet', $compressed])->failed()) {
            throw BackupException::restoreFailed('The backup is damaged.');
        }
    }

    /**
     * Keys replaced by guppi backup:key are still offered,
     * so backups made before a new key keep restoring.
     *
     * @return list<string>
     */
    private function privateKeyArguments(): array
    {
        $older = array_filter(explode(',', $this->secrets->find('BACKUP_OLD_PRIVATE_KEY_FILES') ?? ''));

        $paths = array_map($this->expandHome(...), [$this->secrets->get('BACKUP_PRIVATE_KEY_FILE'), ...$older]);

        $existing = array_values(array_filter(
            $paths,
            fn (string $path, int $index) => $index === 0 || is_file($path),
            ARRAY_FILTER_USE_BOTH,
        ));

        return array_merge(...array_map(fn (string $path) => ['--identity', $path], $existing));
    }

    private function expandHome(string $path): string
    {
        $path = trim($path);

        return str_starts_with($path, '~/') ? getenv('HOME') . substr($path, 1) : $path;
    }

    private function removeFoldersLeftBehind(): void
    {
        foreach (File::glob(sys_get_temp_dir() . '/' . $this->folderPrefix() . '*') as $folder) {
            if (
                is_dir($folder)
                && fileowner($folder) === getmyuid()
                && filemtime($folder) < (time() - $this->abandonedAfterSeconds())
            ) {
                File::deleteDirectory($folder);
            }
        }
    }

    private function folderPrefix(): string
    {
        return 'guppi-restore-';
    }

    private function abandonedAfterSeconds(): int
    {
        return 6 * 60 * 60;
    }
}
