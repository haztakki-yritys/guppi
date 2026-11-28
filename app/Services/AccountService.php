<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\AccountProvider;
use App\Exceptions\InvalidProjectSettingsException;
use App\Files\SecretsFile;
use App\Settings\UserSettings;
use Illuminate\Support\Facades\File;

readonly class AccountService
{
    /**
     * @return list<string>
     */
    public function names(AccountProvider $provider): array
    {
        $files = File::glob($this->folder($provider) . '/*.env');

        $names = array_values(array_filter(
            array_map(fn (string $file) => basename($file, '.env'), $files),
            $this->isValidName(...),
        ));

        sort($names);

        return $names;
    }

    public function file(AccountProvider $provider, string $name): SecretsFile
    {
        if (! $this->isValidName($name)) {
            throw InvalidProjectSettingsException::invalid(
                "accounts.{$provider->value}",
                'an account name made of lowercase letters, numbers and dashes',
            );
        }

        return new SecretsFile($this->folder($provider) . "/{$name}.env");
    }

    public function exists(AccountProvider $provider, string $name): bool
    {
        return $this->isValidName($name) && File::exists($this->file($provider, $name)->path);
    }

    public function rename(AccountProvider $provider, string $from, string $to): void
    {
        File::move($this->file($provider, $from)->path, $this->file($provider, $to)->path);
    }

    public function forget(AccountProvider $provider, string $name): void
    {
        File::delete($this->file($provider, $name)->path);
    }

    public function isValidName(string $name): bool
    {
        return preg_match('/^[a-z0-9][a-z0-9-]{0,62}$/D', $name) === 1;
    }

    private function folder(AccountProvider $provider): string
    {
        return UserSettings::accountsFolder() . '/' . $provider->value;
    }
}
