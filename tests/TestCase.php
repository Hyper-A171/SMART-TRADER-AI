<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Allow automated test suites to exercise scheduler/scanner logic while
        // keeping host/production config('trading.automation.enabled_in_environment') = false by default.
        config(['trading.automation.enabled_in_environment' => true]);
    }
}
