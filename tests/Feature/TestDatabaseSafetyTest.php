<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Tests must never reach the shared Supabase database (BE-1.7.1).
 * No RefreshDatabase here: this only reads the configuration.
 */
class TestDatabaseSafetyTest extends TestCase
{
    public function test_tests_use_an_in_memory_sqlite_database(): void
    {
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->assertSame('testing', app()->environment());
    }

    public function test_external_services_point_at_test_values(): void
    {
        $this->assertSame('array', config('mail.default'));
        $this->assertSame('cloudinary://test_key:test_secret@test-cloud', config('cloudinary.cloud_url'));
    }
}
