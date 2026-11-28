<?php

declare(strict_types=1);

namespace App\Commands;

use App\Console\GuppiCommand;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

use function Laravel\Prompts\info;
use function Laravel\Prompts\table;

#[Signature('access')]
#[Description('List the addresses that sit behind Cloudflare Access and who may open them.')]
class AccessCommand extends GuppiCommand
{
    public function handle(): int
    {
        $access = $this->project()->access();

        if ($access->applications === []) {
            info('Nothing sits behind Cloudflare Access yet. Add an address with guppi access:add.');

            return self::SUCCESS;
        }

        table(
            headers: ['Name', 'Address'],
            rows: array_map(
                fn (string $name, string|array $application) => [
                    $name,
                    is_string($application) ? $application : $application['domain'],
                ],
                array_keys($access->applications),
                $access->applications,
            ),
        );

        $this->components->twoColumnDetail('People', implode(', ', $access->emails) ?: 'None');

        $this->components->twoColumnDetail('Email domains', implode(', ', $access->emailDomains) ?: 'None');

        return self::SUCCESS;
    }
}
