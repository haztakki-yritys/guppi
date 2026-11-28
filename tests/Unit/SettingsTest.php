<?php

declare(strict_types=1);

use App\Data\AccessApplication;
use App\Data\AccessChangeSet;
use App\Data\AccessPolicySet;
use App\Data\FirewallRuleSet;
use App\Data\LifecycleRule;
use App\Data\Preview;
use App\Data\Project;
use App\Exceptions\InvalidProjectSettingsException;
use App\Files\SettingsFile;
use App\Services\SecretService;
use App\Settings\BackupRetention;
use Illuminate\Support\Collection;

it('matches branches to environments, with wildcards', function (string $branch, ?string $environment) {
    $project = Project::fromSettings('/projects/app', exampleSettings());

    expect($project->environmentForBranch($branch)?->name)->toBe($environment);
})
    ->with([
        ['master',           'production'],
        ['qa',               'qa'],
        ['release/2026-12',  'qa'],
        ['feature/checkout', null],
    ]);

it('reads the backup settings with sensible defaults', function () {
    $backups = Project::fromSettings('/projects/app', exampleSettings())->backups();

    expect($backups->environmentName())
        ->toBe('production')
        ->and($backups->databaseSchedule)
        ->toBe('hourly')
        ->and($backups->retention->toSettings())
        ->toBe(['hourly' => 2, 'daily' => 14, 'monthly' => 365])
        ->and($backups->destination('germany')->accessKeySecretName())
        ->toBe('BACKUP_GERMANY_ACCESS_KEY')
        ->and($backups->destination('germany')->rcloneRemoteName())
        ->toBe('GERMANY');
});

it('says which setting is missing', function () {
    Project::fromSettings('/projects/app', ['environments' => ['production' => null]])
        ->backups()
        ->publicKey();
})
    ->throws(InvalidProjectSettingsException::class, 'needs “backups.public_key” for this command.');

it('names everything a preview owns after it', function () {
    $preview = Preview::named(
        'Feature/New Checkout!',
        Project::fromSettings('/projects/app', exampleSettings())->previews(),
    );

    expect($preview->name)
        ->toBe('feature-new-checkout')
        ->and($preview->environment()->name)
        ->toBe('preview:feature-new-checkout')
        ->and($preview->environment()->kamalDestinationArguments())
        ->toBe(['--destination', 'preview'])
        ->and($preview->kamalVariables())
        ->toBe([
            'GUPPI_PREVIEW_NAME' => 'feature-new-checkout',
            'GUPPI_PREVIEW_HOST' => 'feature-new-checkout-preview.example.com',
            'GUPPI_PREVIEW_REVERB_HOST' => 'feature-new-checkout-preview-reverb.example.com',
            'GUPPI_PREVIEW_DATABASE' => 'preview_feature_new_checkout',
            'GUPPI_PREVIEW_REDIS_PREFIX' => 'preview-feature-new-checkout-',
            'GUPPI_PREVIEW_VOLUME' => 'guppi-preview-feature-new-checkout-storage',
        ]);
});

it('keeps preview names short enough for hostnames', function () {
    expect(Preview::slug(str_repeat('very-long-branch-', 5)))
        ->toHaveLength(30)
        ->and(Preview::slug('abcdefghijklmnopqrstuvwxyz123-xyz'))
        ->toBe('abcdefghijklmnopqrstuvwxyz123');
});

it('expires each tier and cleans up what object lock leaves behind', function () {
    $rules = LifecycleRule::for(new BackupRetention(2, 14, 365));

    expect($rules)
        ->toHaveCount(4)
        ->and($rules[0])
        ->toMatchArray(['ID' => 'guppi-hourly', 'Prefix' => 'hourly/', 'Expiration' => ['Days' => 2]])
        ->and($rules[2]['Expiration'])
        ->toBe(['Days' => 365])
        ->and($rules[3]['Expiration'])
        ->toBe(['ExpiredObjectDeleteMarker' => true]);
});

it('only lets Cloudflare reach the web ports', function () {
    $rules = new FirewallRuleSet(['173.245.48.0/20'], [])->toApi();

    expect($rules)
        ->toHaveCount(3)
        ->and($rules[0])
        ->toBe([
            'direction' => 'in',
            'protocol' => 'tcp',
            'port' => '80',
            'source_ips' => ['173.245.48.0/20'],
            'description' => 'Web traffic from Cloudflare',
        ])
        ->and(array_column($rules, 'port'))
        ->not->toContain('22');
});

it('opens SSH only to the listed addresses', function () {
    $rules = new FirewallRuleSet(['173.245.48.0/20'], ['198.51.100.7/32'])->toApi();

    expect($rules[3])->toMatchArray(['port' => '22', 'source_ips' => ['198.51.100.7/32']]);
});

it('works out which Access applications to add, update and remove', function () {
    $existing = Collection::make([
        'Admin' => new AccessApplication('Admin', 'example.com/admin', id: 'a1'),
        'Old' => new AccessApplication('Old', 'old.example.com', id: 'a2'),
    ]);

    $settings = Project::fromSettings('/projects/app', array_replace_recursive(exampleSettings(), [
        'access' => ['applications' => ['Admin' => 'example.com/admin', 'QA' => 'qa.example.com']],
    ]))->access();

    $changes = AccessChangeSet::between(
        $settings,
        $existing,
        new AccessPolicySet('people', 'tokens'),
    );

    expect($changes->toCreate->keys()->all())
        ->toBe(['QA'])
        ->and($changes->toUpdate->keys()->all())
        ->toBe(['Admin'])
        ->and($changes->toDelete->keys()->all())
        ->toBe(['Old']);
});

it('saves and reads secrets with awkward characters', function () {
    $project = useProjectOnDisk(exampleSettings());

    $secrets = new SecretService($project);

    $secrets->put('BACKUP_GERMANY_SECRET_KEY', 'a"b$c\\d');

    $secrets->put('BACKUP_GERMANY_SECRET_KEY', 'replaced"$');

    expect(new SecretService($project)->get('BACKUP_GERMANY_SECRET_KEY'))
        ->toBe('replaced"$')
        ->and(substr_count((string) file_get_contents($project->secretsPath()), 'BACKUP_GERMANY_SECRET_KEY'))
        ->toBe(1)
        ->and(fileperms($project->secretsPath()) & 0777)
        ->toBe(0600);
});

it('writes changes back to guppi.yml', function () {
    $project = useProjectOnDisk(exampleSettings());

    $updated = new SettingsFile($project)->update(function (array $settings) {
        $settings['backups']['retention'] = ['hourly' => 3, 'daily' => 30, 'monthly' => 730];

        return $settings;
    });

    expect($updated->backups()->retention->dailyDays)
        ->toBe(30)
        ->and(Project::fromFile($project->settingsPath())->backups()->retention->dailyDays)
        ->toBe(30);
});

it('leaves an Access application alone when nothing about it changed', function () {
    $existing = Collection::make([
        'Admin' => new AccessApplication('Admin', 'example.com/admin', id: 'a1', policyIds: ['people']),
    ]);

    $settings = Project::fromSettings('/projects/app', array_replace_recursive(exampleSettings(), [
        'access' => ['applications' => ['Admin' => 'example.com/admin']],
    ]))->access();

    expect(
        AccessChangeSet::between(
            $settings,
            $existing,
            new AccessPolicySet('people', 'tokens'),
        )->isEmpty(),
    )
        ->toBeTrue();
});
