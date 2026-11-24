<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;

abstract class TestCase extends BaseTestCase
{
    public function createApplication()
    {
        $app = parent::createApplication();

        // Enforce SQLite in-memory for all tests to protect development and production MySQL databases
        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', ':memory:');
        DB::purge();

        if (config('database.default') !== 'sqlite' || DB::connection()->getDriverName() === 'mysql') {
            throw new \RuntimeException('CRITICAL SAFETY BLOCK: Automated tests are strictly forbidden from running on MySQL!');
        }

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('jwt.secret', env('JWT_SECRET', 'testing-secret-123'));
    }
}
