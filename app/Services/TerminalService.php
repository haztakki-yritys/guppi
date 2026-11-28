<?php

declare(strict_types=1);

namespace App\Services;

use Closure;
use Illuminate\Support\Facades\Process;

readonly class TerminalService
{
    public function __construct(
        private bool $interactive,
    ) {}

    public static function detect(): self
    {
        return new self(stream_isatty(STDIN) && stream_isatty(STDOUT));
    }

    /**
     * @param  list<string>  $command
     * @param  Closure(string): void  $writeOutput
     * @param  array<string, string>  $variables
     */
    public function run(
        array $command,
        Closure $writeOutput,
        ?string $workingDirectory = null,
        array $variables = [],
    ): int {
        $process = Process::forever()
            ->path($workingDirectory ?? (string) getcwd())
            ->env($variables);

        if ($this->interactive) {
            return $process
                ->tty()
                ->run($command)
                ->exitCode();
        }

        return $process
            ->start($command, fn (string $type, string $output) => $writeOutput($output))
            ->wait()
            ->exitCode();
    }

    public function isInteractiveTerminal(): bool
    {
        return $this->interactive;
    }
}
