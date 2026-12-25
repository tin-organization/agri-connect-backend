<?php

namespace Tests\Feature\Database;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Owner cleanup (2026-12-25): the old cart/checkout tables and the Sanctum
 * personal-access-token table are not used by the active backend.
 */
class UnusedTablesDroppedTest extends TestCase
{
    use RefreshDatabase;

    public function test_unused_tables_are_not_created_by_the_migrations(): void
    {
        foreach (['cart_items', 'orders', 'order_items', 'personal_access_tokens'] as $table) {
            $this->assertFalse(Schema::hasTable($table), "Table {$table} should not exist.");
        }
    }

    public function test_tables_in_active_use_are_kept(): void
    {
        foreach ([
            'users', 'produce', 'equipment', 'blogs', 'consultations', 'media',
            'conversations', 'conversation_participants', 'messages',
            'conversation_keys', 'user_keys', 'key_backups', 'message_hidden',
            'user_blocks', 'reports', 'jobs', 'failed_jobs', 'password_reset_tokens', 'migrations',
        ] as $table) {
            $this->assertTrue(Schema::hasTable($table), "Table {$table} must stay.");
        }
    }
}
