<?php

declare(strict_types=1);

use App\Files\DeployFile;
use Illuminate\Support\Facades\File;

function deployFileWith(string $contents): DeployFile
{
    $path = temporaryProjectRoot() . '/config/deploy.yml';

    File::put($path, $contents);

    return new DeployFile($path);
}

it('adds a proxy with the domain and keeps comments', function () {
    $file = deployFileWith("# The sample app\nservice: sample\n");

    expect($file->addHttpsDomain('sample.example.com'))->toBeTrue();

    expect(File::get($file->path))
        ->toBe("# The sample app\nservice: sample\n\nproxy:\n  ssl: true\n  hosts:\n    - sample.example.com\n");
});

it('adds the domain to an existing proxy', function () {
    $file = deployFileWith("service: sample\nproxy:\n  app_port: 80 # nginx\n  healthcheck:\n    path: /\n");

    $file->addHttpsDomain('sample.example.com');

    expect(File::get($file->path))
        ->toBe(
            "service: sample\nproxy:\n  ssl: true\n  hosts:\n    - sample.example.com\n  app_port: 80 # nginx\n  healthcheck:\n    path: /\n",
        );
});

it('turns a single host into a list', function () {
    $file = deployFileWith("proxy:\n  host: old.example.com\n  ssl: false\n");

    $file->addHttpsDomain('new.example.com');

    expect(File::get($file->path))
        ->toBe("proxy:\n  hosts:\n    - old.example.com\n    - new.example.com\n  ssl: true\n");
});

it('adds to a list of hosts', function () {
    $file = deployFileWith("proxy:\n  ssl: true\n  hosts:\n    - a.example.com\n  app_port: 80\n");

    $file->addHttpsDomain('b.example.com');

    expect(File::get($file->path))
        ->toBe("proxy:\n  ssl: true\n  hosts:\n    - a.example.com\n    - b.example.com\n  app_port: 80\n");
});

it('leaves a file that already serves the domain alone', function () {
    $file = deployFileWith("proxy:\n  host: sample.example.com\n  ssl: true\n");

    expect($file->addHttpsDomain('sample.example.com'))->toBeTrue();
    expect(File::get($file->path))->toBe("proxy:\n  host: sample.example.com\n  ssl: true\n");
});

it('does not touch files it cannot change safely', function (string $contents) {
    $file = deployFileWith($contents);

    expect($file->addHttpsDomain('sample.example.com'))->toBeFalse();
    expect(File::get($file->path))->toBe($contents);
})
    ->with([
        'ERB' => ["service: <%= ENV['NAME'] %>\n"],
        'an inline proxy' => ["proxy: { app_port: 80 }\n"],
    ]);

it('keeps Windows line endings and skips comments between hosts', function () {
    $file = deployFileWith(
        "proxy:\r\n  hosts:\r\n    - a.example.com\r\n    # the old shop\r\n    - b.example.com\r\n\r\n  ssl: true\r\n",
    );

    expect($file->addHttpsDomain('c.example.com'))->toBeTrue();

    expect(File::get($file->path))
        ->toBe(
            "proxy:\r\n  hosts:\r\n    - a.example.com\r\n    # the old shop\r\n    - b.example.com\r\n    - c.example.com\r\n\r\n  ssl: true\r\n",
        );
});

it('points every role at a new server, in any list style, and only whole addresses', function () {
    $file = deployFileWith(
        "servers:\n  web:\n    - 192.0.2.1\n  job:\n    hosts: [192.0.2.1, \"192.0.2.10\"]\nenv:\n  clear:\n    NOTE: \"192.0.2.15\"\n",
    );

    expect($file->pointAtServer('203.0.113.10', null, null))->toBeTrue();

    expect(File::get($file->path))
        ->toBe(
            "servers:\n  web:\n    - 203.0.113.10\n  job:\n    hosts: [203.0.113.10, \"192.0.2.10\"]\nenv:\n  clear:\n    NOTE: \"192.0.2.15\"\n",
        );
});

it('does not mistake part of another address for the server', function () {
    $file = deployFileWith("servers:\n  web:\n    - 11.2.3.45\n");

    expect($file->pointAtServer('1.2.3.4', null, null))->toBeFalse();
});
