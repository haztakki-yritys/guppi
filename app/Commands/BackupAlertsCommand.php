<?php

declare(strict_types=1);

namespace App\Commands;

use App\Console\GuppiCommand;
use App\Files\SettingsFile;
use App\Services\SecretService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

use function Laravel\Prompts\error;
use function Laravel\Prompts\info;
use function Laravel\Prompts\password;
use function Laravel\Prompts\text;

#[Signature('backup:alerts {emails?* : The addresses that get an email when a backup fails} {--none : Send no alert emails}')]
#[Description('Choose who gets an email when a backup fails.')]
class BackupAlertsCommand extends GuppiCommand
{
    public function handle(SecretService $secretService): int
    {
        $emails = match (true) {
            (bool) $this->option('none') => [],
            $this->argument('emails') !== [] => $this->argument('emails'),
            default => $this->askForEmails(),
        };

        if (! $this->allValid(implode(',', $emails))) {
            error('Use valid email addresses, such as ops@example.com.');

            return self::FAILURE;
        }

        if ($emails !== []) {
            $this->askForMissingMailSettings($secretService);
        }

        new SettingsFile($this->project())->update(function (array $settings) use ($emails) {
            $settings['backups']['alerts'] = array_values($emails);

            return $settings;
        });

        info('Saved. Run guppi backup:install so the server uses the new addresses.');

        return self::SUCCESS;
    }

    /**
     * The server sends alerts through SMTP, such as a Cloudflare or
     * Postmark account, so install needs these before it can run.
     */
    private function askForMissingMailSettings(SecretService $secretService): void
    {
        if (! $this->input->isInteractive()) {
            return;
        }

        foreach ($this->mailSettings() as $name => [$label, $hint, $secret]) {
            if ($secretService->find($name) !== null) {
                continue;
            }

            $ask = $secret ? password(...) : text(...);

            $secretService->put($name, trim($ask($label, required: true, hint: $hint)));
        }
    }

    /**
     * @return array<string, array{string, string, bool}>
     */
    private function mailSettings(): array
    {
        return [
            'ALERT_FROM' => ['Send alerts from', 'An address your mail service may send from.', false],
            'ALERT_SMTP_URL' => ['SMTP server', 'Such as smtps://smtp.example.com:465', false],
            'ALERT_SMTP_USERNAME' => ['SMTP username', 'From your mail service.', false],
            'ALERT_SMTP_PASSWORD' => ['SMTP password', 'From your mail service.', true],
        ];
    }

    /**
     * @return list<string>
     */
    private function askForEmails(): array
    {
        $answer = text(
            label: 'Email addresses, separated by commas',
            default: implode(', ', $this->project()->backups()->alertRecipients),
            required: true,
            validate: fn (string $value) => $this->allValid($value) ? null : 'Enter valid email addresses.',
        );

        return $this->split($answer);
    }

    private function allValid(string $value): bool
    {
        foreach ($this->split($value) as $email) {
            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<string>
     */
    private function split(string $value): array
    {
        return array_values(array_filter(array_map(trim(...), explode(',', $value))));
    }
}
