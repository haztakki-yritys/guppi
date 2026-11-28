<?php

declare(strict_types=1);

namespace App\Concerns;

use App\Data\Project;
use App\Enums\AccountProvider;
use App\Enums\AccountToken;
use App\Files\SettingsFile;
use App\Services\AccountService;
use App\Services\SecretService;
use Illuminate\Support\Facades\App;

use function Laravel\Prompts\info;
use function Laravel\Prompts\password;
use function Laravel\Prompts\select;
use function Laravel\Prompts\text;

/**
 * Tokens are saved once per account on this machine, and
 * each project remembers which account it uses.
 */
trait ChoosesAccount
{
    protected function askForMissingTokens(AccountToken ...$tokens): void
    {
        if (! $this->input->isInteractive()) {
            return;
        }

        foreach ($tokens as $token) {
            if ($this->comesFromElsewhere($token)) {
                continue;
            }

            $account = $this->chooseAccount($token->provider());

            if (App::make(AccountService::class)->file($token->provider(), $account)->find($token->value) === null) {
                $this->saveToken($token, $account);
            }
        }
    }

    private function comesFromElsewhere(AccountToken $token): bool
    {
        $secrets = App::make(SecretService::class);

        $hasNoSavedAccounts = App::make(AccountService::class)->names($token->provider()) === [];

        return
            $secrets->isInProjectFile($token->value)
            || $hasNoSavedAccounts
            && $secrets->find($token->value) !== null;
    }

    private function chooseAccount(AccountProvider $provider): string
    {
        $secrets = App::make(SecretService::class);

        if ($secrets->hasChosenAccount($provider)) {
            return (string) $secrets->accountFor($provider);
        }

        $name = $this->pickAccount($provider);

        $this->rememberAccount($provider, $name);

        info("This project uses the “{$name}” {$provider->label()} account.");

        return $name;
    }

    private function pickAccount(AccountProvider $provider): string
    {
        $saved = App::make(AccountService::class)->names($provider);

        if ($saved === []) {
            return $this->askForNewAccountName($provider);
        }

        $choice = (string) select(
            "Which {$provider->label()} account does this project use?",
            array_combine($saved, $saved) + [$this->newAccountChoice() => 'Add another account'],
        );

        return $choice === $this->newAccountChoice() ? $this->askForNewAccountName($provider) : $choice;
    }

    private function askForNewAccountName(AccountProvider $provider): string
    {
        $accounts = App::make(AccountService::class);

        return text(
            "Name this {$provider->label()} account",
            placeholder: 'acme',
            required: true,
            validate: fn (string $name) => match (true) {
                ! $accounts->isValidName($name) => 'Use lowercase letters, numbers and dashes.',
                in_array($name, $accounts->names($provider), true) => 'An account already has that name.',
                default => null,
            },
            hint: 'Such as the company it belongs to. Other projects can choose it by this name.',
        );
    }

    private function rememberAccount(AccountProvider $provider, string $name): void
    {
        new SettingsFile(App::make(Project::class))->update(function (array $settings) use ($provider, $name) {
            $settings['accounts'][$provider->value] = $name;

            return $settings;
        });

        App::make(SecretService::class)->useAccount($provider, $name);
    }

    private function saveToken(AccountToken $token, string $account): void
    {
        $ask = $token->isSecret() ? password(...) : text(...);

        $value = trim($ask($token->label(), required: true, hint: $token->hint()));

        App::make(AccountService::class)->file($token->provider(), $account)->put($token->value, $value);

        info("Saved the {$token->label()} in the “{$account}” account on this machine.");
    }

    private function newAccountChoice(): string
    {
        return ' new';
    }
}
