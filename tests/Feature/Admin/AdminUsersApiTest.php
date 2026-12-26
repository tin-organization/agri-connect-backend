<?php

namespace Tests\Feature\Admin;

use App\Models\Blog;
use App\Models\ContactReveal;
use App\Models\Equipment;
use App\Models\Produce;
use App\Models\Report;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * BE-9.3.1: GET /api/admin/users and GET /api/admin/users/{id} (backend plan §3.15, decision AD3).
 */
class AdminUsersApiTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN_USER_KEYS = [
        'id', 'name', 'avatar_url', 'district', 'member_since',
        'email', 'phone', 'nid_masked', 'has_nid', 'role',
        'suspended_at', 'last_active_at', 'created_at',
        'produce_count', 'equipment_count', 'blog_count',
        'reports_filed_count', 'reports_against_count',
        'contact_reveals_given_count', 'contact_reveals_received_count',
    ];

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

    /** Run $callback with the clock frozen at $time, then restore the previous test time. */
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
        return $this->at('2026-11-01 00:00:00', fn () => User::factory()->admin()->create(array_merge([
            'name' => 'Site Admin',
            'email' => 'admin@agri.test',
        ], $attributes)));
    }

    private function produceBy(User $seller): Produce
    {
        return Produce::create([
            'title' => 'Fresh Rice', 'image_urls' => ['https://cdn/a.jpg'], 'description' => 'Good rice',
            'category' => 'grains', 'price' => 50, 'unit' => 'kg', 'available_units_left' => 10,
            'location' => 'Gazipur', 'harvest_date' => '2026-12-20', 'user_id' => $seller->id,
        ]);
    }

    private function equipmentBy(User $seller): Equipment
    {
        return Equipment::create([
            'title' => 'Tractor', 'image_urls' => ['https://cdn/t.jpg'], 'category' => 'tractor',
            'type' => 'for rent', 'condition' => 'used', 'description' => 'Works well', 'price' => 2000,
            'location' => 'Gazipur', 'manufacturing_date' => '2022-01-15', 'user_id' => $seller->id,
        ]);
    }

    private function blogBy(User $author): Blog
    {
        return Blog::create([
            'title' => 'Farming Tips', 'description' => 'Use compost for healthy soil.',
            'category' => 'Farming Tips', 'image_url' => 'https://cdn/blog.jpg', 'public_id' => 'blogs/1',
            'user_id' => $author->id, 'blogger_name' => $author->name,
        ]);
    }

    private function makeReport(array $attributes): Report
    {
        $snapshot = ['title' => 'Snapshot'];

        return Report::create(array_merge([
            'reportable_type' => 'produce',
            'reportable_id' => 1,
            'reason' => 'spam',
            'details' => 'Looks like spam',
            'snapshot' => $snapshot,
            'snapshot_hash' => hash('sha256', json_encode($snapshot)),
            'status' => 'pending_ai',
        ], $attributes));
    }

    public function test_guests_get_401_and_non_admins_get_403_on_all_admin_user_endpoints(): void
    {
        $target = User::factory()->create();
        $requests = [
            ['getJson', '/api/admin/users'],
            ['getJson', "/api/admin/users/{$target->id}"],
            ['postJson', "/api/admin/users/{$target->id}/suspend"],
            ['postJson', "/api/admin/users/{$target->id}/unsuspend"],
        ];

        foreach ($requests as [$method, $url]) {
            $this->{$method}($url, [])->assertUnauthorized();
        }

        $plain = User::factory()->create();
        foreach ($requests as [$method, $url]) {
            $this->actingAsJwt($plain)->{$method}($url, [])
                ->assertForbidden()
                ->assertJsonPath('success', false)
                ->assertJsonPath('code', 'FORBIDDEN');
        }

        $this->assertNull($target->fresh()->suspended_at);
        $this->assertSame(0, DB::table('admin_actions')->count());
    }

    public function test_list_returns_admin_user_resources_newest_first_with_counts_and_masked_nid(): void
    {
        Carbon::setTestNow('2026-12-26 12:00:00');
        $admin = $this->admin();
        $other = $this->at('2026-12-20 10:00:00', fn () => User::factory()->completeProfile('7200000000')->create());
        $target = $this->at('2026-12-21 10:00:00', fn () => User::factory()->completeProfile('7000000001')->create([
            'name' => 'Rahim Uddin',
            'email' => 'rahim@example.com',
        ]));
        $newest = $this->at('2026-12-22 10:00:00', fn () => User::factory()->create(['name' => 'Newest User']));

        // Target has 2 produce, 1 equipment, 1 blog, 2 reports filed, 1 report against,
        // 2 reveals given and 1 revealed received.
        $this->produceBy($target);
        $this->produceBy($target);
        $this->equipmentBy($target);
        $this->blogBy($target);
        $this->makeReport(['reporter_id' => $target->id, 'reported_user_id' => $other->id, 'reportable_id' => 1]);
        $this->makeReport(['reporter_id' => $target->id, 'reported_user_id' => $other->id, 'reportable_id' => 2]);
        $this->makeReport(['reporter_id' => $other->id, 'reported_user_id' => $target->id, 'reportable_id' => 3]);
        ContactReveal::create(['viewer_id' => $target->id, 'seller_id' => $other->id, 'listing_type' => 'produce', 'listing_id' => 1]);
        ContactReveal::create(['viewer_id' => $target->id, 'seller_id' => $other->id, 'listing_type' => 'produce', 'listing_id' => 1]);
        ContactReveal::create(['viewer_id' => $other->id, 'seller_id' => $target->id, 'listing_type' => 'equipment', 'listing_id' => 4]);

        $response = $this->actingAsJwt($admin)->getJson('/api/admin/users')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('pagination', [
                'current_page' => 1,
                'per_page' => 20,
                'total' => 4,
                'last_page' => 1,
            ]);

        $rows = $response->json('data');
        $this->assertCount(4, $rows);
        $this->assertSame([$newest->id, $target->id, $other->id, $admin->id], array_column($rows, 'id'));
        $this->assertSame(self::ADMIN_USER_KEYS, array_keys($rows[0]));
        $this->assertSame(self::ADMIN_USER_KEYS, array_keys($rows[1]));

        $row = $rows[1];
        $this->assertSame('Rahim Uddin', $row['name']);
        $this->assertSame('rahim@example.com', $row['email']);
        $this->assertSame($target->phone, $row['phone']);
        $this->assertSame('•••••••••0001', $row['nid_masked']);
        $this->assertTrue($row['has_nid']);
        $this->assertSame('user', $row['role']);
        $this->assertNull($row['suspended_at']);
        $this->assertSame('2026-12-21T10:00:00+00:00', $row['created_at']);
        $this->assertSame('2026-12-21', $row['member_since']);
        $this->assertSame(2, $row['produce_count']);
        $this->assertSame(1, $row['equipment_count']);
        $this->assertSame(1, $row['blog_count']);
        $this->assertSame(2, $row['reports_filed_count']);
        $this->assertSame(1, $row['reports_against_count']);
        $this->assertSame(2, $row['contact_reveals_given_count']);
        $this->assertSame(1, $row['contact_reveals_received_count']);

        $this->assertSame('admin', $rows[3]['role']);
        $this->assertSame('admin@agri.test', $rows[3]['email']);
        $this->assertNull($rows[0]['nid_masked']);
        $this->assertFalse($rows[0]['has_nid']);

        $content = $response->getContent();
        $this->assertStringNotContainsString('7000000001', $content);
        $this->assertStringNotContainsString('nid_hash', $content);
        $this->assertStringNotContainsString('nid_encrypted', $content);
        $this->assertStringNotContainsString('password', $content);
    }

    public function test_search_matches_name_or_email_case_insensitively(): void
    {
        $admin = $this->admin();
        $rahim = User::factory()->create(['name' => 'Rahim Uddin', 'email' => 'rahim@example.com']);
        $rahima = User::factory()->create(['name' => 'Rahima Begum', 'email' => 'rahima@example.com']);
        $karim = User::factory()->create(['name' => 'Karim Mia', 'email' => 'karim@other.org']);

        $search = function (string $term) use ($admin) {
            return $this->actingAsJwt($admin)->getJson('/api/admin/users?search='.urlencode($term))->assertOk();
        };

        $this->assertEqualsCanonicalizing(
            [$rahim->id, $rahima->id],
            array_column($search('rahim')->json('data'), 'id'),
        );
        $this->assertSame([$rahima->id], array_column($search('RAHIMA')->json('data'), 'id'));
        $this->assertSame([$karim->id], array_column($search('OTHER.ORG')->json('data'), 'id'));
        $this->assertEqualsCanonicalizing(
            [$rahim->id, $rahima->id],
            array_column($search('example.com')->json('data'), 'id'),
        );

        $empty = $search('no-such-user');
        $this->assertSame([], $empty->json('data'));
        $this->assertSame(0, $empty->json('pagination.total'));
    }

    public function test_role_and_suspended_filters_and_validation(): void
    {
        $admin = $this->admin();
        $secondAdmin = User::factory()->admin()->create(['name' => 'Second Admin', 'email' => 'second@agri.test']);
        $active1 = User::factory()->create(['name' => 'A User', 'email' => 'a@example.com']);
        $suspended = User::factory()->suspended()->create(['name' => 'S User', 'email' => 's@example.com']);
        $active2 = User::factory()->create(['name' => 'B User', 'email' => 'b@example.com']);

        $ids = fn (string $query) => array_column(
            $this->actingAsJwt($admin)->getJson('/api/admin/users?'.$query)->assertOk()->json('data'),
            'id',
        );

        $this->assertEqualsCanonicalizing([$admin->id, $secondAdmin->id], $ids('role=admin'));
        $this->assertEqualsCanonicalizing([$active1->id, $suspended->id, $active2->id], $ids('role=user'));
        $this->assertSame([$suspended->id], $ids('suspended=1'));
        // "0" must filter (not be treated as an empty filter).
        $this->assertEqualsCanonicalizing([$admin->id, $secondAdmin->id, $active1->id, $active2->id], $ids('suspended=0'));
        $this->assertSame([$suspended->id], $ids('role=user&suspended=1'));
        $this->assertSame([$suspended->id], $ids('search=s@example.com&role=user&suspended=1'));
        $this->assertSame([], $ids('role=admin&suspended=1'));

        foreach ([
            'role=superadmin' => 'role',
            'suspended=2' => 'suspended',
            'suspended=yes' => 'suspended',
            'per_page=0' => 'per_page',
            'page=0' => 'page',
        ] as $query => $field) {
            $this->actingAsJwt($admin)->getJson('/api/admin/users?'.$query)
                ->assertUnprocessable()
                ->assertJsonPath('success', false)
                ->assertJsonValidationErrors($field);
        }
    }

    public function test_pagination_default_cap_and_pages(): void
    {
        Carbon::setTestNow('2026-12-26 12:00:00');
        $admin = $this->admin();
        $fillers = User::factory()->count(21)->create();
        $total = 22;
        $allIds = $fillers->pluck('id')->push($admin->id)->sortDesc()->values()->all();

        $first = $this->actingAsJwt($admin)->getJson('/api/admin/users')->assertOk();
        $this->assertCount(20, $first->json('data'));
        $this->assertSame(array_slice($allIds, 0, 20), array_column($first->json('data'), 'id'));
        $first->assertJsonPath('pagination', [
            'current_page' => 1,
            'per_page' => 20,
            'total' => $total,
            'last_page' => 2,
        ]);

        $second = $this->actingAsJwt($admin)->getJson('/api/admin/users?page=2')->assertOk();
        $this->assertCount(2, $second->json('data'));
        $this->assertSame(array_slice($allIds, 20), array_column($second->json('data'), 'id'));
        $second->assertJsonPath('pagination.current_page', 2);

        $third = $this->actingAsJwt($admin)->getJson('/api/admin/users?per_page=5&page=3')->assertOk();
        $this->assertCount(5, $third->json('data'));
        $this->assertSame(array_slice($allIds, 10, 5), array_column($third->json('data'), 'id'));
        $third->assertJsonPath('pagination', [
            'current_page' => 3,
            'per_page' => 5,
            'total' => $total,
            'last_page' => 5,
        ]);

        // per_page is capped at admin.max_per_page (50).
        $capped = $this->actingAsJwt($admin)->getJson('/api/admin/users?per_page=500')->assertOk();
        $capped->assertJsonPath('pagination.per_page', 50);
        $this->assertCount($total, $capped->json('data'));
    }

    public function test_show_returns_one_admin_user_with_counts_and_404_for_unknown(): void
    {
        $admin = $this->admin();
        $target = User::factory()->completeProfile('7000000009')->create(['name' => 'Target User']);
        $other = User::factory()->create();
        $this->produceBy($target);
        $this->blogBy($target);
        $this->makeReport(['reporter_id' => $target->id, 'reported_user_id' => $other->id]);
        ContactReveal::create(['viewer_id' => $target->id, 'seller_id' => $other->id, 'listing_type' => 'produce', 'listing_id' => 1]);

        $response = $this->actingAsJwt($admin)->getJson("/api/admin/users/{$target->id}")
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.id', $target->id)
            ->assertJsonPath('data.name', 'Target User')
            ->assertJsonPath('data.email', $target->email)
            ->assertJsonPath('data.role', 'user')
            ->assertJsonPath('data.nid_masked', '•••••••••0009')
            ->assertJsonPath('data.has_nid', true)
            ->assertJsonPath('data.produce_count', 1)
            ->assertJsonPath('data.equipment_count', 0)
            ->assertJsonPath('data.blog_count', 1)
            ->assertJsonPath('data.reports_filed_count', 1)
            ->assertJsonPath('data.reports_against_count', 0)
            ->assertJsonPath('data.contact_reveals_given_count', 1)
            ->assertJsonPath('data.contact_reveals_received_count', 0);

        $this->assertSame(self::ADMIN_USER_KEYS, array_keys($response->json('data')));
        $this->assertStringNotContainsString('7000000009', $response->getContent());
        $response->assertJsonMissingPath('data.nid');

        $this->actingAsJwt($admin)->getJson('/api/admin/users/999999')
            ->assertNotFound()
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'USER_NOT_FOUND');

        $this->actingAsJwt($admin)->getJson('/api/admin/users/not-a-number')->assertNotFound();
    }

    public function test_list_query_count_does_not_grow_with_rows(): void
    {
        Carbon::setTestNow('2026-12-26 12:00:00');
        $admin = $this->admin();
        // Avoid the online-status touch so both measurements have the same middleware queries.
        $admin->forceFill(['last_active_at' => now()])->save();

        $countQueries = function () use ($admin): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAsJwt($admin->fresh())->getJson('/api/admin/users')->assertOk();
            $count = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $count;
        };

        User::factory()->count(2)->create();
        $small = $countQueries();

        $other = User::factory()->create();
        for ($i = 0; $i < 8; $i++) {
            $user = User::factory()->create();
            $this->produceBy($user);
            $this->blogBy($user);
            $this->makeReport(['reporter_id' => $user->id, 'reported_user_id' => $other->id, 'reportable_id' => 100 + $i]);
            ContactReveal::create(['viewer_id' => $user->id, 'seller_id' => $other->id, 'listing_type' => 'produce', 'listing_id' => 1]);
        }

        $large = $countQueries();

        $this->assertSame($small, $large, 'The user list must not run queries per row (withCount + eager avatar).');
        $this->assertLessThanOrEqual(10, $large);
    }
}
