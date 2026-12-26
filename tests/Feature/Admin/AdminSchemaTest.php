<?php

namespace Tests\Feature\Admin;

use App\Enums\AdminActionType;
use App\Models\AdminAction;
use App\Models\ContactReveal;
use App\Models\User;
use App\Services\Admin\AuditLogger;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * BE-9.1: Phase 9 schema, models, enum and audit logger (backend plan §3.15, decisions AD1–AD6).
 * The owner runs the two migrations on the shared Supabase database; here they run on SQLite.
 */
class AdminSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_contact_reveals_table_has_only_the_documented_columns(): void
    {
        $this->assertTrue(Schema::hasTable('contact_reveals'));
        $this->assertSame(
            ['id', 'viewer_id', 'seller_id', 'listing_type', 'listing_id', 'created_at'],
            Schema::getColumnListing('contact_reveals'),
        );

        $columns = collect(Schema::getColumns('contact_reveals'))->keyBy('name');
        foreach (['viewer_id', 'seller_id', 'listing_type', 'listing_id'] as $name) {
            $this->assertFalse($columns[$name]['nullable'], "{$name} must be required.");
        }
        $this->assertArrayNotHasKey('updated_at', $columns->all());
    }

    public function test_contact_reveals_indexes_viewer_seller_and_created_at(): void
    {
        foreach (['viewer_id', 'seller_id', 'created_at'] as $column) {
            $this->assertTrue(
                Schema::hasIndex('contact_reveals', [$column]),
                "contact_reveals should be indexed on {$column}."
            );
        }

        $foreign = collect(Schema::getForeignKeys('contact_reveals'))->keyBy(fn ($key) => $key['columns'][0]);
        $this->assertSame('users', $foreign['viewer_id']['foreign_table']);
        $this->assertSame('users', $foreign['seller_id']['foreign_table']);
    }

    public function test_admin_actions_table_has_only_the_documented_columns(): void
    {
        $this->assertTrue(Schema::hasTable('admin_actions'));
        $this->assertSame(
            ['id', 'admin_id', 'action', 'target_type', 'target_id', 'target_label', 'reason', 'meta', 'created_at'],
            Schema::getColumnListing('admin_actions'),
        );

        $columns = collect(Schema::getColumns('admin_actions'))->keyBy('name');
        foreach (['admin_id', 'action', 'target_type', 'target_id', 'target_label'] as $name) {
            $this->assertFalse($columns[$name]['nullable'], "{$name} must be required.");
        }
        $this->assertTrue($columns['reason']['nullable']);
        $this->assertTrue($columns['meta']['nullable']);
        $this->assertArrayNotHasKey('updated_at', $columns->all());
    }

    public function test_admin_actions_indexes_action_admin_and_created_at(): void
    {
        foreach (['action', 'admin_id', 'created_at'] as $column) {
            $this->assertTrue(
                Schema::hasIndex('admin_actions', [$column]),
                "admin_actions should be indexed on {$column}."
            );
        }

        $foreign = collect(Schema::getForeignKeys('admin_actions'))->first();
        $this->assertSame(['admin_id'], $foreign['columns']);
        $this->assertSame('users', $foreign['foreign_table']);
    }

    public function test_contact_reveal_model_uses_created_at_only_and_links_viewer_and_seller(): void
    {
        Carbon::setTestNow('2026-12-26 10:00:00');
        [$viewer, $seller] = User::factory()->count(2)->create();

        $reveal = ContactReveal::create([
            'viewer_id' => $viewer->id,
            'seller_id' => $seller->id,
            'listing_type' => 'produce',
            'listing_id' => 42,
        ]);

        $fresh = $reveal->fresh();
        $this->assertSame($viewer->id, $fresh->viewer_id);
        $this->assertSame($seller->id, $fresh->seller_id);
        $this->assertSame('produce', $fresh->listing_type);
        $this->assertSame(42, $fresh->listing_id);
        $this->assertTrue($fresh->viewer->is($viewer));
        $this->assertTrue($fresh->seller->is($seller));
        $this->assertInstanceOf(Carbon::class, $fresh->created_at);
        $this->assertSame('2026-12-26 10:00:00', $fresh->created_at->toDateTimeString());
        $this->assertArrayNotHasKey('updated_at', $fresh->toArray());

        // Repeated successful reveals each add a row (no unique constraint on the pair/listing).
        ContactReveal::create([
            'viewer_id' => $viewer->id,
            'seller_id' => $seller->id,
            'listing_type' => 'produce',
            'listing_id' => 42,
        ]);
        $this->assertSame(2, ContactReveal::count());
    }

    public function test_admin_action_model_casts_action_to_enum_meta_to_array_and_links_the_admin(): void
    {
        Carbon::setTestNow('2026-12-26 10:05:00');
        $admin = User::factory()->admin()->create();

        $action = AdminAction::create([
            'admin_id' => $admin->id,
            'action' => AdminActionType::USER_SUSPENDED->value,
            'target_type' => 'user',
            'target_id' => 7,
            'target_label' => 'Rahim Uddin',
            'reason' => 'Repeated spam',
            'meta' => ['reports_about_resolved' => 2, 'reports_filed_resolved' => 1],
        ]);

        $fresh = $action->fresh();
        $this->assertSame($admin->id, $fresh->admin_id);
        $this->assertSame(AdminActionType::USER_SUSPENDED, $fresh->action);
        $this->assertSame('user', $fresh->target_type);
        $this->assertSame(7, $fresh->target_id);
        $this->assertSame('Rahim Uddin', $fresh->target_label);
        $this->assertSame('Repeated spam', $fresh->reason);
        $this->assertSame(['reports_about_resolved' => 2, 'reports_filed_resolved' => 1], $fresh->meta);
        $this->assertTrue($fresh->admin->is($admin));
        $this->assertInstanceOf(Carbon::class, $fresh->created_at);
        $this->assertSame('2026-12-26 10:05:00', $fresh->created_at->toDateTimeString());
        $this->assertArrayNotHasKey('updated_at', $fresh->toArray());
    }

    public function test_admin_action_type_has_the_five_direct_action_values(): void
    {
        $this->assertSame(
            ['user_suspended', 'user_unsuspended', 'produce_deleted', 'equipment_deleted', 'blog_deleted'],
            AdminActionType::values(),
        );
    }

    public function test_audit_logger_records_a_direct_admin_action(): void
    {
        Carbon::setTestNow('2026-12-26 10:10:00');
        $admin = User::factory()->admin()->create();

        $action = app(AuditLogger::class)->record(
            $admin,
            AdminActionType::PRODUCE_DELETED,
            'produce',
            15,
            'Fresh Rice',
            'Duplicate listing',
            ['source' => 'admin_panel'],
        );

        $this->assertInstanceOf(AdminAction::class, $action);
        $this->assertTrue($action->exists);
        $this->assertSame($admin->id, $action->admin_id);
        $this->assertSame(AdminActionType::PRODUCE_DELETED, $action->action);
        $this->assertSame('produce', $action->target_type);
        $this->assertSame(15, $action->target_id);
        $this->assertSame('Fresh Rice', $action->target_label);
        $this->assertSame('Duplicate listing', $action->reason);
        $this->assertSame(['source' => 'admin_panel'], $action->meta);
        $this->assertSame('2026-12-26 10:10:00', $action->created_at->toDateTimeString());
        $this->assertDatabaseHas('admin_actions', [
            'id' => $action->id,
            'admin_id' => $admin->id,
            'action' => 'produce_deleted',
            'target_type' => 'produce',
            'target_id' => 15,
            'target_label' => 'Fresh Rice',
            'reason' => 'Duplicate listing',
        ]);
    }

    public function test_audit_logger_allows_no_reason_and_no_meta(): void
    {
        $admin = User::factory()->admin()->create();

        $action = app(AuditLogger::class)->record(
            $admin,
            AdminActionType::USER_UNSUSPENDED,
            'user',
            $admin->id,
            $admin->name,
        );

        $fresh = $action->fresh();
        $this->assertNull($fresh->reason);
        $this->assertNull($fresh->meta);
        $this->assertSame(AdminActionType::USER_UNSUSPENDED, $fresh->action);
    }
}
