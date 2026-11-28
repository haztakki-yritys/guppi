<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\Environment;
use App\Data\Project;
use App\Exceptions\ArtisanAnswerException;
use Closure;
use JsonException;

readonly class ArtisanService
{
    public function __construct(
        private Project $project,
        private DeploymentService $deployments,
    ) {}

    /**
     * @param  list<string>  $arguments
     */
    public function output(Environment $environment, array $arguments): string
    {
        return $this->deployments
            ->for($environment)
            ->execute($this->project->laravelRole(), $this->command($arguments));
    }

    /**
     * @param  list<string>  $arguments
     */
    public function json(Environment $environment, array $arguments): mixed
    {
        $output = $this->output($environment, $arguments);

        try {
            return json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw ArtisanAnswerException::from($environment->name, $arguments[0] ?? 'artisan', $output);
        }
    }

    /**
     * @param  list<string>  $arguments
     * @param  Closure(string): void  $writeOutput
     */
    public function interactive(Environment $environment, array $arguments, Closure $writeOutput): int
    {
        return $this->deployments
            ->for($environment)
            ->executeInteractively($this->project->laravelRole(), $this->command($arguments), $writeOutput);
    }

    /**
     * @param  list<string>  $arguments
     * @return list<string>
     */
    private function command(array $arguments): array
    {
        return ['php', 'artisan', ...$arguments];
    }
}
