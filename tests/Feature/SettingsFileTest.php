<?php

declare(strict_types=1);

use App\Data\Project;
use App\Files\SettingsFile;
use Illuminate\Support\Facades\File;

it('keeps the comments in guppi.yml when Guppi saves a setting', function () {
    $root = temporaryProjectRoot();

    File::put(
        "{$root}/guppi.yml",
        "# Our shop\nname: shop\n\nenvironments:\n  production: # the live one\n    protected: true\n",
    );

    $updated = new SettingsFile(Project::fromFile("{$root}/guppi.yml"))->update(function (array $settings) {
        $settings['server']['address'] = '192.0.2.1';

        return $settings;
    });

    expect(File::get("{$root}/guppi.yml"))
        ->toBe(
            "# Our shop\nname: shop\n\nenvironments:\n  production: # the live one\n    protected: true\n\nserver:\n  address: 192.0.2.1\n",
        );

    expect($updated->server()->address)->toBe('192.0.2.1');
});
