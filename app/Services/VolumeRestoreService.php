<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\Deployment;
use App\Data\Environment;
use App\Data\Project;
use App\Data\StoredBackup;
use App\Data\VolumeArchive;
use App\Exceptions\BackupException;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\Process;
use Throwable;

use function Laravel\Prompts\spin;

readonly class VolumeRestoreService
{
    public function __construct(
        private Project $project,
        private DeploymentService $deployments,
        private BackupDecryptionService $tools,
        private TerminalService $terminal,
        private KamalService $kamal,
    ) {}

    /**
     * @template TResult
     *
     * @param  Closure(VolumeArchive, string): TResult  $use
     * @return TResult
     */
    public function usingDownloadedBackup(BucketService $storage, StoredBackup $backup, Closure $use): mixed
    {
        $this->tools->ensureToolsAreInstalled();

        $folder = $this->tools->makePrivateFolder();

        try {
            $archive = spin(function () use ($storage, $backup, $folder) {
                $storage->download($backup, "{$folder}/backup.age");

                return $this->tools->decryptVolumeBackup("{$folder}/backup.age", "{$folder}/backup.tar.zst");
            }, "Checking {$backup->fileName()}…");

            return $use($archive, "{$folder}/backup.tar.zst");
        } finally {
            $this->tools->removeFolder($folder);
        }
    }

    /**
     * @param  array<string, string>  $targets  each volume in the backup, keyed to the volume it replaces
     * @param  Closure(string): void  $writeOutput
     * @return array<string, string> where the server kept each volume as it was
     */
    public function restoreInto(
        Environment $environment,
        VolumeArchive $archive,
        string $compressed,
        array $targets,
        Closure $writeOutput,
    ): array {
        $this->ensureVolumesAreInArchive($archive, array_keys($targets));

        $this->ensureTargetsAreDistinct($targets);

        $deployment = $this->deploymentFor($environment);

        $remoteArchive = $this->upload($deployment->server, $compressed);

        try {
            return $this->whileAppIsStopped($environment, $writeOutput, fn () => $this->replaceVolumes(
                $deployment,
                $environment,
                $archive,
                $remoteArchive,
                $targets,
            ));
        } finally {
            $deployment->server->run($deployment->server->withPrivileges(['rm', '-f', $remoteArchive]));
        }
    }

    /**
     * The environment's own copy of a volume. Previews have one volume each,
     * and other environments use the name environment:add gives them,
     * because falling back to the backed up name would overwrite
     * production's files from a restore meant for QA.
     */
    public function targetVolumeFor(Environment $environment, string $volume): ?string
    {
        if ($environment->kamalVariables['GUPPI_PREVIEW_VOLUME'] ?? null) {
            return $environment->kamalVariables['GUPPI_PREVIEW_VOLUME'];
        }

        if ($environment->destination === null || $environment->name === $this->project->backups()->environmentName()) {
            return $volume;
        }

        $candidate = "{$volume}-{$environment->destination}";

        return $this->volumeExists($environment, $candidate) ? $candidate : null;
    }

    /**
     * A preview has one volume, so two backed up volumes would
     * both land in it and the second would wipe the first.
     *
     * @param  array<string, string>  $targets
     */
    private function ensureTargetsAreDistinct(array $targets): void
    {
        if (count(array_unique($targets)) !== count($targets)) {
            throw BackupException::volumesShareATarget();
        }
    }

    /**
     * @param  list<string>  $volumes
     */
    private function ensureVolumesAreInArchive(VolumeArchive $archive, array $volumes): void
    {
        foreach ($volumes as $volume) {
            if (! in_array($volume, $archive->volumes(), true)) {
                throw BackupException::volumeNotInBackup($volume, $archive->volumes());
            }
        }
    }

    private function upload(SshService $server, string $compressed): string
    {
        $remote = '/var/tmp/guppi-restore-' . bin2hex(random_bytes(8)) . '.tar.zst';

        $receive = $server->sshCommand($server->withPrivileges([
            'sh',
            '-c',
            'umask 077 && cat > "$1"',
            'upload',
            $remote,
        ]));

        $result = Process::forever()->run($this->tools->pipeline([
            'cat ' . escapeshellarg($compressed),
            implode(' ', array_map(escapeshellarg(...), $receive)),
        ]));

        if ($result->failed()) {
            throw BackupException::restoreFailed(
                'The backup could not be sent to the server. ' . trim($result->errorOutput()),
            );
        }

        return $remote;
    }

    /**
     * The app keeps writing to its volumes while it runs, so it is
     * stopped for the restore, then started again even when the
     * restore fails.
     *
     * @template TResult
     *
     * @param  Closure(string): void  $writeOutput
     * @param  Closure(): TResult  $restore
     * @return TResult
     */
    private function whileAppIsStopped(Environment $environment, Closure $writeOutput, Closure $restore): mixed
    {
        $this->kamal->shareHostKey($environment);

        if ($this->kamalApp('stop', $environment, $writeOutput) !== 0) {
            $this->kamalApp('start', $environment, $writeOutput);

            throw BackupException::restoreFailed(
                "Kamal could not stop “{$environment->name}”, so its files were left alone.",
            );
        }

        try {
            $result = $restore();
        } catch (Throwable $problem) {
            if ($this->kamalApp('start', $environment, $writeOutput) !== 0) {
                throw BackupException::restoreFailed(
                    "{$problem->getMessage()} “{$environment->name}” did not start again either.",
                );
            }

            throw $problem;
        }

        if ($this->kamalApp('start', $environment, $writeOutput) !== 0) {
            throw BackupException::appNotRestarted($environment->name);
        }

        return $result;
    }

    /**
     * @param  Closure(string): void  $writeOutput
     */
    private function kamalApp(string $action, Environment $environment, Closure $writeOutput): int
    {
        return $this->terminal->run(
            ['kamal', 'app', $action, ...$environment->kamalDestinationArguments()],
            $writeOutput,
            $this->project->root,
            $environment->kamalVariables,
        );
    }

    /**
     * @param  array<string, string>  $targets
     * @return array<string, string>
     */
    private function replaceVolumes(
        Deployment $deployment,
        Environment $environment,
        VolumeArchive $archive,
        string $remoteArchive,
        array $targets,
    ): array {
        $copies = [];

        foreach ($targets as $volume => $target) {
            try {
                $copies[$target] = $this->replaceVolume(
                    $deployment->server,
                    $environment,
                    $archive,
                    $remoteArchive,
                    $volume,
                    $target,
                );
            } catch (BackupException $problem) {
                throw BackupException::restoreFailedAfter($problem->getMessage(), $copies);
            }
        }

        return $copies;
    }

    private function replaceVolume(
        SshService $server,
        Environment $environment,
        VolumeArchive $archive,
        string $remoteArchive,
        string $volume,
        string $target,
    ): string {
        $copy =
            '/var/lib/guppi/before-restore/'
            . "{$environment->name}-{$target}-"
            . CarbonImmutable::now('UTC')->format('Ymd\THis\Z')
            . '.tar.zst';

        $result = $server->runWithoutTimeout($server->withPrivileges([
            'bash',
            '-c',
            $this->replaceVolumeScript(),
            'restore-files',
            $remoteArchive,
            $archive->folderOf($volume),
            (string) $archive->depthOf($volume),
            $target,
            $copy,
        ]));

        if ($result->failed()) {
            throw BackupException::restoreFailed(
                "“{$target}” could not be replaced. " . trim($result->errorOutput())
                    . $this->copyHint($result->exitCode(), $copy),
            );
        }

        return $copy;
    }

    /**
     * Exit code 4 means the old files were put back from the copy.
     */
    private function copyHint(?int $exitCode, string $copy): string
    {
        return $exitCode === 4 ? ' Its old files were put back.' : " Its old files are kept on the server at {$copy}.";
    }

    /**
     * The copy is made before anything is deleted, so a failed copy
     * changes nothing, and a failed extraction puts the copy back.
     */
    private function replaceVolumeScript(): string
    {
        return <<<'BASH'
            set -euo pipefail
            umask 077
            archive="$1" folder="$2" depth="$3" volume="$4" copy="$5"
            mountpoint="$(docker volume inspect --format '{{ .Mountpoint }}' "$volume")"
            case "$mountpoint" in /var/lib/docker/volumes/?*) ;; *) echo "Unexpected volume path ${mountpoint}" >&2; exit 1 ;; esac
            mkdir -p "$(dirname "$copy")"
            if ! tar --create --file - --directory "$mountpoint" . | zstd -q -T0 > "$copy"; then
                rm -f "$copy"
                exit 1
            fi
            find "$mountpoint" -mindepth 1 -delete
            if ! zstd --decompress --stdout "$archive" \
                | tar --extract --file - --directory "$mountpoint" --strip-components="$depth" --same-owner --numeric-owner "$folder"; then
                find "$mountpoint" -mindepth 1 -delete
                zstd --decompress --stdout "$copy" | tar --extract --file - --directory "$mountpoint" --same-owner --numeric-owner && exit 4
                exit 1
            fi
            BASH;
    }

    private function volumeExists(Environment $environment, string $volume): bool
    {
        $server = $this->deploymentFor($environment)->server;

        return $server->run($server->withPrivileges(['docker', 'volume', 'inspect', $volume]))->successful();
    }

    private function deploymentFor(Environment $environment): Deployment
    {
        if ($environment->previewDatabase() === null) {
            return $this->deployments->for($environment);
        }

        return $this->deployments->for($this->project->environment($this->project->previews()->baseEnvironmentName()));
    }
}
