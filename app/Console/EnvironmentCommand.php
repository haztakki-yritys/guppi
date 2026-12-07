<?php

declare(strict_types=1);

namespace App\Console;

use App\Data\Environment;
use App\Data\Preview;
use App\Exceptions\ConfirmationRequiredException;
use App\Exceptions\WrongEnvironmentOptionException;
use Symfony\Component\Console\Input\InputOption;

use function Laravel\Prompts\select;
use function Laravel\Prompts\text;

abstract class EnvironmentCommand extends GuppiCommand
{
    private ?Environment $chosenEnvironment = null;

    protected function configureDefaults(): void
    {
        $this->addOption(
            'environment',
            'e',
            InputOption::VALUE_REQUIRED,
            'The environment to use, or preview:name for a preview',
        );
    }

    protected function environment(): Environment
    {
        return $this->chosenEnvironment ??= $this->chooseEnvironment();
    }

    protected function isDefaultEnvironment(): bool
    {
        return $this->project()->defaultEnvironment()?->name === $this->environment()->name;
    }

    protected function ensureEnvironmentChangeIsConfirmed(string $action): void
    {
        $environment = $this->environment();

        if (! $environment->isProtected() || $this->wasForced()) {
            return;
        }

        if (! $this->input->isInteractive()) {
            throw ConfirmationRequiredException::for($action, $environment->name);
        }

        text(label: "Type “{$environment->name}” to {$action}", required: true, validate: fn (string $answer) => $answer
            === $environment->name
                ? null
                : "Type “{$environment->name}” exactly.");
    }

    protected function usedLaravelEnvironmentOption(): bool
    {
        return $this->input->hasParameterOption('--env');
    }

    protected function wasForced(): bool
    {
        return $this->hasOption('force') && $this->option('force');
    }

    private function chooseEnvironment(): Environment
    {
        $this->ensureLaravelEnvironmentOptionIsNotUsed();

        $project = $this->project();

        $name = $this->option('environment');

        if ($name !== null && str_starts_with($name, 'preview:')) {
            return Preview::named(substr($name, strlen('preview:')), $project->previews())->environment();
        }

        if ($name !== null) {
            return $project->environment($name);
        }

        if ($this->input->isInteractive() && $project->environments()->count() > 1) {
            $name = select(
                label: 'Which environment?',
                options: $project->environments()->keys()->all(),
                default: $project->defaultEnvironment()?->name,
            );

            return $project->environment($name);
        }

        return $project->defaultEnvironment() ?? throw ConfirmationRequiredException::forEnvironmentChoice();
    }

    private function ensureLaravelEnvironmentOptionIsNotUsed(): void
    {
        if ($this->usedLaravelEnvironmentOption()) {
            throw WrongEnvironmentOptionException::used();
        }
    }
}
