<?php

namespace Tests;

use App\Support\Reporting\Rates;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Never let RefreshDatabase loose on a real database
        $database = (string) DB::connection()->getDatabaseName();
        if (! str_ends_with($database, '_test')) {
            throw new RuntimeException("Refusing to run tests against database \"{$database}\"; use a *_test database.");
        }
        Rates::flush();
    }
}
