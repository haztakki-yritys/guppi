<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\StoredBackup;
use App\Exceptions\BackupException;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;

readonly class BackupCheckService
{
    public function __construct(
        private BackupDecryptionService $tools,
    ) {}

    /**
     * @param  list<string>  $tables
     * @return array{tables: int, rows: array<string, int|null>}
     */
    public function check(BucketService $storage, StoredBackup $backup, string $mysqlImage, array $tables): array
    {
        $this->tools->ensureToolsAreInstalled();

        $folder = $this->tools->makePrivateFolder();

        $this->removeContainersLeftBehind();

        $container = $this->containerPrefix() . bin2hex(random_bytes(4));

        try {
            $storage->download($backup, "{$folder}/backup.age");

            $this->tools->decryptDatabaseBackup("{$folder}/backup.age", "{$folder}/backup.sql.zst");

            $this->startMysql($container, $mysqlImage);

            $this->import($container, "{$folder}/backup.sql.zst");

            return [
                'tables' => (int) $this->query(
                    $container,
                    "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = 'restored'",
                ),
                'rows' => $this->rowCounts($container, $tables),
            ];
        } finally {
            Process::run(['docker', 'rm', '--force', '--volumes', $container]);

            $this->tools->removeFolder($folder);
        }
    }

    /**
     * A test that was interrupted, such as with Ctrl-C, leaves
     * its MySQL running, so the next one stops it.
     */
    private function removeContainersLeftBehind(): void
    {
        $leftBehind = Process::run([
            'docker',
            'ps',
            '--all',
            '--quiet',
            '--filter',
            'name=^' . $this->containerPrefix(),
        ])->output();

        foreach (array_filter(explode("\n", trim($leftBehind))) as $id) {
            Process::run(['docker', 'rm', '--force', '--volumes', $id]);
        }
    }

    private function containerPrefix(): string
    {
        return 'guppi-restore-test-';
    }

    private function startMysql(string $container, string $image): void
    {
        $started = Process::run([
            'docker',
            'run',
            '--detach',
            '--name',
            $container,
            // MySQL keeps the restored tables in memory, so its copy
            // of the data never reaches this machine's disk.
            '--tmpfs',
            '/var/lib/mysql',
            '--env',
            'MYSQL_ROOT_PASSWORD=restore-test',
            '--env',
            'MYSQL_DATABASE=restored',
            $image,
        ]);

        if ($started->failed()) {
            throw BackupException::restoreFailed(trim($started->errorOutput()));
        }

        foreach (range(1, $this->readinessChecks()) as $_) {
            // MySQL's image starts a temporary server on port 0 while
            // it sets up, then the real one on port 3306.
            if (str_contains(Process::run(['docker', 'logs', $container])->errorOutput(), 'port: 3306')) {
                return;
            }

            Sleep::for(2)->seconds();
        }

        throw BackupException::restoreFailed('MySQL did not start in time.');
    }

    private function import(string $container, string $compressed): void
    {
        $import =
            'docker exec --interactive '
            . escapeshellarg($container)
            . ' mysql --user=root --password=restore-test restored';

        $result = Process::forever()->run($this->tools->pipeline([
            $this->tools->decompressCommand($compressed),
            $import,
        ]));

        if ($result->failed()) {
            throw BackupException::restoreFailed(trim($result->errorOutput()));
        }
    }

    /**
     * @param  list<string>  $tables
     * @return array<string, int|null>
     */
    private function rowCounts(string $container, array $tables): array
    {
        $counts = [];

        foreach ($tables as $table) {
            $count = $this->query($container, 'SELECT COUNT(*) FROM `' . str_replace('`', '', $table) . '`');

            $counts[$table] = $count === null ? null : (int) $count;
        }

        return $counts;
    }

    private function query(string $container, string $sql): ?string
    {
        $result = Process::run([
            'docker',
            'exec',
            $container,
            'mysql',
            '--user=root',
            '--password=restore-test',
            '--batch',
            '--skip-column-names',
            'restored',
            '--execute',
            $sql,
        ]);

        return $result->successful() ? trim($result->output()) : null;
    }

    private function readinessChecks(): int
    {
        return 90;
    }
}
