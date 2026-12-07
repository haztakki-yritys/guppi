<?php

declare(strict_types=1);

use App\Services\HttpsCheckService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

beforeEach(fn () => Sleep::fake());

it('counts any answer from the server itself for a DNS only name', function () {
    Http::fake(['https://shop.example.com/' => Http::response('Not found', 404)]);

    expect(new HttpsCheckService()->answers('shop.example.com', '203.0.113.10', proxied: false))->toBeTrue();
});

it('gives up on a DNS only name the server never answers for', function () {
    Http::fake(['https://shop.example.com/' => fn () => throw new ConnectionException('refused')]);

    expect(new HttpsCheckService()->answers('shop.example.com', '203.0.113.10', proxied: false))->toBeFalse();
});

it('waits through Cloudflare’s own errors for a proxied name until the server answers', function () {
    Http::fake(['https://shop.example.com/' => Http::sequence()
        ->push('Origin is unreachable', 523)
        ->push('Invalid SSL certificate', 526)
        ->push('Shop')]);

    expect(new HttpsCheckService()->answers('shop.example.com', '203.0.113.10', proxied: true))->toBeTrue();

    Http::assertSentCount(3);
});

it('gives up on a proxied name while Cloudflare cannot reach the server', function () {
    Http::fake(['https://shop.example.com/' => Http::response('Web server is down', 521)]);

    expect(new HttpsCheckService()->answers('shop.example.com', '203.0.113.10', proxied: true))->toBeFalse();
});
