<?php

declare(strict_types=1);

namespace App\Commands;

use App\Console\GuppiCommand;
use App\Exceptions\InvalidEnvironmentNameException;
use App\Exceptions\InvalidProjectSettingsException;
use App\Files\DestinationFile;
use App\Files\SettingsFile;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Support\Arr;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\info;
use function Laravel\Prompts\note;
use function Laravel\Prompts\text;
use function Laravel\Prompts\warning;

#[Signature('environment:add {name? : The environment’s name, such as qa} {--branch=* : Branches that deploy to it, such as release/*} {--protected : Ask before anything changes it} {--domain= : The domain it answers on}')]
#[Description('Add an environment that shares the server, with its own Kamal destination.')]
class EnvironmentAddCommand extends GuppiCommand
{
    public function handle(): int
    {
        $name = $this->environmentName();

        $branches = $this->branches();

        $protected =
            $this->option('protected')
            || $this->input->isInteractive()
            && confirm(
                "Ask before anything changes “{$name}”?",
                default: false,
                hint: 'Production is protected like this.',
            );

        $destination = new DestinationFile($this->project()->root, $name);

        if (! $destination->exists()) {
            $destination->write();

            info('Created config/deploy.' . $name . '.yml.');
        }

        if ($destination->copySecrets()) {
            info(
                "Copied .kamal/secrets to .kamal/secrets.{$name}, because Kamal reads only that file for “{$name}”. Change anything it should not share with production.",
            );
        }

        $this->saveEnvironment($name, $branches, $protected);

        info("Added “{$name}”.");

        $this->noteSharedAccessories($destination, $name);

        return $this->addDomain($name);
    }

    private function environmentName(): string
    {
        $name =
            $this->argument('name')
            ?? (
                $this->input->isInteractive()
                    ? text(
                        'Environment name',
                        placeholder: 'qa',
                        required: true,
                        validate: fn (string $value) => $this->problemWithName($value),
                    ) : null
            );

        if ($name === null) {
            throw InvalidProjectSettingsException::invalid(
                'name',
                'a new environment name made of lowercase letters, numbers and dashes',
            );
        }

        $problem = $this->problemWithName($name);

        if ($problem !== null) {
            throw InvalidEnvironmentNameException::because($problem);
        }

        return $name;
    }

    private function problemWithName(string $name): ?string
    {
        return match (true) {
            preg_match('/^[a-z][a-z0-9-]{0,30}$/D', $name) !== 1 => 'Use lowercase letters, numbers and dashes.',
            $this->project()->environments()->has($name) => "“{$name}” already exists.",
            in_array($name, ['preview', 'previews'], true) => 'Previews already use that name.',
            default => null,
        };
    }

    /**
     * @return list<string>
     */
    private function branches(): array
    {
        $branches = $this->option('branch');

        if ($branches !== [] || ! $this->input->isInteractive()) {
            return array_values($branches);
        }

        $answer = text(
            'Branches that deploy to it',
            placeholder: 'release/*',
            hint: 'Separate several with commas. Leave it empty to deploy only by hand.',
        );

        return array_values(array_filter(array_map(trim(...), explode(',', $answer))));
    }

    /**
     * @param  list<string>  $branches
     */
    private function saveEnvironment(string $name, array $branches, bool $protected): void
    {
        new SettingsFile($this->project())->update(function (array $settings) use ($name, $branches, $protected) {
            $settings['environments'][$name] = array_filter([
                'destination' => $name,
                'protected' => $protected,
                'branch' => count($branches) === 1 ? $branches[0] : $branches,
            ]);

            return $settings;
        });
    }

    private function noteSharedAccessories(DestinationFile $destination, string $name): void
    {
        $accessories = $destination->accessoryNames();

        if (count($accessories) === 1) {
            note(
                "Give the {$accessories[0]} accessory its own port in config/deploy.{$name}.yml, because production’s already uses it on the server.",
            );
        }

        if (count($accessories) > 1) {
            note(
                'Give the '
                . Arr::join($accessories, ', ', ' and ')
                . " accessories their own ports in config/deploy.{$name}.yml, because production’s already use them on the server.",
            );
        }
    }

    private function addDomain(string $name): int
    {
        $domain =
            $this->option('domain')
            ?? (
                $this->input->isInteractive()
                    ? text(
                        'Domain it answers on',
                        placeholder: "{$name}.example.com",
                        hint: 'Leave it empty to add one later with guppi domain:add.',
                    )
                    : ''
            );

        if (trim((string) $domain) === '') {
            warning(
                "Run guppi domain:add -e {$name} before you deploy it, so it doesn’t answer on production’s domains.",
            );

            return self::SUCCESS;
        }

        $exitCode = $this->call('domain:add', ['domains' => [trim($domain)], '--environment' => $name]);

        if ($exitCode !== self::SUCCESS) {
            warning("“{$name}” is saved. Run guppi domain:add -e {$name} {$domain} once the problem is fixed.");
        }

        return $exitCode;
    }
}
