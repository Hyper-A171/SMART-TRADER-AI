<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    public function createApplication()
    {
        $app = parent::createApplication();

        $default = (string) $app['config']->get('database.default');
        $database = (string) $app['config']->get("database.connections.{$default}.database");

        if (! $app->environment('testing') || ($database !== ':memory:' && ! str_ends_with($database, '_test'))) {
            throw new \RuntimeException(sprintf(
                'SAFETY STOP: Refusing to run tests against non-test database "%s" (env=%s). Run "php artisan config:clear" first.',
                $database,
                $app->environment()
            ));
        }

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Allow automated test suites to exercise scheduler/scanner logic while
        // keeping host/production config('trading.automation.enabled_in_environment') = false by default.
        config(['trading.automation.enabled_in_environment' => true]);
    }
}
