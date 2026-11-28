<?php

declare(strict_types=1);

namespace App\Commands;

use App\Console\GuppiCommand;
use App\Data\AccessApplication;
use App\Data\AccessChangeSet;
use App\Enums\AccountToken;
use App\Services\AccessService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

use function Laravel\Prompts\error;
use function Laravel\Prompts\info;
use function Laravel\Prompts\spin;

#[Signature('access:apply')]
#[Description('Make Cloudflare Access match guppi.yml.')]
class AccessApplyCommand extends GuppiCommand
{
    public function handle(AccessService $cloudflare): int
    {
        $this->askForMissingTokens(AccountToken::Cloudflare, AccountToken::CloudflareAccount);

        $settings = $this->project()->access();

        if ($settings->applications !== [] && $settings->emails === [] && $settings->emailDomains === []) {
            error('Choose who may sign in first with guppi access:people.');

            return self::FAILURE;
        }

        $existing = spin(fn () => $cloudflare->applications(), 'Reading Cloudflare Access…');

        $policies = $settings->applications === []
            ? null
            : spin(fn () => $cloudflare->savePolicies($settings), 'Saving who may sign in…');

        $changes = AccessChangeSet::between($settings, $existing, $policies);

        spin(function () use ($changes, $cloudflare, $policies) {
            $changes->toCreate->each(
                fn (AccessApplication $application) => $cloudflare->create($application, $policies),
            );

            $changes->toUpdate->each(fn (array $pair) => $cloudflare->update($pair[0], $pair[1], $policies));

            $changes->toDelete->each(fn (AccessApplication $application) => $cloudflare->delete($application));
        }, 'Updating Cloudflare Access…');

        foreach ($changes->toCreate as $application) {
            $this->components->twoColumnDetail($application->domain, '<fg=green>Added</>');
        }

        foreach ($changes->toUpdate as [, $application]) {
            $this->components->twoColumnDetail($application->domain, 'Updated');
        }

        foreach ($changes->toDelete as $application) {
            $this->components->twoColumnDetail($application->domain, '<fg=yellow>Removed</>');
        }

        info('Cloudflare Access matches guppi.yml.');

        return self::SUCCESS;
    }
}
