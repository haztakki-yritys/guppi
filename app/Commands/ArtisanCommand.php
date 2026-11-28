<?php

declare(strict_types=1);

namespace App\Commands;

use App\Attributes\LaravelOnly;
use App\Console\EnvironmentCommand;
use App\Services\ArtisanService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Support\Str;
use Symfony\Component\Console\Input\ArgvInput;

#[LaravelOnly]
#[Signature('artisan {arguments* : The Artisan command and everything after it} {--force : Skip the confirmation for protected environments}')]
#[Description('Run an Artisan command in an environment.')]
class ArtisanCommand extends EnvironmentCommand
{
    public function handle(ArtisanService $artisan): int
    {
        $this->ensureEnvironmentChangeIsConfirmed('run Artisan');

        return $artisan->interactive($this->environment(), $this->artisanArguments(), $this->outputWriter());
    }

    protected function configureDefaults(): void
    {
        parent::configureDefaults();

        $this->ignoreValidationErrors();
    }

    /**
     * Artisan's own --force, as in migrate --force, must not
     * skip Guppi's confirmation, so only a --force
     * before the Artisan command counts.
     */
    #[\Override]
    protected function wasForced(): bool
    {
        if (! $this->input instanceof ArgvInput) {
            return (bool) $this->option('force');
        }

        return in_array('--force', $this->guppiOptions(), true);
    }

    /**
     * Artisan's own --env, as in migrate --env=testing, is passed on.
     */
    #[\Override]
    protected function usedLaravelEnvironmentOption(): bool
    {
        if (! $this->input instanceof ArgvInput) {
            return false;
        }

        return array_any($this->guppiOptions(), fn (string $token) => Str::startsWith($token, '--env'));
    }

    /**
     * Guppi's own options come before the Artisan command, and everything
     * from the command onwards is passed on as typed.
     *
     * @return list<string>
     */
    private function artisanArguments(): array
    {
        if (! $this->input instanceof ArgvInput) {
            return $this->argument('arguments');
        }

        return array_slice($this->input->getRawTokens(strip: true), count($this->guppiOptions()));
    }

    /**
     * @return list<string>
     */
    private function guppiOptions(): array
    {
        $tokens = $this->input instanceof ArgvInput ? $this->input->getRawTokens(strip: true) : [];

        $options = [];

        while ($tokens !== [] && Str::startsWith($tokens[0], '-')) {
            $option = array_shift($tokens);

            $options[] = $option;

            if (in_array($option, ['-e', '--environment'], true) && $tokens !== []) {
                $options[] = array_shift($tokens);
            }
        }

        return $options;
    }
}
