<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\ReportedToUser;
use App\Data\Project;
use App\Services\DateFormatService;
use App\Services\SecretService;
use App\Services\TerminalService;
use App\Settings\UserSettings;
use DateTimeZone;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Project::class, fn () => Project::discover((string) getcwd()));

        $this->app->singleton(SecretService::class);

        $this->app->singleton(TerminalService::class, fn () => TerminalService::detect());

        $this->app->singleton(UserSettings::class, fn () => UserSettings::load());

        $this->app->singleton(
            DateFormatService::class,
            fn (Application $app) => new DateFormatService($this->displayTimezone($app)),
        );
    }

    private function displayTimezone(Application $app): string
    {
        $userTimezone = $app->make(UserSettings::class)->timezone();

        if ($userTimezone !== null && in_array($userTimezone, DateTimeZone::listIdentifiers(), true)) {
            return $userTimezone;
        }

        try {
            return $app->make(Project::class)->timezone() ?? DateFormatService::fallbackTimezone();
        } catch (ReportedToUser) {
            return DateFormatService::fallbackTimezone();
        }
    }
}
