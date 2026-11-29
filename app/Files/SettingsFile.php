<?php

declare(strict_types=1);

namespace App\Files;

use App\Data\Project;
use App\Exceptions\InvalidProjectSettingsException;
use App\Services\YamlEditService;
use Closure;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\File;

use function Laravel\Prompts\warning;

readonly class SettingsFile
{
    public function __construct(
        private Project $project,
    ) {}

    /**
     * @param  Closure(array<string, mixed>): array<string, mixed>  $change
     */
    public function update(Closure $change): Project
    {
        $path = $this->project->settingsPath();

        $before = Project::fromFile($path)->settings();

        $after = $change($before);

        $editor = new YamlEditService($this->inlineFromDepth());

        $original = File::get($path);

        $edited = $editor->edit($original, $before, $after);

        $this->warnWhenCommentsWereLost($original, $edited, $editor->dump($after));

        $this->writeAtomically($path, $edited);

        $updated = Project::fromFile($this->project->settingsPath());

        App::instance(Project::class, $updated);

        return $updated;
    }

    /**
     * Writing a new file and renaming it over the old one
     * means an interrupted write never leaves half a
     * file. A linked guppi.yml stays a link, and
     * the file keeps the permissions it had.
     */
    private function writeAtomically(string $path, string $contents): void
    {
        $target = realpath($path) ?: $path;

        $temporary = "{$target}.guppi-" . bin2hex(random_bytes(4));

        File::put($temporary, $contents);

        chmod($temporary, fileperms($target) & 0777);

        if (! rename($temporary, $target)) {
            File::delete($temporary);

            throw InvalidProjectSettingsException::unwritable($path);
        }
    }

    private function warnWhenCommentsWereLost(string $original, string $edited, string $plainDump): void
    {
        if ($edited === $plainDump && preg_match('/^\s*#/m', $original) === 1) {
            warning(
                'Guppi couldn’t keep the comments in guppi.yml for this change, so it wrote the file again without them.',
            );
        }
    }

    private function inlineFromDepth(): int
    {
        return 6;
    }
}
