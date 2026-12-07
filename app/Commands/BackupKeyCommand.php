<?php

declare(strict_types=1);

namespace App\Commands;

use App\Console\GuppiCommand;
use App\Exceptions\BackupException;
use App\Exceptions\ConfirmationRequiredException;
use App\Files\SettingsFile;
use App\Services\SecretService;
use App\Settings\UserSettings;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\info;
use function Laravel\Prompts\note;
use function Laravel\Prompts\warning;

#[Signature('backup:key {--path= : Where to save the private key} {--force : Replace the existing key without asking}')]
#[Description('Create the key that encrypts backups.')]
class BackupKeyCommand extends GuppiCommand
{
    public function handle(SecretService $secretService): int
    {
        if ($this->project()->backups()->hasPublicKey() && ! $this->replacingIsConfirmed()) {
            return self::FAILURE;
        }

        $path = $this->option('path') ?? $this->defaultPath();

        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0700, recursive: true);
        }

        $this->ensureKeyFileIsFree($path);

        $publicKey = $this->generateKey($path);

        new SettingsFile($this->project())->update(function (array $settings) use ($publicKey) {
            $settings['backups']['public_key'] = $publicKey;

            return $settings;
        });

        $this->keepOldKeyForRestores($secretService);

        $secretService->put('BACKUP_PRIVATE_KEY_FILE', $path);

        info("Saved the private key to {$path} and the public key to guppi.yml.");

        note(
            $this->project()->backups()->destinations->isEmpty()
                ? 'Next, choose where backups go with guppi backup:destination <name>.'
                : 'Run guppi backup:install so new backups use the new key.',
        );

        warning(
            'Without the private key, nobody can restore a backup. Store a copy in your password manager and somewhere offline.',
        );

        return self::SUCCESS;
    }

    private function keepOldKeyForRestores(SecretService $secretService): void
    {
        $previous = $secretService->find('BACKUP_PRIVATE_KEY_FILE');

        if ($previous === null) {
            return;
        }

        $older = array_filter(explode(',', $secretService->find('BACKUP_OLD_PRIVATE_KEY_FILES') ?? ''));

        $secretService->put('BACKUP_OLD_PRIVATE_KEY_FILES', implode(',', array_unique([$previous, ...$older])));
    }

    private function replacingIsConfirmed(): bool
    {
        warning('This project already has a backup key. Existing backups still need the old private key to restore.');

        if ($this->option('force')) {
            return true;
        }

        if (! $this->input->isInteractive()) {
            throw ConfirmationRequiredException::forAnswer('--force');
        }

        return confirm('Create a new key anyway?', default: false);
    }

    private function generateKey(string $path): string
    {
        if (Process::run(['sh', '-c', 'command -v age-keygen'])->failed()) {
            throw BackupException::missingTool('age-keygen');
        }

        $generated = Process::run(['age-keygen', '--output', $path]);

        if ($generated->failed()) {
            throw BackupException::keyNotCreated(trim($generated->errorOutput()));
        }

        return trim(Str::after($generated->errorOutput(), 'Public key:'));
    }

    private function ensureKeyFileIsFree(string $path): void
    {
        if (file_exists($path)) {
            throw BackupException::keyFileExists($path);
        }
    }

    /**
     * Each key gets its own file named after the project and the day, so a
     * new key never overwrites an old one that older backups still need.
     */
    private function defaultPath(): string
    {
        $fileName = Str::slug($this->project()->name()) . '-backups-' . date('Y-m-d-His') . '.txt';

        return UserSettings::keysFolder() . '/' . $fileName;
    }
}
