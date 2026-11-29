<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\AppType;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\File;

readonly class ScaffoldService
{
    public function __construct(
        private string $root,
    ) {}

    /**
     * A documentation address that never belongs
     * to a real server, so Kamal can read
     * the file before one exists.
     */
    public static function placeholderHost(): string
    {
        return '192.0.2.1';
    }

    public function needsDeployFile(): bool
    {
        return ! File::exists($this->deployFilePath());
    }

    /**
     * @return list<string>
     */
    public function write(string $service, string $user): array
    {
        $kind = AppType::in($this->root);

        $written = [];

        File::ensureDirectoryExists(dirname($this->deployFilePath()));

        File::put($this->deployFilePath(), strtr($this->template('deploy.yml'), [
            '{service}' => $service,
            '{host}' => self::placeholderHost(),
            '{user}' => $user,
            '{health_check_path}' => $kind->healthCheckPath(),
        ]));

        $written[] = 'config/deploy.yml';

        if ($kind === AppType::StaticSite && ! File::exists("{$this->root}/Dockerfile")) {
            File::put("{$this->root}/Dockerfile", $this->template('static-site.Dockerfile'));

            $written[] = 'Dockerfile';
        }

        if (! File::exists("{$this->root}/.dockerignore")) {
            File::put("{$this->root}/.dockerignore", $this->template('dockerignore'));

            $written[] = '.dockerignore';
        }

        return $written;
    }

    public function hasDockerfile(): bool
    {
        return File::exists("{$this->root}/Dockerfile");
    }

    private function deployFilePath(): string
    {
        return "{$this->root}/config/deploy.yml";
    }

    private function template(string $name): string
    {
        return File::get(App::basePath("resources/scaffold/{$name}"));
    }
}
