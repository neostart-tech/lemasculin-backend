<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DatabaseCacheInfrastructureTest extends TestCase
{
    use RefreshDatabase;

    public function test_database_cache_tables_exist(): void
    {
        $this->assertTrue(
            Schema::hasTable('cache')
        );

        $this->assertTrue(
            Schema::hasTable('cache_locks')
        );
    }

    public function test_database_cache_store_can_use_atomic_lock(): void
    {
        $lock = Cache::store('database')->lock(
            'business-notification-scheduler-test',
            10
        );

        $this->assertTrue(
            $lock->get()
        );

        $lock->release();

        $this->assertDatabaseMissing(
            'cache_locks',
            [
                'key' => (
                    config('cache.prefix')
                    .'business-notification-scheduler-test'
                ),
            ]
        );
    }
}
