<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\Deployment;
use App\Data\Preview;
use App\Data\Project;
use App\Data\RunningPreview;
use App\Exceptions\InvalidProjectSettingsException;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

readonly class PreviewService
{
    public function __construct(
        private Project $project,
        private KamalService $kamal,
        private DeploymentService $deployments,
        private ArtisanService $artisan,
    ) {}

    public function named(string $name): Preview
    {
        return Preview::named($name, $this->project->previews());
    }

    /**
     * @param  Closure(string): void  $writeOutput
     */
    public function deploy(Preview $preview, Closure $writeOutput): int
    {
        $this->ensureDatabaseExists($preview);

        $exitCode = $this->kamal->deploy($preview->environment(), $writeOutput);

        if ($exitCode !== 0 || $this->project->previews()->seeder === null || $this->wasSeeded($preview)) {
            return $exitCode;
        }

        $exitCode = $this->artisan->interactive(
            $preview->environment(),
            ['db:seed', '--class=' . $this->project->previews()->seeder, '--force'],
            $writeOutput,
        );

        if ($exitCode === 0) {
            $this->markAsSeeded($preview);
        }

        return $exitCode;
    }

    /**
     * @param  Closure(string): void  $writeOutput
     */
    public function destroy(Preview $preview, Closure $writeOutput): int
    {
        $exitCode = $this->kamal->removeApp($preview->environment(), $writeOutput);

        if ($exitCode !== 0) {
            return $exitCode;
        }

        $base = $this->base();

        $this->mysql($base, 'DROP DATABASE IF EXISTS `' . $preview->databaseName() . '`;');

        $base->server->output(['docker', 'volume', 'rm', '--force', $preview->volumeName()]);

        return 0;
    }

    /**
     * @return Collection<int, RunningPreview>
     */
    public function running(): Collection
    {
        $output = $this
            ->base()
            ->server->output([
                'docker',
                'ps',
                '--all',
                '--filter',
                'label=guppi-preview',
                '--format',
                '{{.Label "guppi-preview"}}|{{.State}}|{{.CreatedAt}}',
            ]);

        return Collection::make(explode("\n", trim($output)))
            ->filter()
            ->map(fn (string $line) => explode('|', $line, 3))
            ->groupBy(0)
            ->map(fn (Collection $containers, string $name) => new RunningPreview(
                name: $name,
                states: $containers->pluck(1)->unique()->values()->all(),
                deployedAt: $containers
                    ->map(fn (array $container) => CarbonImmutable::createFromFormat('Y-m-d H:i:s O', Str::beforeLast(
                        $container[2],
                        ' ',
                    )))
                    ->max(),
            ))
            ->sortByDesc(fn (RunningPreview $preview) => $preview->deployedAt->getTimestamp())
            ->values();
    }

    private function ensureDatabaseExists(Preview $preview): void
    {
        $base = $this->base();

        $this->mysql($base, 'CREATE DATABASE IF NOT EXISTS `' . $preview->databaseName() . '`;');

        $applicationUser = trim($base->server->output([
            'docker',
            'exec',
            $this->mysqlContainer($base),
            'printenv',
            'MYSQL_USER',
        ]));

        $this->mysql(
            $base,
            'GRANT ALL PRIVILEGES ON `' . $preview->databaseName() . "`.* TO '{$applicationUser}'@'%';",
        );
    }

    /**
     * A small table records that seeding finished, so a preview
     * whose first deploy failed is still seeded later.
     */
    private function wasSeeded(Preview $preview): bool
    {
        return
            trim($this->mysql($this->base(), "SHOW TABLES FROM `{$preview->databaseName()}` LIKE 'guppi_seeded';"))
            !== '';
    }

    private function markAsSeeded(Preview $preview): void
    {
        $this->mysql(
            $this->base(),
            "CREATE TABLE IF NOT EXISTS `{$preview->databaseName()}`.`guppi_seeded` (seeded_at DATETIME NOT NULL);",
        );
    }

    private function mysql(Deployment $base, string $sql): string
    {
        return $base->server->output([
            'docker',
            'exec',
            $this->mysqlContainer($base),
            'sh',
            '-c',
            'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" exec mysql --user=root --batch --skip-column-names --execute "$0"',
            $sql,
        ]);
    }

    private function mysqlContainer(Deployment $base): string
    {
        return $base->configuration->accessoryContainer($this->project->previews()->mysqlAccessory);
    }

    /**
     * Previews create databases as MySQL's root user and grant the
     * app's own user access to them, so running them beside a
     * protected environment would expose its database.
     */
    private function base(): Deployment
    {
        $base = $this->project->environment($this->project->previews()->baseEnvironmentName());

        if ($base->isProtected()) {
            throw InvalidProjectSettingsException::invalid(
                'previews.base',
                "an environment that is not protected, and “{$base->name}” is protected",
            );
        }

        return $this->deployments->for($base);
    }
}
