<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\Environment;
use Illuminate\Support\Str;

readonly class MaintenanceService
{
    public function __construct(
        private ArtisanService $artisan,
    ) {}

    public function goDown(Environment $environment, string $bypassSecret): void
    {
        $this->artisan->output($environment, ['down', "--secret={$bypassSecret}"]);
    }

    public function comeUp(Environment $environment): void
    {
        $this->artisan->output($environment, ['up']);
    }

    public function bypassUrl(Environment $environment, string $bypassSecret): string
    {
        return Str::finish($this->setting($environment, 'app.url'), '/') . $bypassSecret;
    }

    /**
     * Laravel's file driver keeps the flag inside one container,
     * so the other containers and later releases stay up.
     */
    public function onlyAffectsOneContainer(Environment $environment): bool
    {
        return $this->setting($environment, 'app.maintenance.driver') === 'file';
    }

    private function setting(Environment $environment, string $key): string
    {
        $code = 'echo config(' . var_export($key, true) . ');';

        return trim($this->artisan->output($environment, ['tinker', "--execute={$code}"]));
    }
}
