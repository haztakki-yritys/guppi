<?php

declare(strict_types=1);

namespace Tests;

use App\Services\SshWaitService;
use LaravelZero\Framework\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance('env', 'testing');

        $configHome = sys_get_temp_dir() . '/guppi-test-config-' . bin2hex(random_bytes(4));

        \TemporaryFolders::remember($configHome);

        putenv("XDG_CONFIG_HOME={$configHome}");

        putenv("HOME={$configHome}");

        putenv('SSH_AUTH_SOCK');

        $this->app->instance(
            SshWaitService::class,
            new SshWaitService(attempts: 0),
        );
    }

    /**
     * Artisan test commands only run once the test has finished, so
     * their folders are removed after Laravel's own tear down.
     */
    protected function tearDown(): void
    {
        parent::tearDown();

        \TemporaryFolders::removeAll();
    }
}
