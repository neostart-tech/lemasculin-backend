<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class RuntimeInfrastructureTablesTest extends TestCase
{
    use RefreshDatabase;

    public function test_database_runtime_tables_exist(): void
    {
        foreach (
            [
                'sessions',
                'jobs',
                'job_batches',
                'failed_jobs',
            ] as $table
        ) {
            $this->assertTrue(
                Schema::hasTable($table),
                "Missing runtime table [{$table}]."
            );
        }

        $this->assertTrue(
            Schema::hasColumns(
                'sessions',
                [
                    'id',
                    'user_id',
                    'ip_address',
                    'user_agent',
                    'payload',
                    'last_activity',
                ]
            )
        );

        $this->assertTrue(
            Schema::hasColumns(
                'jobs',
                [
                    'id',
                    'queue',
                    'payload',
                    'attempts',
                    'reserved_at',
                    'available_at',
                    'created_at',
                ]
            )
        );

        $this->assertTrue(
            Schema::hasColumns(
                'job_batches',
                [
                    'id',
                    'name',
                    'total_jobs',
                    'pending_jobs',
                    'failed_jobs',
                    'failed_job_ids',
                    'options',
                    'cancelled_at',
                    'created_at',
                    'finished_at',
                ]
            )
        );

        $this->assertTrue(
            Schema::hasColumns(
                'failed_jobs',
                [
                    'id',
                    'uuid',
                    'connection',
                    'queue',
                    'payload',
                    'exception',
                    'failed_at',
                ]
            )
        );
    }
}
