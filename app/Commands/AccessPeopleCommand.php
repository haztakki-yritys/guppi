<?php

declare(strict_types=1);

namespace App\Commands;

use App\Console\GuppiCommand;
use App\Files\SettingsFile;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Support\Collection;

use function Laravel\Prompts\info;
use function Laravel\Prompts\text;

#[Signature('access:people {--email=* : Let this email address sign in} {--domain=* : Let every address at this email domain sign in} {--remove-email=* : Stop this email address signing in} {--remove-domain=* : Stop this email domain signing in}')]
#[Description('Choose who may open the addresses behind Cloudflare Access.')]
class AccessPeopleCommand extends GuppiCommand
{
    public function handle(): int
    {
        $current = $this->project()->access();

        [$emails, $domains] = $this->hasChangeOptions()
            ? [
                $this->changed($current->emails, 'email', 'remove-email'),
                $this->changed($current->emailDomains, 'domain', 'remove-domain'),
            ]
            : $this->askForPeople($current->emails, $current->emailDomains);

        new SettingsFile($this->project())->update(function (array $settings) use ($emails, $domains) {
            $settings['access']['emails'] = $emails;
            $settings['access']['email_domains'] = $domains;

            return $settings;
        });

        info('Saved. Run guppi access:apply to update Cloudflare.');

        return self::SUCCESS;
    }

    private function hasChangeOptions(): bool
    {
        return Collection::make(['email', 'domain', 'remove-email', 'remove-domain'])->contains(
            fn (string $option) => $this->option($option) !== [],
        );
    }

    /**
     * @param  list<string>  $current
     * @return list<string>
     */
    private function changed(array $current, string $addOption, string $removeOption): array
    {
        return Collection::make($current)
            ->merge($this->option($addOption))
            ->map(fn (string $value) => strtolower(trim($value)))
            ->diff(array_map(fn (string $value) => strtolower(trim($value)), $this->option($removeOption)))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @param  list<string>  $emails
     * @param  list<string>  $domains
     * @return array{list<string>, list<string>}
     */
    private function askForPeople(array $emails, array $domains): array
    {
        return [
            $this->split(text(
                'Email addresses that may sign in',
                default: implode(', ', $emails),
                hint: 'Separate them with commas. Leave it empty to allow nobody by address.',
            )),
            $this->split(text(
                'Email domains whose addresses may all sign in',
                default: implode(', ', $domains),
                hint: 'Separate them with commas, such as example.com.',
            )),
        ];
    }

    /**
     * @return list<string>
     */
    private function split(string $answer): array
    {
        return Collection::make(explode(',', $answer))
            ->map(fn (string $value) => strtolower(trim($value)))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }
}
