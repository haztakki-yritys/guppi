<?php

declare(strict_types=1);

namespace App\Commands;

use App\Console\EnvironmentCommand;
use App\Data\LogLine;
use App\Services\DateFormatService;
use App\Services\DeploymentService;
use App\Support\LineSplitter;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Symfony\Component\Console\Formatter\OutputFormatter;

#[Signature('logs {role? : The role to read logs from} {--f|follow : Keep printing new lines as they arrive} {--lines=100 : How many recent lines to start with} {--since= : Only show lines since a time, such as 1h or 2026-11-27} {--grep= : Only show lines that contain this text}')]
#[Description('Read or follow the logs of an environment.')]
class LogsCommand extends EnvironmentCommand
{
    public function handle(DeploymentService $deployments, DateFormatService $dates): int
    {
        $deployment = $deployments->for($this->environment());

        $container = $deployment->runningContainer($this->argument('role') ?? $this->project()->laravelRole());

        $lines = new LineSplitter;

        $exitCode = $deployment->server->stream(
            $this->dockerLogsCommand($container->name),
            function (string $chunk) use ($lines, $dates) {
                foreach ($lines->push($chunk) as $line) {
                    $this->printLine($line, $dates);
                }
            },
        );

        foreach ($lines->flush() as $line) {
            $this->printLine($line, $dates);
        }

        return $exitCode;
    }

    /**
     * @return list<string>
     */
    private function dockerLogsCommand(string $containerName): array
    {
        return [
            'docker',
            'logs',
            '--timestamps',
            '--tail',
            (string) $this->option('lines'),
            ...($this->option('since') ? ['--since', $this->option('since')] : []),
            ...($this->option('follow') ? ['--follow'] : []),
            $containerName,
        ];
    }

    private function printLine(string $line, DateFormatService $dates): void
    {
        $logLine = LogLine::fromDockerLine($line);

        if ($this->option('grep') && ! $logLine->contains($this->option('grep'))) {
            return;
        }

        $message = OutputFormatter::escape($logLine->message);

        if ($logLine->loggedAt === null) {
            $this->line($message);

            return;
        }

        $this->line("<fg=gray>{$dates->clock($logLine->loggedAt)}</>  {$message}");
    }
}
