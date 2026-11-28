<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\ScheduleFinishCommand;
use Illuminate\Console\Scheduling\ScheduleListCommand;
use Illuminate\Console\Scheduling\ScheduleRunCommand;
use Illuminate\Foundation\Console\VendorPublishCommand;
use LaravelZero\Framework\Commands\BuildCommand;
use LaravelZero\Framework\Commands\InstallCommand;
use LaravelZero\Framework\Commands\MakeCommand;
use LaravelZero\Framework\Commands\RenameCommand;
use LaravelZero\Framework\Commands\StubPublishCommand;
use LaravelZero\Framework\Commands\TestMakeCommand;
use NunoMaduro\Collision\Adapters\Laravel\Commands\TestCommand;
use NunoMaduro\LaravelConsoleSummary\SummaryCommand;
use Symfony\Component\Console\Command\DumpCompletionCommand;
use Symfony\Component\Console\Command\HelpCommand;

return [
    'default' => SummaryCommand::class,

    'paths' => [app_path('Commands')],

    'add' => [],

    'hidden' => [
        SummaryCommand::class,
        DumpCompletionCommand::class,
        HelpCommand::class,
        ScheduleRunCommand::class,
        ScheduleListCommand::class,
        ScheduleFinishCommand::class,
        VendorPublishCommand::class,
        StubPublishCommand::class,
    ],

    // Laravel Zero's own tools, such as app:rename, change Guppi
    // itself, so they only exist inside Guppi's repository.
    'remove' => realpath((string) getcwd()) === realpath(base_path())
        ? []
        : [
            BuildCommand::class,
            InstallCommand::class,
            MakeCommand::class,
            RenameCommand::class,
            StubPublishCommand::class,
            TestMakeCommand::class,
            TestCommand::class,
        ],
];
