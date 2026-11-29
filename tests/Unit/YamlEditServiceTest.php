<?php

declare(strict_types=1);

use App\Services\YamlEditService;
use Symfony\Component\Yaml\Yaml;

function editYaml(string $text, Closure $change): string
{
    $before = Yaml::parse($text) ?? [];

    return new YamlEditService()->edit($text, $before, $change($before));
}

it('keeps comments above and beside a changed key', function () {
    $text = "# The shop\nname: shop # used for the server\n\n# Where it runs\ndefault: production\n";

    expect(editYaml($text, fn (array $settings) => [...$settings, 'name' => 'store']))
        ->toBe("# The shop\nname: store # used for the server\n\n# Where it runs\ndefault: production\n");
});

it('changes a nested key without touching its neighbours', function () {
    $text = "server:\n  # Hetzner's name for it\n  name: shop\n  user: guppi # never root\nname: shop\n";

    $edited = editYaml($text, function (array $settings) {
        $settings['server']['name'] = 'store';

        return $settings;
    });

    expect($edited)->toBe(
        "server:\n  # Hetzner's name for it\n  name: store\n  user: guppi # never root\nname: shop\n",
    );
});

it('adds a key at the end of its mapping with the mapping’s indent', function () {
    $text = "server:\n    name: shop # four spaces\nname: shop\n";

    $edited = editYaml($text, function (array $settings) {
        $settings['server']['address'] = '192.0.2.1';

        return $settings;
    });

    expect($edited)->toBe("server:\n    name: shop # four spaces\n    address: 192.0.2.1\nname: shop\n");
});

it('adds a top-level section after a blank line when the file uses them', function () {
    $text = "name: shop\n\ndefault: production\n";

    expect(editYaml($text, fn (array $settings) => [...$settings, 'accounts' => ['hetzner' => 'acme']]))
        ->toBe("name: shop\n\ndefault: production\n\naccounts:\n  hetzner: acme\n");
});

it('removes a key and its children', function () {
    $text = "name: shop\nlaravel:\n  role: web\n# Times\ntimezone: Europe/Helsinki\n";

    expect(editYaml($text, fn (array $settings) => array_diff_key($settings, ['laravel' => true])))
        ->toBe("name: shop\n# Times\ntimezone: Europe/Helsinki\n");
});

it('replaces a list and keeps the comment after it', function () {
    $text = "server:\n  ssh_keys:\n    - laptop\n  # Next comes the user\n  user: guppi\n";

    $edited = editYaml($text, function (array $settings) {
        $settings['server']['ssh_keys'] = ['laptop', 'desktop'];

        return $settings;
    });

    expect($edited)
        ->toBe("server:\n  ssh_keys:\n    - laptop\n    - desktop\n  # Next comes the user\n  user: guppi\n");
});

it('replaces a list written without indenting its items', function () {
    $text = "ssh_keys:\n- laptop\n# Who signs in\nuser: guppi\n";

    expect(editYaml($text, fn (array $settings) => [...$settings, 'ssh_keys' => ['desktop']]))
        ->toBe("ssh_keys:\n  - desktop\n# Who signs in\nuser: guppi\n");
});

it('reads quoted keys, a document start and Windows line endings', function () {
    $text = "---\r\n# Settings\r\n'name': shop\r\n\"default\": production\r\n";

    expect(editYaml($text, fn (array $settings) => [...$settings, 'default' => 'qa']))
        ->toBe("---\r\n# Settings\r\n'name': shop\r\ndefault: qa\r\n");
});

it('writes an empty file from scratch', function () {
    expect(editYaml('', fn () => ['name' => 'shop']))->toBe("name: shop\n");
});

it('leaves a quoted hash alone when keeping a comment', function () {
    $text = "name: 'shop #1' # the first\n";

    expect(editYaml($text, fn () => ['name' => 'shop #2']))->toBe("name: 'shop #2' # the first\n");
});

it('falls back to a full dump when it cannot edit the text', function () {
    $text = "{name: shop, default: production} # flow style\n";

    expect(editYaml($text, fn (array $settings) => [...$settings, 'name' => 'store']))
        ->toBe("name: store\ndefault: production\n");
});
