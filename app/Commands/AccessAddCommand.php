<?php

declare(strict_types=1);

namespace App\Commands;

use App\Console\GuppiCommand;
use App\Files\SettingsFile;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

use function Laravel\Prompts\info;

#[Signature('access:add {name : A short name, such as Admin} {address : The address to protect, such as example.com/admin or *-preview.example.com} {--service-tokens : Also let Cloudflare service tokens in, such as GitHub Actions’}')]
#[Description('Put an address behind Cloudflare Access.')]
class AccessAddCommand extends GuppiCommand
{
    public function handle(): int
    {
        new SettingsFile($this->project())->update(function (array $settings) {
            $existing = $settings['access']['applications'][$this->argument('name')] ?? null;

            $allowsServiceTokens = $this->option('service-tokens') || ($existing['service_tokens'] ?? false);

            $settings['access']['applications'][$this->argument('name')] = $allowsServiceTokens
                ? ['domain' => $this->argument('address'), 'service_tokens' => true]
                : $this->argument('address');

            return $settings;
        });

        info('Saved. Run guppi access:apply to update Cloudflare.');

        return self::SUCCESS;
    }
}
