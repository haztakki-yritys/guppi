<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\Project;
use App\Exceptions\NothingCommittedException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

readonly class GitService
{
    public function __construct(
        private Project $project,
    ) {}

    /**
     * Secrets must never be committed, so the file is added
     * to .gitignore unless git already ignores it.
     */
    public function ensureIgnores(string $fileName): void
    {
        $check = Process::path($this->project->root)->run(['git', 'check-ignore', '--quiet', $fileName]);

        $gitignore = $this->project->root . DIRECTORY_SEPARATOR . '.gitignore';

        $isOutsideARepository = $check->exitCode() === 128;

        if ($check->successful() || $isOutsideARepository && ! File::exists($gitignore)) {
            return;
        }

        $endsWithNewLine = ! File::exists($gitignore) || str_ends_with(File::get($gitignore), "\n");

        File::append($gitignore, ($endsWithNewLine ? '' : "\n") . $fileName . "\n");
    }

    public function ensureSomethingIsCommitted(): void
    {
        $result = Process::path($this->project->root)->run(['git', 'rev-parse', '--verify', '--quiet', 'HEAD']);

        if ($result->failed()) {
            throw NothingCommittedException::in($this->project->root);
        }
    }
}
