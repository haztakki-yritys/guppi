<?php

declare(strict_types=1);

namespace App\Console;

use App\Attributes\LaravelOnly;
use App\Attributes\NeedsProject;
use App\Attributes\WorksWithoutProject;
use App\Concerns\ChoosesAccount;
use App\Contracts\ReportedToUser;
use App\Data\Project;
use App\Exceptions\NotALaravelAppException;
use App\Exceptions\ProjectNotFoundException;
use Closure;
use Illuminate\Support\Facades\App;
use Laravel\Prompts\Exceptions\NonInteractiveValidationException;
use LaravelZero\Framework\Commands\Command;
use ReflectionClass;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

use function Laravel\Prompts\error;

abstract class GuppiCommand extends Command
{
    use ChoosesAccount;

    private bool $hiddenOnPurpose = false;

    /**
     * Laravel's constructor stores whatever isHidden() answers then, which
     * would freeze the answer for the folder Guppi started in, so only a
     * later setHidden(), such as from Laravel Zero's own list, counts.
     */
    public function __construct()
    {
        parent::__construct();

        $this->hiddenOnPurpose = false;
    }

    #[\Override]
    public function setHidden(bool $hidden = true): static
    {
        $this->hiddenOnPurpose = $hidden;

        return parent::setHidden($hidden);
    }

    #[\Override]
    public function isHidden(): bool
    {
        return
            $this->hiddenOnPurpose
            || $this->isLaravelOnly() && $this->projectIsNotLaravel()
            || ! $this->worksWithoutProject() && $this->projectIsMissing();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $this->ensureCommandSuitsProject();

            return parent::execute($input, $output);
        } catch (ReportedToUser $problem) {
            error($problem->getMessage());

            return self::FAILURE;
        } catch (NonInteractiveValidationException) {
            error(
                'Guppi needs an answer it can only ask for in a terminal. Run this in one, or pass the missing options, which guppi help '
                . $this->getName()
                . ' lists.',
            );

            return self::FAILURE;
        }
    }

    protected function project(): Project
    {
        return App::make(Project::class);
    }

    /**
     * @return Closure(string): void
     */
    protected function outputWriter(): Closure
    {
        return fn (string $output) => $this->output->write($output);
    }

    private function ensureCommandSuitsProject(): void
    {
        if ($this->isLaravelOnly() && ! $this->project()->isLaravel()) {
            throw NotALaravelAppException::named($this->project()->name(), $this->project()->settingsPath());
        }
    }

    private function isLaravelOnly(): bool
    {
        return new ReflectionClass($this)->getAttributes(LaravelOnly::class) !== [];
    }

    private function worksWithoutProject(): bool
    {
        for ($class = new ReflectionClass($this); $class !== false; $class = $class->getParentClass()) {
            if ($class->getAttributes(NeedsProject::class) !== []) {
                return false;
            }

            if ($class->getAttributes(WorksWithoutProject::class) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Commands that need a guppi.yml are left out of the list in
     * any other folder, so a new user sees where to start.
     */
    private function projectIsMissing(): bool
    {
        try {
            $this->project();

            return false;
        } catch (ProjectNotFoundException) {
            return true;
        } catch (Throwable) {
            return false;
        }
    }

    private function projectIsNotLaravel(): bool
    {
        try {
            return ! $this->project()->isLaravel();
        } catch (Throwable) {
            return false;
        }
    }
}
