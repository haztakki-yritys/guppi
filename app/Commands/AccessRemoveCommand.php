<?php

declare(strict_types=1);

namespace App\Commands;

use App\Console\GuppiCommand;
use App\Files\SettingsFile;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

use function Laravel\Prompts\info;
use function Laravel\Prompts\warning;

#[Signature('access:remove {name : The name the address was added with}')]
#[Description('Remove an address from behind Cloudflare Access.')]
class AccessRemoveCommand extends GuppiCommand
{
    public function handle(): int
    {
        $name = $this->argument('name');

        if (! array_key_exists($name, $this->project()->access()->applications)) {
            warning("Nothing called “{$name}” sits behind Cloudflare Access.");

            return self::FAILURE;
        }

        new SettingsFile($this->project())->update(function (array $settings) use ($name) {
            unset($settings['access']['applications'][$name]);

            return $settings;
        });

        info('Saved. Run guppi access:apply to update Cloudflare.');

        return self::SUCCESS;
    }
}
