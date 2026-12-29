<?php

declare(strict_types=1);

namespace Tests;

use App\Kernel\Tenancy\Actor;
use App\Kernel\Tenancy\Ctx;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Tests use real, committed data in PostgreSQL. Every test opens its own company, so they can run side by side. */
abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        if (($token = getenv('TEST_TOKEN')) !== false) {
            foreach (['pgsql', 'pgsql_owner'] as $c) {
                config(["database.connections.$c.database" => 'lapay_test_'.$token]);
                DB::purge($c);
            }
        }
        Ctx::get()->begin(null, Actor::system());
        if (! defined('DB_READY')) {
            define('DB_READY', true);
            if (! Schema::hasTable('fraud_rules') || DB::table('fraud_rules')->count() === 0) {
                throw new \RuntimeException('Prepare the test database first: composer test:prepare');
            }
        }
    }

    protected function tearDown(): void
    {
        DB::disconnect('pgsql');
        DB::disconnect('pgsql_owner');
        parent::tearDown();
    }
}
