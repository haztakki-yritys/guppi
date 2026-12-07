<?php

declare(strict_types=1);

namespace App\Commands;

use App\Attributes\WorksWithoutProject;
use App\Console\GuppiCommand;
use App\Data\Project;
use App\Enums\AccountProvider;
use App\Enums\AccountToken;
use App\Exceptions\ConfirmationRequiredException;
use App\Exceptions\ProjectNotFoundException;
use App\Exceptions\UnknownAccountException;
use App\Files\SettingsFile;
use App\Services\AccountService;
use App\Services\SecretService;
use Illuminate\Support\Facades\App;

use function Laravel\Prompts\password;
use function Laravel\Prompts\select;
use function Laravel\Prompts\text;

#[WorksWithoutProject]
abstract class AccountCommand extends GuppiCommand
{
    protected function chosenProvider(?string $accountArgument = null): AccountProvider
    {
        $argument = $this->argument('provider');

        if ($argument !== null) {
            $provider = AccountProvider::tryFrom(strtolower((string) $argument));

            $isAccountName = $accountArgument !== null
                && ($provider === null || $this->namesAnAccountRatherThanAProvider($provider, $accountArgument));

            return match (true) {
                $isAccountName => $this->providerOfAccount((string) $argument, (string) $accountArgument),
                $provider !== null => $provider,
                default => throw UnknownAccountException::unknownProvider((string) $argument),
            };
        }

        $this->ensureCanAsk('the provider, such as hetzner');

        return AccountProvider::from(select('Which provider?', array_combine(
            array_map(fn (AccountProvider $provider) => $provider->value, AccountProvider::cases()),
            array_map(fn (AccountProvider $provider) => $provider->label(), AccountProvider::cases()),
        )));
    }

    protected function savedAccount(AccountProvider $provider, string $argument, string $question): string
    {
        $saved = $this->accounts()->names($provider);

        $name = $this->argument($argument);

        if ($name === null) {
            if ($saved === []) {
                throw UnknownAccountException::noneSaved($provider);
            }

            $this->ensureCanAsk('the account’s name');

            $name = select($question, array_combine($saved, $saved));
        }

        if (! $this->accounts()->exists($provider, (string) $name)) {
            throw UnknownAccountException::named($provider, (string) $name, $saved);
        }

        return (string) $name;
    }

    protected function newAccountName(AccountProvider $provider, string $argument, string $question): string
    {
        $name = $this->argument($argument);

        if ($name === null) {
            $this->ensureCanAsk('a name for the account');

            $name = text(
                $question,
                placeholder: 'acme',
                required: true,
                validate: fn (string $name) => match (true) {
                    ! $this->accounts()->isValidName($name) => 'Use lowercase letters, numbers and dashes.',
                    $this->accounts()->exists($provider, $name) => 'An account already has that name.',
                    default => null,
                },
                hint: 'Such as the company it belongs to. Projects choose it by this name.',
            );
        }

        $this->ensureNameIsFree($provider, (string) $name);

        return (string) $name;
    }

    /**
     * Every token is read before any is saved, so a missing
     * one never leaves a half made account behind.
     *
     * @param  list<AccountToken>  $tokens
     */
    protected function saveTokens(array $tokens, string $account): void
    {
        if ($tokens === []) {
            throw UnknownAccountException::needsTokenInEnvironment(AccountToken::Cloudflare);
        }

        $values = [];

        foreach ($tokens as $token) {
            $values[$token->value] = $this->input->isInteractive()
                ? $this->promptFor($token)
                : $this->tokenFromEnvironment($token);
        }

        foreach ($tokens as $token) {
            $this->accounts()->file($token->provider(), $account)->put($token->value, $values[$token->value]);
        }
    }

    protected function askForToken(AccountToken $token, string $account): void
    {
        $value = $this->input->isInteractive() ? $this->promptFor($token) : $this->tokenFromEnvironment($token);

        $this->accounts()->file($token->provider(), $account)->put($token->value, $value);
    }

    protected function ensureCanAsk(string $answer): void
    {
        if (! $this->input->isInteractive()) {
            throw ConfirmationRequiredException::forAnswer($answer);
        }
    }

