<?php

declare(strict_types=1);

namespace App\Commands;

use App\Attributes\WorksWithoutProject;
use App\Console\GuppiCommand;
use App\Data\Project;
use App\Enums\AccountToken;
use App\Enums\AppType;
use App\Exceptions\InvalidProjectSettingsException;
use App\Exceptions\ProjectAlreadySetUpException;
use App\Services\GitService;
use App\Services\ScaffoldService;
use App\Settings\ServerSettings;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Symfony\Component\Yaml\Yaml;

use function Laravel\Prompts\info;
use function Laravel\Prompts\note;
use function Laravel\Prompts\text;
use function Laravel\Prompts\warning;

#[WorksWithoutProject]
#[Signature('init {--name= : The project’s name, used for Kamal’s service and image and in Cloudflare Access}')]
#[Description('Set up Guppi in this folder, with a guppi.yml and everything Kamal needs.')]
class InitCommand extends GuppiCommand
{
    public function handle(): int
    {
        $root = (string) getcwd();

        $this->ensureNotSetUpYet($root);

        $name = $this->projectName($root);

        $this->ensureGitRepository($root);

        $created = [...$this->setUpKamal($root, $name), 'guppi.yml'];

        File::put($root . DIRECTORY_SEPARATOR . Project::settingsFileName(), $this->settingsFor($name, $root));

        $project = Project::fromFile($root . DIRECTORY_SEPARATOR . Project::settingsFileName());

        App::instance(Project::class, $project);

        new GitService($project)->ensureIgnores(Project::secretsFileName());

        info('Created ' . Arr::join($created, ', ', ' and ') . '.');

        $this->warnWithoutDockerfile($root);

        $this->askForMissingTokens(AccountToken::Hetzner);

        note('Next, run guppi server:create to create a server in Hetzner Cloud, or to share one another project already uses.');

        return self::SUCCESS;
    }

    private function projectName(string $root): string
    {
        $name = Str::slug(
            $this->option('name') ?? text(
                'Project name',
                default: Str::slug(basename($root)),
                required: true,
                validate: fn (string $value) => Str::slug($value) === '' ? 'Use at least one letter or number.' : null,
                hint: 'Kamal and Cloudflare Access name things after it. guppi server:create asks for the server’s name separately.',
            ),
        );

        if ($name === '') {
            throw InvalidProjectSettingsException::invalid('--name', 'a name with at least one letter or number');
        }

        return $name;
    }

    private function ensureNotSetUpYet(string $root): void
    {
        if (File::exists($root . DIRECTORY_SEPARATOR . Project::settingsFileName())) {
            throw ProjectAlreadySetUpException::in($root);
        }
    }

    private function settingsFor(string $name, string $root): string
    {
        return Yaml::dump(
            [
                'name' => $name,
                'default' => 'production',
                'environments' => [
                    'production' => ['protected' => true, 'branch' => $this->currentBranch($root)],
                ],
                'server' => ['user' => 'guppi'],
                ...(AppType::in($root) === AppType::Laravel ? ['laravel' => ['role' => 'web']] : []),
            ],
            4,
            2,
        );
    }

    /**
     * @return list<string>
     */
    private function setUpKamal(string $root, string $name): array
    {
        $scaffoldService = new ScaffoldService($root);

        if (! $scaffoldService->needsDeployFile()) {
            return [];
        }

        return $scaffoldService->write($name, ServerSettings::fromSettings([])->user);
    }

    /**
     * Pushes to this branch deploy to production, so an
     * existing repository on master keeps deploying.
     */
    private function currentBranch(string $root): string
    {
        $branch = trim(Process::path($root)->run(['git', 'symbolic-ref', '--short', 'HEAD'])->output());

        return $branch === '' ? 'main' : $branch;
    }

    private function ensureGitRepository(string $root): void
    {
        if (File::isDirectory("{$root}/.git")) {
            return;
        }

        Process::path($root)->run(['git', 'init', '--quiet', '--initial-branch=main'])->throw();

        info('Started a git repository, because Kamal labels each release with a commit.');
    }

    private function warnWithoutDockerfile(string $root): void
    {
        if (! new ScaffoldService($root)->hasDockerfile()) {
            warning('Add a Dockerfile, so Kamal knows how to build the app.');
        }
    }
}
