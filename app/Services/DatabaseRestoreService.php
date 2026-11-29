<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\Deployment;
use App\Data\Environment;
use App\Data\Project;
use App\Data\StoredBackup;
use App\Exceptions\BackupException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Process;

readonly class DatabaseRestoreService
{
    public function __construct(
        private Project $project,
        private DeploymentService $deployments,
        private BackupDecryptionService $tools,
    ) {}

    /**
     * Returns where the server kept the database as it was.
     */
    public function restoreInto(Environment $environment, BucketService $storage, StoredBackup $backup): string
    {
        $this->tools->ensureToolsAreInstalled();

        $folder = $this->tools->makePrivateFolder();

        try {
            $storage->download($backup, "{$folder}/backup.age");

            $this->tools->decryptDatabaseBackup("{$folder}/backup.age", "{$folder}/backup.sql.zst");

            $copy = $this->keepCopyOfCurrentDatabase($environment);

            $this->import($environment, "{$folder}/backup.sql.zst", $copy);

            return $copy;
        } finally {
            $this->tools->removeFolder($folder);
        }
    }

    /**
     * The import empties the database first, so a restore that fails half way,
     * or the wrong backup, would otherwise leave nothing to go back to.
     */
    private function keepCopyOfCurrentDatabase(Environment $environment): string
    {
        $deployment = $this->deploymentFor($environment);

        $server = $deployment->server;

        $path =
            '/var/lib/guppi/before-restore/'
            . $environment->name
            . '-'
            . CarbonImmutable::now('UTC')->format('Ymd\THis\Z')
            . '.sql.zst';

        $result = $server->runWithoutTimeout($server->withPrivileges([
            'bash',
            '-c',
            'umask 077 && set -o pipefail && mkdir -p "$(dirname "$3")" && { docker exec "$1" sh -c \'export MYSQL_PWD="$MYSQL_ROOT_PASSWORD" && exec mysqldump --user=root --single-transaction --routines --triggers --events "${1:-$MYSQL_DATABASE}"\' dump "$2" | zstd -q > "$3" || { rm -f "$3"; exit 1; }; }',
            'copy',
            $deployment->configuration->accessoryContainer($this->accessoryFor($environment)),
            $environment->previewDatabase() ?? '',
            $path,
        ]));

        if ($result->failed()) {
            throw BackupException::restoreFailed(
                'Guppi could not copy the current database first, so it left it alone. ' . trim($result->errorOutput()),
            );
        }

        return $path;
    }

    private function import(Environment $environment, string $compressed, string $copy): void
    {
        $result = Process::forever()->run($this->tools->pipeline([
            $this->tools->decompressCommand($compressed),
            implode(' ', array_map(escapeshellarg(...), $this->importCommand($environment))),
        ]));

        if ($result->failed()) {
            throw BackupException::restoreFailed(
                trim($result->errorOutput()) . " The database as it was before is kept on the server at {$copy}.",
            );
        }
    }

    /**
     * Previews have no MySQL of their own. Their database lives in the
     * base environment's MySQL. The database is emptied first,
     * so tables added since the backup can't survive
     * the restore and trip up the next migration.
     *
     * @return list<string>
     */
    private function importCommand(Environment $environment): array
    {
        $previewDatabase = $environment->previewDatabase();

        $deployment = $this->deploymentFor($environment);

        return $deployment->server->sshCommand([
            'docker',
            'exec',
            '--interactive',
            $deployment->configuration->accessoryContainer($this->accessoryFor($environment)),
            'sh',
            '-c',
            'database="${1:-$MYSQL_DATABASE}" && export MYSQL_PWD="$MYSQL_ROOT_PASSWORD" && mysql --user=root --execute="DROP DATABASE IF EXISTS \`$database\`; CREATE DATABASE \`$database\`" && exec mysql --user=root "$database"',
            'import',
            $previewDatabase ?? '',
        ]);
    }

    private function deploymentFor(Environment $environment): Deployment
    {
        if ($environment->previewDatabase() === null) {
            return $this->deployments->for($environment);
        }

        return $this->deployments->for($this->project->environment($this->project->previews()->baseEnvironmentName()));
    }

    private function accessoryFor(Environment $environment): string
    {
        return $environment->previewDatabase() === null
            ? $this->project->backups()->mysqlAccessory
            : $this->project->previews()->mysqlAccessory;
    }
}
