<?php

declare(strict_types=1);

namespace App\Settings;

use App\Exceptions\InvalidProjectSettingsException;
use DateTimeZone;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

readonly class UserSettings
{
    /**
     * @param  array<string, mixed>  $settings
     */
    public function __construct(
        private array $settings,
    ) {}

    public static function load(): self
    {
        $path = self::path();

        if (! is_file($path)) {
            return new self([]);
        }

        try {
            $settings = Yaml::parseFile($path) ?? [];
        } catch (ParseException $problem) {
            throw InvalidProjectSettingsException::unreadable($path, $problem->getMessage());
        }

        if (! is_array($settings)) {
            throw InvalidProjectSettingsException::unreadable($path, 'It should hold settings such as timezone.');
        }

        if (isset($settings['timezone']) && ! in_array($settings['timezone'], DateTimeZone::listIdentifiers(), true)) {
            throw InvalidProjectSettingsException::invalid('timezone', "a time zone such as Europe/London in {$path}");
        }

        return new self($settings);
    }

    public static function path(): string
    {
        return self::folder() . '/config.yml';
    }

    public static function accountsFolder(): string
    {
        return self::folder() . '/accounts';
    }

    public static function keysFolder(): string
    {
        return self::folder() . '/keys';
    }

    public function timezone(): ?string
    {
        return $this->settings['timezone'] ?? null;
    }

    private static function folder(): string
    {
        $configHome = getenv('XDG_CONFIG_HOME') ?: getenv('HOME') . '/.config';

        return $configHome . '/guppi';
    }
}
