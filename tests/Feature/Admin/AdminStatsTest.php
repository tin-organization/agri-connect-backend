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
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * BE-9.2: GET /api/admin/stats (backend plan §3.15, decision AD2).
 * Owner decisions (2026-12-26): the 30-day window is the last `admin.stats_days` calendar days
 * inclusive of today (app timezone) ending now, so summary `*_30d` counts equal the series
 * sums; queue = { jobs_pending, jobs_failed, pending_ai, ai_failed, needs_attention,
 * oldest_pending_ai_at }; envelope { success, data: { summary, series, queue, recent } } with
 * recent.reports = latest 5 AdminReportSummaryResource (related_count computed) and
 * recent.users = newest 5 AdminUserResource (counts loaded).
 */
class AdminStatsTest extends TestCase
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

    private const REPORT_SUMMARY_KEYS = [
        'id', 'reportable_type', 'reportable_id', 'reported_user_id', 'reporter_id',
        'reason', 'details', 'status', 'created_at',
        'ai_verdict', 'ai_severity', 'ai_confidence', 'ai_recommendation', 'ai_summary',
        'related_count', 'decision', 'decided_at',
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

    private function admin(): User
    {
        $at = Carbon::parse('2026-11-01 00:00:00');

        return $this->at('2026-11-01 00:00:00', fn () => User::factory()->admin()->create([
            'last_active_at' => $at,
        ]));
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

    private function makeReveal(User $viewer, User $seller): ContactReveal
    {
        return ContactReveal::create([
            'viewer_id' => $viewer->id,
            'seller_id' => $seller->id,
            'listing_type' => 'produce',
            'listing_id' => 1,
        ]);
    }

    private function bucket(array $series, string $date): int
    {
        foreach ($series as $point) {
            if ($point['date'] === $date) {
                return $point['count'];
            }
        }

        $this->fail("No series bucket for {$date}.");
    }

    private function sumOf(array $series): int
    {
        return array_sum(array_column($series, 'count'));
    }

    /** @return list<string> */
    private function datesEndingOn(string $today, int $days): array
    {
        $dates = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $dates[] = Carbon::parse($today)->subDays($i)->toDateString();
        }

        return $dates;
    }

    public function test_guests_get_401_and_non_admins_and_suspended_admins_get_403(): void
    {
        $this->getJson('/api/admin/stats')->assertUnauthorized();

        $this->actingAsJwt(User::factory()->create())->getJson('/api/admin/stats')
            ->assertForbidden()
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'FORBIDDEN');

        $suspended = User::factory()->admin()->suspended()->create();
        $this->actingAsJwt($suspended)->getJson('/api/admin/stats')
            ->assertForbidden()
            ->assertJsonPath('code', 'ACCOUNT_SUSPENDED');

        $admin = User::factory()->admin()->create();
        $this->actingAsJwt($admin)->getJson('/api/admin/stats')
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    public function test_stats_has_the_documented_shape_with_zero_filled_30_day_buckets(): void
    {
        Carbon::setTestNow('2026-12-26 12:00:00');
        $admin = $this->admin();

        $data = $this->actingAsJwt($admin)->getJson('/api/admin/stats')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->json('data');

        $this->assertSame(['summary', 'series', 'queue', 'recent'], array_keys($data));

        $this->assertSame([
            'users_total', 'users_new_30d', 'users_active_30d',
            'produce_total', 'equipment_total', 'blog_total', 'suspended_total',
            'reports', 'reports_resolved_30d', 'contact_reveals_total', 'contact_reveals_30d',
            'jobs_pending', 'jobs_failed',
        ], array_keys($data['summary']));
        $this->assertSame(
            ['pending_ai', 'ai_reviewed', 'ai_failed', 'resolved'],
            array_keys($data['summary']['reports']),
        );
        $this->assertSame([
            'users_total' => 1,
            'users_new_30d' => 0,
            'users_active_30d' => 0,
            'produce_total' => 0,
            'equipment_total' => 0,
            'blog_total' => 0,
            'suspended_total' => 0,
            'reports' => ['pending_ai' => 0, 'ai_reviewed' => 0, 'ai_failed' => 0, 'resolved' => 0],
            'reports_resolved_30d' => 0,
            'contact_reveals_total' => 0,
            'contact_reveals_30d' => 0,
            'jobs_pending' => 0,
            'jobs_failed' => 0,
        ], $data['summary']);

        $expectedDates = $this->datesEndingOn('2026-12-26', 30);
        $this->assertCount(30, $expectedDates);
        $this->assertSame('2026-11-27', $expectedDates[0]);
        $this->assertSame('2026-12-26', $expectedDates[29]);

        $this->assertSame(
            ['users', 'produce', 'equipment', 'blog', 'reports_created', 'reports_resolved', 'contact_reveals'],
            array_keys($data['series']),
        );
        foreach ($data['series'] as $name => $series) {
            $this->assertSame(
                array_map(fn (string $date) => ['date' => $date, 'count' => 0], $expectedDates),
                $series,
                "series {$name} should be zero-filled for the 30 days ending today",
            );
        }

        $this->assertSame([
            'jobs_pending' => 0,
            'jobs_failed' => 0,
            'pending_ai' => 0,
            'ai_failed' => 0,
            'needs_attention' => 0,
            'oldest_pending_ai_at' => null,
        ], $data['queue']);

        $this->assertSame(['reports', 'users'], array_keys($data['recent']));
        $this->assertSame([], $data['recent']['reports']);
        $this->assertCount(1, $data['recent']['users']);
        $this->assertSame($admin->id, $data['recent']['users'][0]['id']);
        $this->assertSame(self::ADMIN_USER_KEYS, array_keys($data['recent']['users'][0]));
    }

    public function test_summary_series_queue_and_recent_reflect_rows_and_the_30_day_window(): void
    {
        Carbon::setTestNow('2026-12-26 12:00:00');
        $admin = $this->admin();

        // Users: before the window, at the first boundary, inside, today and after "now".
        $u0 = $this->at('2026-11-26 23:59:59', fn () => User::factory()->create());
        $u1 = $this->at('2026-11-27 00:00:00', fn () => User::factory()->create([
            'last_active_at' => Carbon::parse('2026-11-27 00:00:00'),
        ]));
        $u2 = $this->at('2026-12-05 08:00:00', fn () => User::factory()->suspended()->create([
            'last_active_at' => Carbon::parse('2026-11-26 23:59:59'),
        ]));
        $u3 = $this->at('2026-12-26 11:59:00', fn () => User::factory()->create([
            'last_active_at' => Carbon::parse('2026-12-26 09:00:00'),
        ]));
        $u4 = $this->at('2026-12-26 12:30:00', fn () => User::factory()->create());

        // Content: before the window, at boundaries, today and after "now".
        $pOld = $this->at('2026-11-20 10:00:00', fn () => $this->produceBy($u0));
        $p1 = $this->at('2026-11-27 09:00:00', fn () => $this->produceBy($u1));
        $p2 = $this->at('2026-12-26 10:00:00', fn () => $this->produceBy($u1));
        $this->at('2026-12-26 12:30:00', fn () => $this->produceBy($u4));
        $this->at('2026-12-25 23:59:59', fn () => $this->equipmentBy($u3));
        $this->at('2026-12-01 08:00:00', fn () => $this->blogBy($u2));

        // Reports: two pending_ai on the same target, both AI statuses, resolved in/out of the window.
        $this->at('2026-11-20 12:00:00', fn () => $this->makeReport([
            'reporter_id' => $u1->id, 'reported_user_id' => $u2->id,
            'reportable_type' => 'produce', 'reportable_id' => 98,
            'status' => 'resolved', 'decision' => 'no_action', 'decided_at' => '2026-11-25 13:00:00',
        ]));
        $this->at('2026-11-26 12:00:00', fn () => $this->makeReport([
            'reporter_id' => $u1->id, 'reported_user_id' => $u2->id,
            'reportable_type' => 'produce', 'reportable_id' => 99,
            'status' => 'ai_reviewed',
        ]));
        $rResolvedIn = $this->at('2026-12-01 12:00:00', fn () => $this->makeReport([
            'reporter_id' => $u1->id, 'reported_user_id' => $u2->id,
            'reportable_type' => 'message', 'reportable_id' => 1,
            'status' => 'resolved', 'decision' => 'no_action', 'decided_at' => '2026-12-15 13:00:00',
        ]));
        $rPendingOld = $this->at('2026-12-10 09:00:00', fn () => $this->makeReport([
            'reporter_id' => $u1->id, 'reported_user_id' => $u2->id,
            'reportable_type' => 'produce', 'reportable_id' => 1,
        ]));
        $rReviewed = $this->at('2026-12-11 11:00:00', fn () => $this->makeReport([
            'reporter_id' => $u1->id, 'reported_user_id' => $u2->id,
            'reportable_type' => 'equipment', 'reportable_id' => 1,
            'status' => 'ai_reviewed',
        ]));
        $rPendingNew = $this->at('2026-12-12 10:00:00', fn () => $this->makeReport([
            'reporter_id' => $u3->id, 'reported_user_id' => $u2->id,
            'reportable_type' => 'produce', 'reportable_id' => 1,
        ]));
        $rFailed = $this->at('2026-12-12 12:00:00', fn () => $this->makeReport([
            'reporter_id' => $u1->id, 'reported_user_id' => $u3->id,
            'reportable_type' => 'blog', 'reportable_id' => 1,
            'status' => 'ai_failed',
        ]));

        // Contact reveals: one before the window, two inside.
        $this->at('2026-11-26 23:59:59', fn () => $this->makeReveal($u1, $u2));
        $this->at('2026-12-01 05:00:00', fn () => $this->makeReveal($u4, $u3));
        $this->at('2026-12-26 01:00:00', fn () => $this->makeReveal($u3, $u2));

        // Queue rows: 2 pending jobs, 1 failed job.
        foreach ([1, 2] as $i) {
            DB::table('jobs')->insert([
                'queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'reserved_at' => null,
                'available_at' => now()->getTimestamp(), 'created_at' => now()->getTimestamp(),
            ]);
        }
        DB::table('failed_jobs')->insert([
            'uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => 'default',
            'payload' => '{}', 'exception' => 'boom', 'failed_at' => now(),
        ]);

        $response = $this->actingAsJwt($admin)->getJson('/api/admin/stats')->assertOk();
        $data = $response->json('data');

        $this->assertSame([
            'users_total' => 6,
            'users_new_30d' => 3,
            'users_active_30d' => 2,
            'produce_total' => 4,
            'equipment_total' => 1,
            'blog_total' => 1,
            'suspended_total' => 1,
            'reports' => ['pending_ai' => 2, 'ai_reviewed' => 2, 'ai_failed' => 1, 'resolved' => 2],
            'reports_resolved_30d' => 1,
            'contact_reveals_total' => 3,
            'contact_reveals_30d' => 2,
            'jobs_pending' => 2,
            'jobs_failed' => 1,
        ], $data['summary']);

        $series = $data['series'];
        foreach ($series as $name => $points) {
            $this->assertCount(30, $points, "series {$name} should have 30 daily buckets");
        }

        $this->assertSame(1, $this->bucket($series['users'], '2026-11-27'));
        $this->assertSame(1, $this->bucket($series['users'], '2026-12-05'));
        $this->assertSame(1, $this->bucket($series['users'], '2026-12-26'));
        $this->assertSame(3, $this->sumOf($series['users']));
        $this->assertNotContains('2026-11-26', array_column($series['users'], 'date'));
        $this->assertSame($data['summary']['users_new_30d'], $this->sumOf($series['users']));

        $this->assertSame(1, $this->bucket($series['produce'], '2026-11-27'));
        $this->assertSame(1, $this->bucket($series['produce'], '2026-12-26'));
        $this->assertSame(2, $this->sumOf($series['produce']));

        $this->assertSame(1, $this->bucket($series['equipment'], '2026-12-25'));
        $this->assertSame(1, $this->sumOf($series['equipment']));

        $this->assertSame(1, $this->bucket($series['blog'], '2026-12-01'));
        $this->assertSame(1, $this->sumOf($series['blog']));

        $this->assertSame(1, $this->bucket($series['reports_created'], '2026-12-01'));
        $this->assertSame(1, $this->bucket($series['reports_created'], '2026-12-10'));
        $this->assertSame(1, $this->bucket($series['reports_created'], '2026-12-11'));
        $this->assertSame(2, $this->bucket($series['reports_created'], '2026-12-12'));
        $this->assertSame(5, $this->sumOf($series['reports_created']));
        $this->assertNotContains('2026-11-26', array_column($series['reports_created'], 'date'));

        $this->assertSame(1, $this->bucket($series['reports_resolved'], '2026-12-15'));
        $this->assertSame(1, $this->sumOf($series['reports_resolved']));
        $this->assertSame($data['summary']['reports_resolved_30d'], $this->sumOf($series['reports_resolved']));

        $this->assertSame(1, $this->bucket($series['contact_reveals'], '2026-12-01'));
        $this->assertSame(1, $this->bucket($series['contact_reveals'], '2026-12-26'));
        $this->assertSame(2, $this->sumOf($series['contact_reveals']));
        $this->assertSame($data['summary']['contact_reveals_30d'], $this->sumOf($series['contact_reveals']));

        $this->assertSame([
            'jobs_pending' => 2,
            'jobs_failed' => 1,
            'pending_ai' => 2,
            'ai_failed' => 1,
            'needs_attention' => 3,
            'oldest_pending_ai_at' => $rPendingOld->fresh()->created_at->toIso8601String(),
        ], $data['queue']);
        $this->assertSame('2026-12-10T09:00:00+00:00', $data['queue']['oldest_pending_ai_at']);

        // Recent reports: latest 5, newest first, with related_count computed in one batch.
        $recentReports = $data['recent']['reports'];
        $this->assertCount(5, $recentReports);
        $this->assertSame(
            [$rFailed->id, $rPendingNew->id, $rReviewed->id, $rPendingOld->id, $rResolvedIn->id],
            array_column($recentReports, 'id'),
        );
        $this->assertSame(self::REPORT_SUMMARY_KEYS, array_keys($recentReports[0]));
        $this->assertSame([1, 2, 1, 2, 1], array_column($recentReports, 'related_count'));
        $this->assertSame('pending_ai', $recentReports[1]['status']);
        $this->assertSame('no_action', $recentReports[4]['decision']);
        $this->assertSame($rResolvedIn->fresh()->decided_at->toIso8601String(), $recentReports[4]['decided_at']);
        $this->assertNull($recentReports[0]['decided_at']);

        // Recent users: newest 5 by created_at (the admin from 2026-11-01 is 6th), with counts loaded.
        $recentUsers = $data['recent']['users'];
        $this->assertCount(5, $recentUsers);
        $this->assertSame([$u4->id, $u3->id, $u2->id, $u1->id, $u0->id], array_column($recentUsers, 'id'));
        $this->assertSame(self::ADMIN_USER_KEYS, array_keys($recentUsers[0]));

        $rowU0 = $recentUsers[4];
        $this->assertSame(1, $rowU0['produce_count']);

        $rowU1 = $recentUsers[3];
        $this->assertSame(2, $rowU1['produce_count']);
        $this->assertSame(0, $rowU1['equipment_count']);
        $this->assertSame(0, $rowU1['blog_count']);
        $this->assertSame(6, $rowU1['reports_filed_count']);
        $this->assertSame(0, $rowU1['reports_against_count']);
        $this->assertSame(1, $rowU1['contact_reveals_given_count']);
        $this->assertSame(0, $rowU1['contact_reveals_received_count']);

        $rowU2 = $recentUsers[2];
        $this->assertSame(1, $rowU2['blog_count']);
        $this->assertSame(0, $rowU2['reports_filed_count']);
        $this->assertSame(6, $rowU2['reports_against_count']);
        $this->assertSame(0, $rowU2['contact_reveals_given_count']);
        $this->assertSame(2, $rowU2['contact_reveals_received_count']);
        $this->assertSame('user', $rowU2['role']);
        $this->assertNotNull($rowU2['suspended_at']);

        $rowU3 = $recentUsers[1];
        $this->assertSame(1, $rowU3['equipment_count']);
        $this->assertSame(1, $rowU3['reports_filed_count']);
        $this->assertSame(1, $rowU3['reports_against_count']);
        $this->assertSame(1, $rowU3['contact_reveals_given_count']);
        $this->assertSame(1, $rowU3['contact_reveals_received_count']);

        $rowU4 = $recentUsers[0];
        $this->assertSame(1, $rowU4['produce_count']);
        $this->assertSame(1, $rowU4['contact_reveals_given_count']);
    }

    public function test_series_length_follows_the_configured_stats_days(): void
    {
        config(['admin.stats_days' => 7]);
        Carbon::setTestNow('2026-12-26 12:00:00');
        $admin = $this->admin();

        $this->at('2026-12-19 23:59:59', fn () => User::factory()->create());
        $this->at('2026-12-20 00:00:00', fn () => User::factory()->create());

        $data = $this->actingAsJwt($admin)->getJson('/api/admin/stats')->assertOk()->json('data');

        $expectedDates = $this->datesEndingOn('2026-12-26', 7);
        $this->assertSame('2026-12-20', $expectedDates[0]);
        foreach ($data['series'] as $series) {
            $this->assertSame($expectedDates, array_column($series, 'date'));
        }
        $this->assertSame(1, $data['summary']['users_new_30d']);
        $this->assertSame(1, $this->bucket($data['series']['users'], '2026-12-20'));
        $this->assertSame(1, $this->sumOf($data['series']['users']));
    }

    public function test_get_stats_writes_nothing(): void
    {
        Carbon::setTestNow('2026-12-26 12:00:00');
        $admin = $this->admin();
        // Avoid the normal online-status touch so every write would come from the stats endpoint.
        $admin->forceFill(['last_active_at' => now()])->save();

        $user = $this->at('2026-12-20 10:00:00', fn () => User::factory()->create());
        $report = $this->at('2026-12-21 10:00:00', fn () => $this->makeReport([
            'reporter_id' => $user->id, 'reported_user_id' => $admin->id,
        ]));
        $reveal = $this->at('2026-12-22 10:00:00', fn () => $this->makeReveal($user, $admin));

        $before = [
            'users' => User::count(),
            'reports' => Report::count(),
            'contact_reveals' => ContactReveal::count(),
            'admin_actions' => DB::table('admin_actions')->count(),
            'jobs' => DB::table('jobs')->count(),
            'failed_jobs' => DB::table('failed_jobs')->count(),
        ];

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAsJwt($admin->fresh())->getJson('/api/admin/stats')
            ->assertOk()
            ->assertJsonPath('data.summary.users_total', 2);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $writes = array_values(array_filter(
            array_map(fn (array $query) => ltrim($query['query']), $queries),
            fn (string $sql) => (bool) preg_match('/^(insert|update|delete|replace|create|drop|alter)\b/i', $sql),
        ));
        $this->assertSame([], $writes, 'GET /api/admin/stats must not write to the database.');

        $this->assertSame($before, [
            'users' => User::count(),
            'reports' => Report::count(),
            'contact_reveals' => ContactReveal::count(),
            'admin_actions' => DB::table('admin_actions')->count(),
            'jobs' => DB::table('jobs')->count(),
            'failed_jobs' => DB::table('failed_jobs')->count(),
        ]);
        $this->assertSame('pending_ai', $report->fresh()->status->value);
        $this->assertSame('2026-12-21 10:00:00', $report->fresh()->updated_at->toDateTimeString());
        $this->assertSame('2026-12-22 10:00:00', $reveal->fresh()->created_at->toDateTimeString());
        $this->assertSame('2026-12-20 10:00:00', $user->fresh()->updated_at->toDateTimeString());
    }

    public function test_stats_query_count_does_not_grow_with_rows(): void
    {
        Carbon::setTestNow('2026-12-26 12:00:00');
        $admin = $this->admin();
        $admin->forceFill(['last_active_at' => now()])->save();

        $countQueries = function () use ($admin): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAsJwt($admin->fresh())->getJson('/api/admin/stats')->assertOk();
            $count = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $count;
        };

        // A minimal base set (one user, content, pending report, reveal) so every optional
        // aggregate (oldest pending report, recent-list related counts) already runs.
        $first = $this->at('2026-12-20 10:00:00', function () {
            $user = User::factory()->create();
            $this->produceBy($user);
            $this->makeReport(['reporter_id' => $user->id, 'reported_user_id' => $user->id]);
            $this->makeReveal($user, $user);

            return $user;
        });

        $small = $countQueries();

        // Add many rows; the dashboard must still use the same batched aggregate queries.
        for ($i = 0; $i < 12; $i++) {
            $time = sprintf('2026-12-%02d 10:00:00', 10 + ($i % 10));
            $this->at($time, function () use ($first, $i) {
                $user = User::factory()->create();
                $this->produceBy($user);
                $this->equipmentBy($user);
                $this->blogBy($user);
                $this->makeReport([
                    'reporter_id' => $user->id, 'reported_user_id' => $user->id,
                    'reportable_type' => 'produce', 'reportable_id' => 100 + $i,
                ]);
                $this->makeReveal($user, $first);
            });
        }

        $large = $countQueries();

        $this->assertSame($small, $large, 'Query count must not grow with the number of rows.');
        $this->assertLessThanOrEqual(30, $large);
    }
}