    /**
     * Account commands work outside a project too, so a
     * missing guppi.yml means there's nothing to mark.
     */
    protected function currentProject(): ?Project
    {
        try {
            return $this->project();
        } catch (ProjectNotFoundException) {
            return null;
        }
    }

    protected function accountUsedHere(AccountProvider $provider): ?string
    {
        return $this->currentProject() === null ? null : App::make(SecretService::class)->accountFor($provider);
    }

    protected function useAccountHere(AccountProvider $provider, string $name): void
    {
        new SettingsFile($this->project())->update(function (array $settings) use ($provider, $name) {
            $settings['accounts'][$provider->value] = $name;

            return $settings;
        });

        App::forgetInstance(SecretService::class);
    }

    protected function accounts(): AccountService
    {
        return App::make(AccountService::class);
    }

    private function promptFor(AccountToken $token): string
    {
        $ask = $token->isSecret() ? password(...) : text(...);

        return trim($ask($token->label(), required: true, hint: $token->hint()));
    }

    /**
     * Without a terminal the token comes from the environment variable
     * of the same name, so a script can set a machine up without
     * the token ever showing in its command line or history.
     */
    private function tokenFromEnvironment(AccountToken $token): string
    {
        $value = trim((string) getenv($token->value));

        if ($value === '') {
            throw UnknownAccountException::needsTokenInEnvironment($token);
        }

        return $value;
    }

    private function ensureNameIsFree(AccountProvider $provider, string $name): void
    {
        if (! $this->accounts()->isValidName($name)) {
            throw UnknownAccountException::invalidName($name);
        }

        if ($this->accounts()->exists($provider, $name)) {
            throw UnknownAccountException::alreadyExists($provider, $name);
        }
    }

    /**
     * A provider's name is read as an account's when an account has that name
     * and the other arguments leave room for the provider to follow it.
     */
    /**
     * A provider's name is read as an account's when an account has that name, the
     * last argument is free for the shift, and what follows isn't one of its accounts.
     */
    private function namesAnAccountRatherThanAProvider(AccountProvider $provider, string $accountArgument): bool
    {
        $arguments = array_keys($this->getDefinition()->getArguments());

        $following = $this->argument($accountArgument);

        return $this->argument((string) end($arguments)) === null
            && $this->providersWithAccount($provider->value) !== []
            && ($following === null || ! $this->accounts()->exists($provider, (string) $following));
    }

    /**
     * @return list<AccountProvider>
     */
    private function providersWithAccount(string $name): array
    {
        return array_values(array_filter(
            AccountProvider::cases(),
            fn (AccountProvider $provider) => $this->accounts()->exists($provider, $name),
        ));
    }

    private function providerOfAccount(string $name, string $accountArgument): AccountProvider
    {
        $providers = $this->providersWithAccount($name);

        $provider = match (count($providers)) {
            0 => throw UnknownAccountException::unknownProviderOrAccount($name),
            1 => $providers[0],
            default => $this->askWhichProviderOf($name, $providers),
        };

        $this->shiftArgumentsAlong($accountArgument, $provider);

        return $provider;
    }

    /**
     * @param  list<AccountProvider>  $providers
     */
    private function askWhichProviderOf(string $name, array $providers): AccountProvider
    {
        if (! $this->input->isInteractive()) {
            throw UnknownAccountException::ambiguous($name, $providers, (string) $this->getName());
        }

        return AccountProvider::from(select("Which “{$name}” account?", array_combine(
            array_map(fn (AccountProvider $provider) => $provider->value, $providers),
            array_map(fn (AccountProvider $provider) => $provider->label(), $providers),
        )));
    }

    private function shiftArgumentsAlong(string $accountArgument, AccountProvider $provider): void
    {
        $names = array_keys($this->getDefinition()->getArguments());

        $moving = array_slice($names, (int) array_search($accountArgument, $names, true));

        $values = [$this->argument('provider'), ...array_map(fn (string $name) => $this->argument($name), $moving)];

        if (end($values) !== null) {
            throw UnknownAccountException::tooManyArguments((string) $this->getName());
        }

        foreach ($moving as $index => $name) {
            $this->input->setArgument($name, $values[$index]);
        }

        $this->input->setArgument('provider', $provider->value);
    }
}
