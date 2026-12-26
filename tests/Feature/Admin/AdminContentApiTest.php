<?php

namespace Tests\Feature\Admin;

use App\Enums\AdminActionType;
use App\Models\AdminAction;
use App\Models\Blog;
use App\Models\Equipment;
use App\Models\Produce;
use App\Models\Report;
use App\Models\User;
use Carbon\Carbon;
use CloudinaryLabs\CloudinaryLaravel\Facades\Cloudinary;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * BE-9.4: admin content lists + direct delete (backend plan §3.15, decision AD4).
 * Owner decisions (2026-12-26): new AdminProduceResource / AdminEquipmentResource /
 * AdminBlogResource with `owner` = UserPublicResource and photo URLs (no seller phone/email);
 * produce/equipment search matches title only, blog search matches title or description
 * (case-insensitive); categories validated against ProduceCategory / EquipmentCategory /
 * new BlogCategory enum; per_page capped at admin.max_per_page.
 */
class AdminContentApiTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER_KEYS = ['id', 'name', 'avatar_url', 'district', 'member_since'];

    private const PRODUCE_KEYS = [
        'id', 'title', 'description', 'category', 'price', 'unit', 'available_units_left',
        'location', 'harvest_date', 'image_urls', 'created_at', 'owner',
    ];

    private const EQUIPMENT_KEYS = [
        'id', 'title', 'description', 'category', 'type', 'condition', 'price',
        'location', 'manufacturing_date', 'image_urls', 'created_at', 'owner',
    ];

    private const BLOG_KEYS = [
        'id', 'title', 'description', 'category', 'image_url', 'blogger_name', 'created_at', 'owner',
    ];

    private int $nid = 7300000000;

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
        return User::factory()->admin()->create(array_merge([
            'name' => 'Site Admin',
            'email' => 'admin@agri.test',
        ], $attributes));
    }

    private function seller(array $attributes = []): User
    {
        return User::factory()->completeProfile((string) $this->nid++)->create($attributes);
    }

    private function produceBy(User $seller, array $overrides = []): Produce
    {
        return Produce::create(array_merge([
            'title' => 'Fresh Rice', 'image_urls' => ['https://cdn/a.jpg'], 'description' => 'Good rice',
            'category' => 'grains', 'price' => 50, 'unit' => 'kg', 'available_units_left' => 10,
            'location' => 'Gazipur', 'harvest_date' => '2026-12-20', 'user_id' => $seller->id,
        ], $overrides));
    }

    private function equipmentBy(User $seller, array $overrides = []): Equipment
    {
        return Equipment::create(array_merge([
            'title' => 'Tractor', 'image_urls' => ['https://cdn/t.jpg'], 'category' => 'tractor',
            'type' => 'for rent', 'condition' => 'used', 'description' => 'Works well', 'price' => 2000,
            'location' => 'Gazipur', 'manufacturing_date' => '2022-01-15', 'user_id' => $seller->id,
        ], $overrides));
    }

    private function blogBy(User $author, array $overrides = []): Blog
    {
        return Blog::create(array_merge([
            'title' => 'Farming Tips', 'description' => 'Use compost for healthy soil.',
            'category' => 'Farming Tips', 'image_url' => 'https://cdn/blog.jpg', 'public_id' => 'blogs/1',
            'user_id' => $author->id, 'blogger_name' => $author->name,
        ], $overrides));
    }

    private function makeReport(User $reporter, string $type, int $targetId, string $title): Report
    {
        $snapshot = ['title' => $title, 'description' => 'Snapshot description'];

        return Report::create([
            'reporter_id' => $reporter->id,
            'reportable_type' => $type,
            'reportable_id' => $targetId,
            'reported_user_id' => null,
            'reason' => 'spam',
            'details' => 'Looks like spam',
            'snapshot' => $snapshot,
            'snapshot_hash' => hash('sha256', json_encode($snapshot)),
            'status' => 'pending_ai',
        ]);
    }

    public function test_produce_list_returns_admin_summary_rows_newest_first_with_public_owner(): void
    {
        Carbon::setTestNow('2026-12-26 12:00:00');
        $admin = $this->admin();
        $seller = $this->at('2026-12-19 09:00:00', fn () => $this->seller(['name' => 'Rahim Uddin', 'email' => 'rahim@example.com']));
        $otherSeller = $this->at('2026-12-18 09:00:00', fn () => $this->seller(['name' => 'Karim Mia']));
        $older = $this->at('2026-12-20 10:00:00', fn () => $this->produceBy($seller));
        $newer = $this->at('2026-12-22 10:00:00', fn () => $this->produceBy($otherSeller, [
            'title' => 'Red Apple', 'category' => 'fruits', 'price' => 120, 'available_units_left' => 7,
            'location' => 'Dhaka', 'harvest_date' => '2026-12-21',
            'image_urls' => ['https://cdn/apple1.jpg', 'https://cdn/apple2.jpg'],
        ]));

        $response = $this->actingAsJwt($admin)->getJson('/api/admin/produces')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('pagination', [
                'current_page' => 1,
                'per_page' => 20,
                'total' => 2,
                'last_page' => 1,
            ]);

        $rows = $response->json('data');
        $this->assertCount(2, $rows);
        $this->assertSame([$newer->id, $older->id], array_column($rows, 'id'));
        $this->assertSame(self::PRODUCE_KEYS, array_keys($rows[0]));
        $this->assertSame(self::PRODUCE_KEYS, array_keys($rows[1]));

        $row = $rows[1];
        $this->assertSame($older->id, $row['id']);
        $this->assertSame('Fresh Rice', $row['title']);
        $this->assertSame('Good rice', $row['description']);
        $this->assertSame('grains', $row['category']);
        $this->assertSame('50.00', $row['price']);
        $this->assertSame('kg', $row['unit']);
        $this->assertSame(10, $row['available_units_left']);
        $this->assertSame('Gazipur', $row['location']);
        $this->assertSame('2026-12-20', $row['harvest_date']);
        $this->assertSame(['https://cdn/a.jpg'], $row['image_urls']);
        $this->assertSame('2026-12-20T10:00:00+00:00', $row['created_at']);
        $this->assertSame(self::OWNER_KEYS, array_keys($row['owner']));
        $this->assertSame($seller->id, $row['owner']['id']);
        $this->assertSame('Rahim Uddin', $row['owner']['name']);
        $this->assertSame('Gazipur', $row['owner']['district']);
        $this->assertSame('2026-12-19', $row['owner']['member_since']);

        $this->assertSame(['https://cdn/apple1.jpg', 'https://cdn/apple2.jpg'], $rows[0]['image_urls']);
        $this->assertSame('Karim Mia', $rows[0]['owner']['name']);
        $this->assertArrayNotHasKey('phone', $row['owner']);
        $this->assertArrayNotHasKey('email', $row['owner']);

        $content = $response->getContent();
        $this->assertStringNotContainsString($seller->phone, $content);
        $this->assertStringNotContainsString('rahim@example.com', $content);
        $this->assertStringNotContainsString('"user_id"', $content);
    }

    public function test_equipment_list_returns_admin_summary_rows_newest_first_with_public_owner(): void
    {
        Carbon::setTestNow('2026-12-26 12:00:00');
        $admin = $this->admin();
        $seller = $this->at('2026-12-19 09:00:00', fn () => $this->seller(['name' => 'Rahim Uddin', 'email' => 'rahim@example.com']));
        $older = $this->at('2026-12-20 10:00:00', fn () => $this->equipmentBy($seller));
        $newer = $this->at('2026-12-22 11:00:00', fn () => $this->equipmentBy($seller, [
            'title' => 'Harvester', 'category' => 'harvester', 'type' => 'for sale', 'condition' => 'new',
            'price' => 50000, 'manufacturing_date' => '2025-03-01', 'location' => 'Dhaka',
            'image_urls' => ['https://cdn/h.jpg'],
        ]));

        $response = $this->actingAsJwt($admin)->getJson('/api/admin/equipment')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('pagination.total', 2);

        $rows = $response->json('data');
        $this->assertSame([$newer->id, $older->id], array_column($rows, 'id'));
        $this->assertSame(self::EQUIPMENT_KEYS, array_keys($rows[0]));

        $row = $rows[1];
        $this->assertSame($older->id, $row['id']);
        $this->assertSame('Tractor', $row['title']);
        $this->assertSame('Works well', $row['description']);
        $this->assertSame('tractor', $row['category']);
        $this->assertSame('for rent', $row['type']);
        $this->assertSame('used', $row['condition']);
        $this->assertSame('2000.00', $row['price']);
        $this->assertSame('Gazipur', $row['location']);
        $this->assertSame('2022-01-15', $row['manufacturing_date']);
        $this->assertSame(['https://cdn/t.jpg'], $row['image_urls']);
        $this->assertSame('2026-12-20T10:00:00+00:00', $row['created_at']);
        $this->assertSame(self::OWNER_KEYS, array_keys($row['owner']));
        $this->assertSame($seller->id, $row['owner']['id']);
        $this->assertSame('Rahim Uddin', $row['owner']['name']);

        $content = $response->getContent();
        $this->assertStringNotContainsString($seller->phone, $content);
        $this->assertStringNotContainsString('rahim@example.com', $content);
        $this->assertStringNotContainsString('"user_id"', $content);
    }

    public function test_blog_list_returns_admin_summary_rows_newest_first_with_public_owner(): void
    {
        Carbon::setTestNow('2026-12-26 12:00:00');
        $admin = $this->admin();
        $author = $this->at('2026-12-19 09:00:00', fn () => $this->seller(['name' => 'Rahim Uddin', 'email' => 'rahim@example.com']));
        $older = $this->at('2026-12-20 10:00:00', fn () => $this->blogBy($author));
        $newer = $this->at('2026-12-22 11:00:00', fn () => $this->blogBy($author, [
            'title' => 'Rice Market News', 'category' => 'Market Update',
            'description' => 'Prices rose this week.', 'image_url' => 'https://cdn/news.jpg', 'public_id' => 'blogs/2',
        ]));

        $response = $this->actingAsJwt($admin)->getJson('/api/admin/blog')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('pagination', [
                'current_page' => 1,
                'per_page' => 20,
                'total' => 2,
                'last_page' => 1,
            ]);

        $rows = $response->json('data');
        $this->assertSame([$newer->id, $older->id], array_column($rows, 'id'));
        $this->assertSame(self::BLOG_KEYS, array_keys($rows[0]));

        $row = $rows[1];
        $this->assertSame($older->id, $row['id']);
        $this->assertSame('Farming Tips', $row['title']);
        $this->assertSame('Use compost for healthy soil.', $row['description']);
        $this->assertSame('Farming Tips', $row['category']);
        $this->assertSame('https://cdn/blog.jpg', $row['image_url']);
        $this->assertSame($author->name, $row['blogger_name']);
        $this->assertSame('2026-12-20T10:00:00+00:00', $row['created_at']);
        $this->assertSame(self::OWNER_KEYS, array_keys($row['owner']));
        $this->assertSame($author->id, $row['owner']['id']);

        $content = $response->getContent();
        $this->assertStringNotContainsString($author->phone, $content);
        $this->assertStringNotContainsString('rahim@example.com', $content);
        $this->assertStringNotContainsString('"user_id"', $content);
    }

    public function test_produce_search_matches_title_only_and_category_is_validated(): void
    {
        $admin = $this->admin();
        $seller = $this->seller();
        $rice = $this->produceBy($seller, ['title' => 'Fresh Rice', 'category' => 'grains']);
        $apple = $this->produceBy($seller, ['title' => 'Red Apple', 'category' => 'fruits', 'unit' => 'pieces']);
        $basmati = $this->produceBy($seller, ['title' => 'Basmati Rice', 'category' => 'grains']);

        $ids = fn (string $query) => array_column(
            $this->actingAsJwt($admin)->getJson('/api/admin/produces?'.$query)->assertOk()->json('data'),
            'id',
        );

        $this->assertEqualsCanonicalizing([$rice->id, $basmati->id], $ids('search=rice'));
        $this->assertEqualsCanonicalizing([$rice->id, $basmati->id], $ids('search=RICE'));
        $this->assertSame([$apple->id], $ids('search=APPLE'));
        $this->assertSame([], $ids('search=no-such-produce'));
        $this->assertEqualsCanonicalizing([$rice->id, $basmati->id], $ids('category=grains'));
        $this->assertSame([$apple->id], $ids('category=fruits'));
        $this->assertSame([$basmati->id], $ids('search=basmati&category=grains'));
        $this->assertSame([$basmati->id], $ids('search=rice&category=grains&search=basmati'));
        $this->assertSame([], $ids('search=rice&category=fruits'));

        // Search is by title only, not description.
        $this->assertSame([], $ids('search=Good'));

        foreach ([
            'category=not-a-category' => 'category',
            'category=tractor' => 'category',
            'per_page=0' => 'per_page',
            'page=0' => 'page',
        ] as $query => $field) {
            $this->actingAsJwt($admin)->getJson('/api/admin/produces?'.$query)
                ->assertUnprocessable()
                ->assertJsonPath('success', false)
                ->assertJsonValidationErrors($field);
        }
    }

    public function test_equipment_search_matches_title_only_and_category_is_validated(): void
    {
        $admin = $this->admin();
        $seller = $this->seller();
        $tractor = $this->equipmentBy($seller, ['title' => 'Power Tractor', 'category' => 'tractor']);
        $harvester = $this->equipmentBy($seller, ['title' => 'Rice Harvester', 'category' => 'harvester', 'type' => 'for sale']);
        $smallTractor = $this->equipmentBy($seller, ['title' => 'Small Tractor', 'category' => 'tractor', 'condition' => 'new']);

        $ids = fn (string $query) => array_column(
            $this->actingAsJwt($admin)->getJson('/api/admin/equipment?'.$query)->assertOk()->json('data'),
            'id',
        );

        $this->assertEqualsCanonicalizing([$tractor->id, $smallTractor->id], $ids('search=tractor'));
        $this->assertEqualsCanonicalizing([$tractor->id, $smallTractor->id], $ids('search=TRACTOR'));
        $this->assertSame([$harvester->id], $ids('category=harvester'));
        $this->assertEqualsCanonicalizing([$tractor->id, $smallTractor->id], $ids('category=tractor'));
        $this->assertSame([$smallTractor->id], $ids('search=small&category=tractor'));
        $this->assertSame([], $ids('search=harvester&category=tractor'));
        $this->assertSame([], $ids('search=Works'));

        foreach (['category=bulldozer' => 'category', 'category=grains' => 'category'] as $query => $field) {
            $this->actingAsJwt($admin)->getJson('/api/admin/equipment?'.$query)
                ->assertUnprocessable()
                ->assertJsonPath('success', false)
                ->assertJsonValidationErrors($field);
        }
    }

    public function test_blog_search_matches_title_or_description_and_category_is_validated(): void
    {
        $admin = $this->admin();
        $author = $this->seller();
        $tips = $this->blogBy($author, [
            'title' => 'Farming Tips', 'description' => 'Use compost for healthy soil.', 'category' => 'Farming Tips',
        ]);
        $market = $this->blogBy($author, [
            'title' => 'Rice Market News', 'description' => 'Prices rose this week.', 'category' => 'Market Update',
        ]);
        $policy = $this->blogBy($author, [
            'title' => 'New Farming Rules', 'description' => 'Policy changes for farmers.', 'category' => 'Policy Update',
        ]);

        $ids = fn (string $query) => array_column(
            $this->actingAsJwt($admin)->getJson('/api/admin/blog?'.$query)->assertOk()->json('data'),
            'id',
        );

        $this->assertSame([$tips->id], $ids('search=compost'));
        $this->assertSame([$tips->id], $ids('search=COMPOST'));
        $this->assertSame([$market->id], $ids('search=rice'));
        $this->assertEqualsCanonicalizing([$tips->id, $policy->id], $ids('search=farming'));
        $this->assertSame([$tips->id], $ids('category='.rawurlencode('Farming Tips')));
        $this->assertSame([$market->id], $ids('category='.rawurlencode('Market Update')));
        $this->assertSame([$policy->id], $ids('search=policy&category='.rawurlencode('Policy Update')));
        $this->assertSame([], $ids('search=policy&category='.rawurlencode('Market Update')));
        $this->assertSame([], $ids('search=no-such-blog'));

        foreach (['category=fruits' => 'category', 'category=farming+Tips' => 'category', 'category=Other' => 'category'] as $query => $field) {
            $this->actingAsJwt($admin)->getJson('/api/admin/blog?'.$query)
                ->assertUnprocessable()
                ->assertJsonPath('success', false)
                ->assertJsonValidationErrors($field);
        }
    }

    public function test_content_pagination_pages_and_per_page_cap(): void
    {
        Carbon::setTestNow('2026-12-26 12:00:00');
        $admin = $this->admin();
        $seller = $this->seller();
        $produces = collect(range(1, 3))->map(fn ($i) => $this->produceBy($seller, ['title' => "Produce {$i}"]));
        $equipment = collect(range(1, 3))->map(fn ($i) => $this->equipmentBy($seller, ['title' => "Equipment {$i}"]));
        $blogs = collect(range(1, 3))->map(fn ($i) => $this->blogBy($seller, ['title' => "Blog {$i}", 'public_id' => "blogs/{$i}"]));

        foreach ([
            '/api/admin/produces' => $produces->pluck('id')->reverse()->values()->all(),
            '/api/admin/equipment' => $equipment->pluck('id')->reverse()->values()->all(),
            '/api/admin/blog' => $blogs->pluck('id')->reverse()->values()->all(),
        ] as $url => $expectedIds) {
            $page1 = $this->actingAsJwt($admin)->getJson($url.'?per_page=2&page=1')->assertOk();
            $this->assertSame(array_slice($expectedIds, 0, 2), array_column($page1->json('data'), 'id'));
            $page1->assertJsonPath('pagination', [
                'current_page' => 1,
                'per_page' => 2,
                'total' => 3,
                'last_page' => 2,
            ]);

            $page2 = $this->actingAsJwt($admin)->getJson($url.'?per_page=2&page=2')->assertOk();
            $this->assertSame(array_slice($expectedIds, 2), array_column($page2->json('data'), 'id'));
            $page2->assertJsonPath('pagination.current_page', 2);
        }

        // per_page is capped at admin.max_per_page (50).
        $this->actingAsJwt($admin)->getJson('/api/admin/produces?per_page=500')
            ->assertOk()
            ->assertJsonPath('pagination.per_page', 50);
    }

    public function test_delete_produce_removes_the_row_audits_and_keeps_report_snapshots(): void
    {
        Carbon::setTestNow('2026-12-26 12:00:00');
        Cloudinary::shouldReceive('destroy')->never();
        $admin = $this->admin();
        $seller = $this->seller();
        $reporter = User::factory()->create();
        $produce = $this->produceBy($seller, ['title' => 'Duplicate Rice']);
        $report = $this->makeReport($reporter, 'produce', $produce->id, 'Duplicate Rice');

        $response = $this->actingAsJwt($admin)
            ->deleteJson("/api/admin/produces/{$produce->id}", ['reason' => 'Duplicate listing'])
            ->assertOk();

        $this->assertSame(['success' => true], $response->json());
        $this->assertModelMissing($produce);
        $this->getJson("/api/produces/{$produce->id}")->assertNotFound();

        $fresh = $report->fresh();
        $this->assertNotNull($fresh);
        $this->assertSame('produce', $fresh->reportable_type);
        $this->assertSame($produce->id, $fresh->reportable_id);
        $this->assertSame('Duplicate Rice', $fresh->snapshot['title']);
        $this->assertSame('Snapshot description', $fresh->snapshot['description']);
        $this->assertSame('pending_ai', $fresh->status->value);
        $this->assertNull($fresh->decision);

        $this->assertSame(1, AdminAction::count());
        $audit = AdminAction::firstOrFail();
        $this->assertSame($admin->id, $audit->admin_id);
        $this->assertSame(AdminActionType::PRODUCE_DELETED, $audit->action);
        $this->assertSame('produce', $audit->target_type);
        $this->assertSame($produce->id, $audit->target_id);
        $this->assertSame('Duplicate Rice', $audit->target_label);
        $this->assertSame('Duplicate listing', $audit->reason);
        $this->assertNull($audit->meta);
        $this->assertSame('2026-12-26 12:00:00', $audit->created_at->toDateTimeString());
    }

    public function test_delete_equipment_removes_the_row_audits_and_keeps_report_snapshots(): void
    {
        Carbon::setTestNow('2026-12-26 12:00:00');
        Cloudinary::shouldReceive('destroy')->never();
        $admin = $this->admin();
        $seller = $this->seller();
        $reporter = User::factory()->create();
        $equipment = $this->equipmentBy($seller, ['title' => 'Broken Tractor']);
        $report = $this->makeReport($reporter, 'equipment', $equipment->id, 'Broken Tractor');

        $response = $this->actingAsJwt($admin)
            ->deleteJson("/api/admin/equipment/{$equipment->id}", ['reason' => 'Broken equipment listing'])
            ->assertOk();

        $this->assertSame(['success' => true], $response->json());
        $this->assertModelMissing($equipment);
        $this->getJson("/api/equipment/{$equipment->id}")->assertNotFound();

        $fresh = $report->fresh();
        $this->assertNotNull($fresh);
        $this->assertSame('equipment', $fresh->reportable_type);
        $this->assertSame($equipment->id, $fresh->reportable_id);
        $this->assertSame('Broken Tractor', $fresh->snapshot['title']);
        $this->assertSame('pending_ai', $fresh->status->value);

        $audit = AdminAction::firstOrFail();
        $this->assertSame($admin->id, $audit->admin_id);
        $this->assertSame(AdminActionType::EQUIPMENT_DELETED, $audit->action);
        $this->assertSame('equipment', $audit->target_type);
        $this->assertSame($equipment->id, $audit->target_id);
        $this->assertSame('Broken Tractor', $audit->target_label);
        $this->assertSame('Broken equipment listing', $audit->reason);
        $this->assertNull($audit->meta);
    }

    public function test_delete_blog_destroys_its_cloudinary_image_audits_and_keeps_report_snapshots(): void
    {
        Carbon::setTestNow('2026-12-26 12:00:00');
        Cloudinary::shouldReceive('destroy')->once()->with('blogs/delete-me')->andReturnNull();
        $admin = $this->admin();
        $author = $this->seller();
        $reporter = User::factory()->create();
        $blog = $this->blogBy($author, ['title' => 'Misleading Blog', 'public_id' => 'blogs/delete-me']);
        $report = $this->makeReport($reporter, 'blog', $blog->id, 'Misleading Blog');

        $response = $this->actingAsJwt($admin)
            ->deleteJson("/api/admin/blog/{$blog->id}", ['reason' => 'Misleading advice'])
            ->assertOk();

        $this->assertSame(['success' => true], $response->json());
        $this->assertModelMissing($blog);
        $this->getJson("/api/blogs/{$blog->id}")->assertNotFound();

        $fresh = $report->fresh();
        $this->assertNotNull($fresh);
        $this->assertSame('blog', $fresh->reportable_type);
        $this->assertSame($blog->id, $fresh->reportable_id);
        $this->assertSame('Misleading Blog', $fresh->snapshot['title']);
        $this->assertSame('pending_ai', $fresh->status->value);

        $audit = AdminAction::firstOrFail();
        $this->assertSame($admin->id, $audit->admin_id);
        $this->assertSame(AdminActionType::BLOG_DELETED, $audit->action);
        $this->assertSame('blog', $audit->target_type);
        $this->assertSame($blog->id, $audit->target_id);
        $this->assertSame('Misleading Blog', $audit->target_label);
        $this->assertSame('Misleading advice', $audit->reason);
        $this->assertNull($audit->meta);
        $this->assertSame('2026-12-26 12:00:00', $audit->created_at->toDateTimeString());
    }

    public function test_delete_blog_still_succeeds_and_logs_when_cloudinary_fails(): void
    {
        Log::spy();
        Cloudinary::shouldReceive('destroy')->once()->with('blogs/fail')->andThrow(new RuntimeException('Cloudinary down'));
        $admin = $this->admin();
        $author = $this->seller();
        $blog = $this->blogBy($author, ['title' => 'Failing Image Blog', 'public_id' => 'blogs/fail']);

        $this->actingAsJwt($admin)
            ->deleteJson("/api/admin/blog/{$blog->id}", ['reason' => 'Cleanup'])
            ->assertOk()
            ->assertExactJson(['success' => true]);

        $this->assertModelMissing($blog);
        $audit = AdminAction::firstOrFail();
        $this->assertSame(AdminActionType::BLOG_DELETED, $audit->action);
        $this->assertSame('Failing Image Blog', $audit->target_label);
        $this->assertSame('Cleanup', $audit->reason);

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message, array $context = []) => $message === 'Could not delete a removed blog image from Cloudinary'
                && ($context['error'] ?? null) === 'Cloudinary down')
            ->once();
    }

    public function test_delete_without_a_reason_or_with_a_blank_reason_stores_null(): void
    {
        $admin = $this->admin();
        $seller = $this->seller();
        $produce = $this->produceBy($seller, ['title' => 'No Reason Produce']);
        $equipment = $this->equipmentBy($seller, ['title' => 'Blank Reason Equipment']);

        $this->actingAsJwt($admin)->deleteJson("/api/admin/produces/{$produce->id}")
            ->assertOk()
            ->assertExactJson(['success' => true]);
        $this->assertNull(AdminAction::query()->where('target_id', $produce->id)->where('action', 'produce_deleted')->firstOrFail()->reason);

        $this->actingAsJwt($admin)->deleteJson("/api/admin/equipment/{$equipment->id}", ['reason' => '   '])
            ->assertOk();
        $this->assertNull(AdminAction::query()->where('target_id', $equipment->id)->where('action', 'equipment_deleted')->firstOrFail()->reason);
        $this->assertDatabaseMissing('produce', ['id' => $produce->id]);
        $this->assertDatabaseMissing('equipment', ['id' => $equipment->id]);
    }

    public function test_delete_reason_is_capped_at_500_and_an_overlong_reason_writes_nothing(): void
    {
        Cloudinary::shouldReceive('destroy')->never();
        $admin = $this->admin();
        $seller = $this->seller();
        $produce = $this->produceBy($seller, ['title' => 'Capped Reason Produce']);

        $this->actingAsJwt($admin)
            ->deleteJson("/api/admin/produces/{$produce->id}", ['reason' => str_repeat('a', 501)])
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonValidationErrors('reason');

        $this->assertDatabaseHas('produce', ['id' => $produce->id]);
        $this->assertSame(0, AdminAction::count());

        $max = str_repeat('b', 500);
        $this->actingAsJwt($admin)
            ->deleteJson("/api/admin/produces/{$produce->id}", ['reason' => $max])
            ->assertOk()
            ->assertExactJson(['success' => true]);

        $this->assertDatabaseMissing('produce', ['id' => $produce->id]);
        $this->assertSame($max, AdminAction::firstOrFail()->reason);
        $this->assertSame(500, strlen(AdminAction::firstOrFail()->reason));
    }

    public function test_delete_unknown_content_returns_404_without_audit_or_cloudinary_calls(): void
    {
        Cloudinary::shouldReceive('destroy')->never();
        $admin = $this->admin();

        $this->actingAsJwt($admin)->deleteJson('/api/admin/produces/999999')
            ->assertNotFound()
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'LISTING_NOT_FOUND');

        $this->actingAsJwt($admin)->deleteJson('/api/admin/equipment/999999')
            ->assertNotFound()
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'LISTING_NOT_FOUND');

        $this->actingAsJwt($admin)->deleteJson('/api/admin/blog/999999')
            ->assertNotFound()
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'BLOG_NOT_FOUND');

        $this->actingAsJwt($admin)->deleteJson('/api/admin/blog/not-a-number')->assertNotFound();

        $this->assertSame(0, AdminAction::count());
    }

    public function test_guests_get_401_and_non_admins_get_403_on_admin_content_endpoints(): void
    {
        $seller = $this->seller();
        $produce = $this->produceBy($seller);
        $equipment = $this->equipmentBy($seller);
        $blog = $this->blogBy($seller);

        $gets = ['/api/admin/produces', '/api/admin/equipment', '/api/admin/blog'];
        $deletes = [
            "/api/admin/produces/{$produce->id}",
            "/api/admin/equipment/{$equipment->id}",
            "/api/admin/blog/{$blog->id}",
        ];

        foreach ($gets as $url) {
            $this->getJson($url)->assertUnauthorized();
        }
        foreach ($deletes as $url) {
            $this->deleteJson($url, [])->assertUnauthorized();
        }

        $plain = User::factory()->create();
        foreach ($gets as $url) {
            $this->actingAsJwt($plain)->getJson($url)
                ->assertForbidden()
                ->assertJsonPath('success', false)
                ->assertJsonPath('code', 'FORBIDDEN');
        }
        foreach ($deletes as $url) {
            $this->actingAsJwt($plain)->deleteJson($url, [])
                ->assertForbidden()
                ->assertJsonPath('success', false)
                ->assertJsonPath('code', 'FORBIDDEN');
        }

        $this->assertDatabaseHas('produce', ['id' => $produce->id]);
        $this->assertDatabaseHas('equipment', ['id' => $equipment->id]);
        $this->assertDatabaseHas('blogs', ['id' => $blog->id]);
        $this->assertSame(0, AdminAction::count());
    }

    public function test_content_lists_use_a_fixed_number_of_queries_regardless_of_rows(): void
    {
        Carbon::setTestNow('2026-12-26 12:00:00');
        $admin = $this->admin();
        $admin->forceFill(['last_active_at' => now()])->save();

        $countQueries = function (string $url) use ($admin): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAsJwt($admin->fresh())->getJson($url)->assertOk();
            $count = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $count;
        };

        $owner = $this->seller();
        $this->produceBy($owner);
        $this->equipmentBy($owner);
        $this->blogBy($owner);
        $urls = ['/api/admin/produces', '/api/admin/equipment', '/api/admin/blog'];
        $small = array_map($countQueries, $urls);

        for ($i = 0; $i < 6; $i++) {
            $user = $this->seller();
            $this->produceBy($user, ['title' => "Produce {$i}"]);
            $this->equipmentBy($user, ['title' => "Equipment {$i}"]);
            $this->blogBy($user, ['title' => "Blog {$i}", 'public_id' => "blogs/{$i}"]);
        }

        $large = array_map($countQueries, $urls);

        $this->assertSame($small, $large, 'Content lists must not run queries per row (owner.avatar eager loaded).');
        foreach ($large as $count) {
            $this->assertLessThanOrEqual(10, $count);
        }
    }
}
