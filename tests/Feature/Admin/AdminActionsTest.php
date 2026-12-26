<?php

namespace Tests\Feature\Admin;

use App\Enums\AdminActionType;
use App\Models\AdminAction;
use App\Models\Produce;
use App\Models\User;
use App\Services\Admin\AuditLogger;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * BE-9.6.1: GET /api/admin/actions — read-only audit log (backend plan §3.15, decision AD6).
 * Filters action + admin_id, newest first, paginated; row = { id, admin: UserPublicResource,
 * action, target_type, target_id, target_label, reason, meta, created_at }.
 */
class AdminActionsTest extends TestCase
{
    use RefreshDatabase;

    private const ROW_KEYS = [
        'id', 'admin', 'action', 'target_type', 'target_id', 'target_label', 'reason', 'meta', 'created_at',
    ];

    private const PUBLIC_USER_KEYS = ['id', 'name', 'avatar_url', 'district', 'member_since'];

    private int $nid = 7600000000;

    protected function setUp(): void
    {
        parent::setUp();

        // On SQLite, an old blogs migration loses `user_id` (Postgres is fine; see BlogOwnershipTest).
        if (! Schema::hasColumn('blogs', 'user_id')) {
            Schema::table('blogs', fn (Blueprint $table) => $table->foreignId('user_id')->nullable()->constrained('users')->cascadeOnDelete());
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function at(string $time, callable $callback): mixed
    {
        $previous = Carbon::getTestNow();
        Carbon::setTestNow($time);

        try {
            return $callback();
        } finally {
            Carbon::setTestNow($previous);
        }
    }

    private function admin(array $attributes = []): User
    {
        return User::factory()->admin()->completeProfile((string) $this->nid++)->create($attributes);
    }

    private function record(
        User $admin,
        AdminActionType $action,
        string $targetType,
        int $targetId,
        string $targetLabel,
        ?string $reason = null,
        ?array $meta = null,
    ): AdminAction {
        return app(AuditLogger::class)->record(
            $admin,
            $action,
            $targetType,
            $targetId,
            $targetLabel,
            $reason,
            $meta,
        );
    }

    public function test_guests_get_401_and_non_admins_and_suspended_admins_get_403(): void
    {
        $this->getJson('/api/admin/actions')->assertUnauthorized();

        $plain = User::factory()->create();
        $this->actingAsJwt($plain)->getJson('/api/admin/actions')
            ->assertForbidden()
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'FORBIDDEN');

        $suspended = User::factory()->admin()->suspended()->create();
        $this->actingAsJwt($suspended)->getJson('/api/admin/actions')
            ->assertForbidden()
            ->assertJsonPath('code', 'ACCOUNT_SUSPENDED');

        $admin = $this->admin();
        $response = $this->actingAsJwt($admin)->getJson('/api/admin/actions')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data', [])
            ->assertJsonPath('pagination', [
                'current_page' => 1,
                'per_page' => 20,
                'total' => 0,
                'last_page' => 1,
            ]);
        $this->assertSame([], $response->json('data'));
    }

    public function test_list_returns_audit_rows_newest_first_with_public_admin_and_pagination(): void
    {
        Carbon::setTestNow('2026-12-26 12:00:00');
        $admin1 = $this->admin(['name' => 'Admin One', 'email' => 'admin1@agri.test']);
        $admin2 = $this->admin(['name' => 'Admin Two', 'email' => 'admin2@agri.test']);
        $viewer = $admin1;

        $a1 = $this->at('2026-12-20 10:00:00', fn () => $this->record(
            $admin1,
            AdminActionType::USER_SUSPENDED,
            'user',
            7,
            'Rahim Uddin',
            'Repeated spam',
            ['reports_about_resolved' => 2, 'reports_filed_resolved' => 1],
        ));
        $a2 = $this->at('2026-12-21 10:00:00', fn () => $this->record(
            $admin1,
            AdminActionType::USER_UNSUSPENDED,
            'user',
            7,
            'Rahim Uddin',
        ));
        $a3 = $this->at('2026-12-22 11:00:00', fn () => $this->record(
            $admin2,
            AdminActionType::PRODUCE_DELETED,
            'produce',
            15,
            'Fresh Rice',
            'Duplicate listing',
        ));
        $a4 = $this->at('2026-12-23 11:00:00', fn () => $this->record(
            $admin2,
            AdminActionType::EQUIPMENT_DELETED,
            'equipment',
            8,
            'Tractor',
        ));
        $a5 = $this->at('2026-12-24 12:00:00', fn () => $this->record(
            $admin1,
            AdminActionType::BLOG_DELETED,
            'blog',
            3,
            'Farming Tips',
            'Misleading advice',
        ));

        $response = $this->actingAsJwt($viewer)->getJson('/api/admin/actions')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('pagination', [
                'current_page' => 1,
                'per_page' => 20,
                'total' => 5,
                'last_page' => 1,
            ]);

        $rows = $response->json('data');
        $this->assertCount(5, $rows);
        $this->assertSame([$a5->id, $a4->id, $a3->id, $a2->id, $a1->id], array_column($rows, 'id'));
        $this->assertSame(self::ROW_KEYS, array_keys($rows[0]));

        // Oldest row: full values incl. meta, enum value, int ids and ISO time.
        $row = $rows[4];
        $this->assertSame($a1->id, $row['id']);
        $this->assertSame(self::PUBLIC_USER_KEYS, array_keys($row['admin']));
        $this->assertSame($admin1->id, $row['admin']['id']);
        $this->assertSame('Admin One', $row['admin']['name']);
        $this->assertSame('user_suspended', $row['action']);
        $this->assertSame('user', $row['target_type']);
        $this->assertSame(7, $row['target_id']);
        $this->assertSame('Rahim Uddin', $row['target_label']);
        $this->assertSame('Repeated spam', $row['reason']);
        $this->assertSame(['reports_about_resolved' => 2, 'reports_filed_resolved' => 1], $row['meta']);
        $this->assertSame('2026-12-20T10:00:00+00:00', $row['created_at']);

        // Row without reason/meta; another admin; each action value round-trips.
        $this->assertSame('user_unsuspended', $rows[3]['action']);
        $this->assertNull($rows[3]['reason']);
        $this->assertNull($rows[3]['meta']);
        $this->assertSame($admin2->id, $rows[2]['admin']['id']);
        $this->assertSame('Admin Two', $rows[2]['admin']['name']);
        $this->assertSame('produce_deleted', $rows[2]['action']);
        $this->assertSame(15, $rows[2]['target_id']);
        $this->assertSame('equipment_deleted', $rows[1]['action']);
        $this->assertSame('blog_deleted', $rows[0]['action']);
        $this->assertSame(
            ['user_suspended', 'user_unsuspended', 'produce_deleted', 'equipment_deleted', 'blog_deleted'],
            collect($rows)->pluck('action')->reverse()->values()->all(),
        );

        // Admin is the public user shape only: no email, phone or password in the payload.
        $content = $response->getContent();
        $this->assertStringNotContainsString('admin1@agri.test', $content);
        $this->assertStringNotContainsString('admin2@agri.test', $content);
        $this->assertStringNotContainsString($admin1->phone, $content);
        $this->assertStringNotContainsString('"email"', $content);
        $this->assertStringNotContainsString('"phone"', $content);
        $this->assertStringNotContainsString('"password"', $content);

        // Pagination: 2 per page, page 2; per_page is capped at admin.max_per_page (50).
        $page2 = $this->actingAsJwt($viewer)->getJson('/api/admin/actions?per_page=2&page=2')->assertOk();
        $this->assertSame([$a3->id, $a2->id], array_column($page2->json('data'), 'id'));
        $page2->assertJsonPath('pagination', [
            'current_page' => 2,
            'per_page' => 2,
            'total' => 5,
            'last_page' => 3,
        ]);

        $this->actingAsJwt($viewer)->getJson('/api/admin/actions?per_page=500')
            ->assertOk()
            ->assertJsonPath('pagination.per_page', 50);

        foreach (['per_page=0' => 'per_page', 'page=0' => 'page'] as $query => $field) {
            $this->actingAsJwt($viewer)->getJson('/api/admin/actions?'.$query)
                ->assertUnprocessable()
                ->assertJsonPath('success', false)
                ->assertJsonValidationErrors($field);
        }
    }

    public function test_list_filters_by_action_and_admin_id(): void
    {
        $admin1 = $this->admin(['name' => 'Admin One']);
        $admin2 = $this->admin(['name' => 'Admin Two']);

        $a1 = $this->at('2026-12-20 10:00:00', fn () => $this->record($admin1, AdminActionType::USER_SUSPENDED, 'user', 7, 'Rahim Uddin'));
        $a2 = $this->at('2026-12-21 10:00:00', fn () => $this->record($admin2, AdminActionType::PRODUCE_DELETED, 'produce', 15, 'Fresh Rice'));
        $a3 = $this->at('2026-12-22 10:00:00', fn () => $this->record($admin1, AdminActionType::PRODUCE_DELETED, 'produce', 16, 'Basmati Rice'));
        $a4 = $this->at('2026-12-23 10:00:00', fn () => $this->record($admin2, AdminActionType::BLOG_DELETED, 'blog', 3, 'Farming Tips'));

        $ids = fn (string $query) => array_column(
            $this->actingAsJwt($admin1)->getJson('/api/admin/actions?'.$query)->assertOk()->json('data'),
            'id',
        );

        $this->assertSame([$a3->id, $a2->id], $ids('action=produce_deleted'));
        $this->assertSame([$a1->id], $ids('action=user_suspended'));
        $this->assertSame([$a4->id], $ids('action=blog_deleted'));
        $this->assertSame([$a3->id, $a1->id], $ids('admin_id='.$admin1->id));
        $this->assertSame([$a4->id, $a2->id], $ids('admin_id='.$admin2->id));
        $this->assertSame([$a3->id], $ids('action=produce_deleted&admin_id='.$admin1->id));
        $this->assertSame([$a2->id], $ids('action=produce_deleted&admin_id='.$admin2->id));

        // A valid action value with no rows is an empty list, not an error.
        $empty = $this->actingAsJwt($admin1)->getJson('/api/admin/actions?action=equipment_deleted')->assertOk();
        $this->assertSame([], $empty->json('data'));
        $this->assertSame(0, $empty->json('pagination.total'));

        $none = $this->actingAsJwt($admin1)->getJson('/api/admin/actions?action=produce_deleted&admin_id=999999')->assertOk();
        $this->assertSame([], $none->json('data'));
        $this->assertSame(0, $none->json('pagination.total'));

        // Every AdminActionType value is accepted as a filter.
        foreach (AdminActionType::values() as $value) {
            $this->actingAsJwt($admin1)->getJson('/api/admin/actions?action='.$value)->assertOk();
        }

        foreach ([
            'action=not_an_action' => 'action',
            'action=produce_delete' => 'action',
            'admin_id=abc' => 'admin_id',
            'admin_id=0' => 'admin_id',
        ] as $query => $field) {
            $this->actingAsJwt($admin1)->getJson('/api/admin/actions?'.$query)
                ->assertUnprocessable()
                ->assertJsonPath('success', false)
                ->assertJsonValidationErrors($field);
        }
    }

    public function test_actions_written_by_direct_admin_endpoints_appear_in_the_log(): void
    {
        Carbon::setTestNow('2026-12-26 12:00:00');
        $admin = $this->admin(['name' => 'Site Admin']);
        $target = User::factory()->completeProfile('7600000001')->create(['name' => 'Rahim Uddin']);
        $produce = Produce::create([
            'title' => 'Fresh Rice', 'image_urls' => ['https://cdn/a.jpg'], 'description' => 'Good rice',
            'category' => 'grains', 'price' => 50, 'unit' => 'kg', 'available_units_left' => 10,
            'location' => 'Gazipur', 'harvest_date' => '2026-12-20', 'user_id' => $target->id,
        ]);

        $this->actingAsJwt($admin)
            ->postJson("/api/admin/users/{$target->id}/suspend", ['reason' => 'Repeated scams.'])
            ->assertOk();
        $this->actingAsJwt($admin)
            ->deleteJson("/api/admin/produces/{$produce->id}", ['reason' => 'Duplicate listing'])
            ->assertOk();

        $rows = $this->actingAsJwt($admin)->getJson('/api/admin/actions')
            ->assertOk()
            ->assertJsonPath('pagination.total', 2)
            ->json('data');

        // Newest first: the delete happened after the suspend (same second, higher id).
        $this->assertSame('produce_deleted', $rows[0]['action']);
        $this->assertSame('produce', $rows[0]['target_type']);
        $this->assertSame($produce->id, $rows[0]['target_id']);
        $this->assertSame('Fresh Rice', $rows[0]['target_label']);
        $this->assertSame('Duplicate listing', $rows[0]['reason']);
        $this->assertNull($rows[0]['meta']);

        $this->assertSame('user_suspended', $rows[1]['action']);
        $this->assertSame('user', $rows[1]['target_type']);
        $this->assertSame($target->id, $rows[1]['target_id']);
        $this->assertSame('Rahim Uddin', $rows[1]['target_label']);
        $this->assertSame('Repeated scams.', $rows[1]['reason']);
        $this->assertSame(['reports_about_resolved' => 0, 'reports_filed_resolved' => 0], $rows[1]['meta']);
        $this->assertSame($admin->id, $rows[1]['admin']['id']);
        $this->assertSame('Site Admin', $rows[1]['admin']['name']);
    }

    public function test_actions_log_is_read_only(): void
    {
        $admin = $this->admin();
        $action = $this->record($admin, AdminActionType::USER_UNSUSPENDED, 'user', 7, 'Rahim Uddin');

        $this->actingAsJwt($admin)->postJson('/api/admin/actions', [])->assertStatus(405);
        $this->actingAsJwt($admin)->deleteJson("/api/admin/actions/{$action->id}")->assertNotFound();
        $this->actingAsJwt($admin)->putJson("/api/admin/actions/{$action->id}", [])->assertNotFound();

        $this->assertSame(1, AdminAction::count());
        $this->assertDatabaseHas('admin_actions', [
            'id' => $action->id,
            'action' => 'user_unsuspended',
            'target_label' => 'Rahim Uddin',
        ]);
    }

    public function test_actions_query_count_does_not_grow_with_rows(): void
    {
        Carbon::setTestNow('2026-12-26 12:00:00');
        $viewer = $this->admin(['name' => 'Viewer Admin']);
        $viewer->forceFill(['last_active_at' => now()])->save();

        $countQueries = function () use ($viewer): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAsJwt($viewer->fresh())->getJson('/api/admin/actions')->assertOk();
            $count = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $count;
        };

        $actor = $this->admin(['name' => 'Actor One']);
        $this->at('2026-12-20 10:00:00', fn () => $this->record($actor, AdminActionType::USER_SUSPENDED, 'user', 1, 'User One'));
        $small = $countQueries();

        for ($i = 0; $i < 8; $i++) {
            $other = $this->admin(['name' => "Actor {$i}"]);
            $this->at('2026-12-21 10:00:00', fn () => $this->record($other, AdminActionType::PRODUCE_DELETED, 'produce', 100 + $i, "Produce {$i}"));
        }

        $large = $countQueries();

        $this->assertSame($small, $large, 'The audit list must not run queries per row (admin.avatar eager loaded).');
        $this->assertLessThanOrEqual(10, $large);
    }
}
