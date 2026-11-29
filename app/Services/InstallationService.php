<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\UpdateException;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Phar;

readonly class InstallationService
{
    public function isGitCheckout(): bool
    {
        return $this->runningRelease() === null && File::isDirectory(App::basePath('.git'));
    }

    public function version(): string
    {
        $release = $this->runningRelease();

        if ($release !== null) {
            $printed = trim(Process::run([PHP_BINARY, $release, '--version', '--no-ansi'])->output());

            return $printed === '' ? 'unknown' : Str::afterLast($printed, ' ');
        }

        $described = Process::path(App::basePath())->run(['git', 'describe', '--tags', '--always', '--dirty']);

        return trim($described->output()) ?: 'unknown';
    }

    /**
     * Null when GitHub or the git remote can't be reached.
     */
    public function isUpToDate(): ?bool
    {
        return $this->isGitCheckout() ? $this->checkoutIsUpToDate() : $this->releaseIsUpToDate();
    }

    public function updateGitCheckout(): void
    {
        $this->ensureSucceeded(Process::path(App::basePath())->run(['git', 'pull', '--ff-only']), 'git pull');

        $this->ensureSucceeded(
            Process::path(App::basePath())->timeout(600)->run(['composer', 'install', '--no-interaction']),
            'composer install',
        );
    }

    /**
     * The new release is downloaded next to the running one and checked
     * against its published checksum, then swapped in with a
     * rename, so a failed download never breaks Guppi.
     */
    public function updateRelease(): void
    {
        $release = $this->runningRelease() ?? throw UpdateException::notARelease();

        $folder = sys_get_temp_dir() . '/guppi-update-' . bin2hex(random_bytes(4));

        File::ensureDirectoryExists($folder, 0700);

        try {
            $this->download($folder);

            $this->ensureChecksumMatches($folder);

            $this->ensureReleaseRuns("{$folder}/guppi");

            $this->replace($release, "{$folder}/guppi");
        } finally {
            File::deleteDirectory($folder);
        }
    }

    public function repository(): string
    {
        return 'haztakki-yritys/guppi';
    }

    private function checkoutIsUpToDate(): ?bool
    {
        $git = Process::path(App::basePath())->timeout(30);

        if ($git->run(['git', 'fetch', '--quiet'])->failed()) {
            return null;
        }

        $behind = $git->run(['git', 'rev-list', '--count', 'HEAD..@{upstream}']);

        return $behind->successful() ? trim($behind->output()) === '0' : null;
    }

    private function releaseIsUpToDate(): ?bool
    {
        $latest = Process::timeout(30)->run([
            'gh',
            'release',
            'view',
            '--repo',
            $this->repository(),
            '--json',
            'tagName',
            '--jq',
            '.tagName',
        ]);

        return $latest->successful() ? trim($latest->output()) === $this->version() : null;
    }

    private function runningRelease(): ?string
    {
        $path = Phar::running(false);

        return $path === '' ? null : $path;
    }

    /**
     * The GitHub CLI handles sign-in, so releases
     * of a private repository download too.
     */
    private function download(string $folder): void
    {
        $result = Process::timeout(300)->run([
            'gh',
            'release',
            'download',
            '--repo',
            $this->repository(),
            '--pattern',
            'guppi',
            '--pattern',
            'guppi.sha256',
            '--dir',
            $folder,
        ]);

        $this->ensureSucceeded($result, 'gh release download');
    }

    private function ensureChecksumMatches(string $folder): void
    {
        $expected = strtok(trim(File::get("{$folder}/guppi.sha256")), ' ');

        if (! hash_equals((string) $expected, hash_file('sha256', "{$folder}/guppi"))) {
            throw UpdateException::checksumMismatch();
        }
    }

    private function ensureReleaseRuns(string $path): void
    {
        $this->ensureSucceeded(Process::run([PHP_BINARY, $path, '--version']), 'the new release');
    }

    private function replace(string $release, string $downloaded): void
    {
        $staged = "{$release}.new";

        if (! is_writable(dirname($release)) || ! File::copy($downloaded, $staged)) {
            throw UpdateException::cannotReplace($release);
        }

        chmod($staged, 0755);

        if (! rename($staged, $release)) {
            File::delete($staged);

            throw UpdateException::cannotReplace($release);
        }
    }

    private function ensureSucceeded(ProcessResult $result, string $step): void
    {
        if ($result->failed()) {
            throw UpdateException::stepFailed($step, trim($result->errorOutput()) ?: trim($result->output()));
        }
    }
}
