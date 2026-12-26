<?php

namespace Tests\Feature\Admin;

use App\Models\ContactReveal;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * BE-9.5.2: admin contact-reveal list and summary (backend plan §3.15, decision AD5).
 * List: filters viewer_id, seller_id, type, from, to (inclusive calendar days, app timezone),
 * newest first, paginated; rows { id, viewer, seller, listing_type, listing_id, created_at }
 * with UserPublicResource users. Summary: ?days=N (default admin.stats_days) — last N calendar
 * days inclusive of today ending now, { days, total, top_viewers, top_sellers } top
 * admin.top_limit; each top row { user, count }, count desc then user id asc.
 */
class AdminContactRevealsTest extends TestCase
{
    use RefreshDatabase;

    private const PUBLIC_USER_KEYS = ['id', 'name', 'avatar_url', 'district', 'member_since'];

    private const ROW_KEYS = ['id', 'viewer', 'seller', 'listing_type', 'listing_id', 'created_at'];

    private int $nid = 7500000000;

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
        return User::factory()->admin()->create(array_merge([
            'name' => 'Site Admin',
            'email' => 'admin@agri.test',
        ], $attributes));
    }

    private function user(array $attributes = []): User
    {
        return User::factory()->completeProfile((string) $this->nid++)->create($attributes);
    }

    private function reveal(User $viewer, User $seller, string $type = 'produce', int $listingId = 1): ContactReveal
    {
        return ContactReveal::create([
            'viewer_id' => $viewer->id,
            'seller_id' => $seller->id,
            'listing_type' => $type,
            'listing_id' => $listingId,
        ]);
    }

    public function test_guests_get_401_and_non_admins_and_suspended_admins_get_403(): void
    {
        foreach (['/api/admin/contact-reveals', '/api/admin/contact-reveals/summary'] as $url) {
            $this->flushHeaders();
            $this->getJson($url)->assertUnauthorized();

            $plain = User::factory()->create();
            $this->actingAsJwt($plain)->getJson($url)
                ->assertForbidden()
                ->assertJsonPath('success', false)
                ->assertJsonPath('code', 'FORBIDDEN');
        }

        $suspendedAdmin = User::factory()->admin()->suspended()->create();
        $this->actingAsJwt($suspendedAdmin)->getJson('/api/admin/contact-reveals')
            ->assertForbidden()
            ->assertJsonPath('code', 'ACCOUNT_SUSPENDED');

        $admin = $this->admin();
        foreach (['/api/admin/contact-reveals', '/api/admin/contact-reveals/summary'] as $url) {
            $this->actingAsJwt($admin)->getJson($url)
                ->assertOk()
                ->assertJsonPath('success', true);
        }
    }

    public function test_list_returns_rows_newest_first_with_public_users_and_pagination(): void
    {
        Carbon::setTestNow('2026-12-26 12:00:00');
        $admin = $this->admin();
        $viewerA = $this->at('2026-12-01 09:00:00', fn () => $this->user(['name' => 'Viewer One', 'email' => 'viewer1@example.com']));
        $viewerB = $this->user(['name' => 'Viewer Two', 'email' => 'viewer2@example.com']);
        $sellerA = $this->at('2026-12-02 09:00:00', fn () => $this->user(['name' => 'Seller One', 'email' => 'seller1@example.com']));
        $sellerB = $this->user(['name' => 'Seller Two', 'email' => 'seller2@example.com']);

        $r1 = $this->at('2026-12-20 10:00:00', fn () => $this->reveal($viewerA, $sellerA, 'produce', 10));
        $r2 = $this->at('2026-12-22 11:00:00', fn () => $this->reveal($viewerB, $sellerB, 'equipment', 20));
        $r3 = $this->at('2026-12-24 12:00:00', fn () => $this->reveal($viewerA, $sellerB, 'produce', 30));

        $response = $this->actingAsJwt($admin)->getJson('/api/admin/contact-reveals')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('pagination', [
                'current_page' => 1,
                'per_page' => 20,
                'total' => 3,
                'last_page' => 1,
            ]);

        $rows = $response->json('data');
        $this->assertCount(3, $rows);
        $this->assertSame([$r3->id, $r2->id, $r1->id], array_column($rows, 'id'));

        $row = $rows[0];
        $this->assertSame(self::ROW_KEYS, array_keys($row));
        $this->assertSame('produce', $row['listing_type']);
        $this->assertSame(30, $row['listing_id']);
        $this->assertSame('2026-12-24T12:00:00+00:00', $row['created_at']);

        $this->assertSame(self::PUBLIC_USER_KEYS, array_keys($row['viewer']));
        $this->assertSame(self::PUBLIC_USER_KEYS, array_keys($row['seller']));
        $this->assertSame($viewerA->id, $row['viewer']['id']);
        $this->assertSame('Viewer One', $row['viewer']['name']);
        $this->assertSame('2026-12-01', $row['viewer']['member_since']);
        $this->assertSame($sellerB->id, $row['seller']['id']);
        $this->assertSame('Seller Two', $row['seller']['name']);
        $this->assertSame('equipment', $rows[1]['listing_type']);
        $this->assertSame(20, $rows[1]['listing_id']);
        $this->assertSame('2026-12-22T11:00:00+00:00', $rows[1]['created_at']);

        // Rows carry the public user shape only: no email, phone or private fields.
        $content = $response->getContent();
        foreach ([$viewerA, $viewerB, $sellerA, $sellerB] as $user) {
            $this->assertStringNotContainsString($user->email, $content);
            $this->assertStringNotContainsString($user->phone, $content);
        }
        $this->assertStringNotContainsString('"phone"', $content);
        $this->assertStringNotContainsString('"email"', $content);

        // Pagination: 2 per page, page 2 holds the oldest row; per_page is capped at 50.
        $page2 = $this->actingAsJwt($admin)->getJson('/api/admin/contact-reveals?per_page=2&page=2')->assertOk();
        $this->assertSame([$r1->id], array_column($page2->json('data'), 'id'));
        $page2->assertJsonPath('pagination', [
            'current_page' => 2,
            'per_page' => 2,
            'total' => 3,
            'last_page' => 2,
        ]);

        $this->actingAsJwt($admin)->getJson('/api/admin/contact-reveals?per_page=500')
            ->assertOk()
            ->assertJsonPath('pagination.per_page', 50);
    }

    public function test_list_filters_by_viewer_seller_type_and_inclusive_date_range(): void
    {
        $admin = $this->admin();
        $viewerA = $this->user();
        $viewerB = $this->user();
        $seller1 = $this->user();
        $seller2 = $this->user();

        $rA = $this->at('2026-12-01 10:00:00', fn () => $this->reveal($viewerA, $seller1, 'produce', 1));
        $rB = $this->at('2026-12-10 00:00:00', fn () => $this->reveal($viewerA, $seller2, 'equipment', 2));
        $rF = $this->at('2026-12-09 23:59:59', fn () => $this->reveal($viewerA, $seller1, 'produce', 6));
        $rC = $this->at('2026-12-15 12:00:00', fn () => $this->reveal($viewerB, $seller1, 'produce', 3));
        $rD = $this->at('2026-12-20 23:59:59', fn () => $this->reveal($viewerB, $seller1, 'produce', 4));
        $rE = $this->at('2026-12-21 00:00:00', fn () => $this->reveal($viewerB, $seller2, 'equipment', 5));

        $ids = fn (string $query) => array_column(
            $this->actingAsJwt($admin)->getJson('/api/admin/contact-reveals?'.$query)->assertOk()->json('data'),
            'id',
        );

        $this->assertEqualsCanonicalizing([$rA->id, $rB->id, $rF->id], $ids('viewer_id='.$viewerA->id));
        $this->assertEqualsCanonicalizing([$rA->id, $rF->id, $rC->id, $rD->id], $ids('seller_id='.$seller1->id));
        $this->assertEqualsCanonicalizing([$rB->id, $rE->id], $ids('type=equipment'));
        $this->assertEqualsCanonicalizing([$rA->id, $rF->id, $rC->id, $rD->id], $ids('type=produce'));

        // from/to are inclusive calendar days (00:00:00 .. 23:59:59, app timezone).
        $this->assertEqualsCanonicalizing([$rB->id, $rC->id, $rD->id], $ids('from=2026-12-10&to=2026-12-20'));
        $this->assertEqualsCanonicalizing([$rC->id, $rD->id, $rE->id], $ids('from=2026-12-15'));
        $this->assertEqualsCanonicalizing([$rA->id, $rF->id, $rB->id], $ids('to=2026-12-10'));
        $this->assertEqualsCanonicalizing([$rF->id], $ids('viewer_id='.$viewerA->id.'&type=produce&from=2026-12-02&to=2026-12-31'));
        $this->assertEqualsCanonicalizing([$rD->id], $ids('seller_id='.$seller1->id.'&type=produce&from=2026-12-20&to=2026-12-20'));

        $empty = $this->actingAsJwt($admin)->getJson('/api/admin/contact-reveals?viewer_id=999999')->assertOk();
        $this->assertSame([], $empty->json('data'));
        $this->assertSame(0, $empty->json('pagination.total'));

        foreach ([
            'viewer_id=abc' => 'viewer_id',
            'seller_id=0' => 'seller_id',
            'type=blog' => 'type',
            'from=not-a-date' => 'from',
            'to=nope' => 'to',
            'per_page=0' => 'per_page',
            'page=0' => 'page',
        ] as $query => $field) {
            $this->actingAsJwt($admin)->getJson('/api/admin/contact-reveals?'.$query)
                ->assertUnprocessable()
                ->assertJsonPath('success', false)
                ->assertJsonValidationErrors($field);
        }
    }

    public function test_summary_counts_and_ranks_top_viewers_and_sellers_in_the_window(): void
    {
        Carbon::setTestNow('2026-12-26 12:00:00');
        $admin = $this->admin();
        $viewers = [];
        $sellers = [];
        for ($i = 1; $i <= 6; $i++) {
            $viewers[$i] = $this->user(['name' => "Viewer {$i}", 'email' => "viewer{$i}@example.com"]);
            $sellers[$i] = $this->user(['name' => "Seller {$i}", 'email' => "seller{$i}@example.com"]);
        }

        // In the 30-day window (2026-11-27 00:00:00 .. now): viewer/seller i gets 7-i reveals.
        $schedule = [
            1 => ['2026-11-27 00:00:00', '2026-12-03 10:00:00', '2026-12-08 10:00:00', '2026-12-12 10:00:00', '2026-12-18 10:00:00', '2026-12-21 10:00:00'],
            2 => ['2026-12-05 10:00:00', '2026-12-11 10:00:00', '2026-12-19 10:00:00', '2026-12-22 10:00:00', '2026-12-24 10:00:00'],
            3 => ['2026-12-07 10:00:00', '2026-12-15 10:00:00', '2026-12-23 10:00:00', '2026-12-25 10:00:00'],
            4 => ['2026-12-10 10:00:00', '2026-12-14 10:00:00', '2026-12-20 00:00:00'],
            5 => ['2026-12-16 10:00:00', '2026-12-26 11:00:00'],
            6 => ['2026-12-17 10:00:00'],
        ];
        $listingId = 1;
        foreach ($schedule as $i => $times) {
            foreach ($times as $time) {
                $this->at($time, fn () => $this->reveal($viewers[$i], $sellers[$i], 'produce', $listingId++));
            }
        }
        // Outside the window: just before it and after "now".
        $this->at('2026-11-26 23:59:59', fn () => $this->reveal($viewers[6], $sellers[6], 'produce', 900));
        $this->at('2026-12-26 12:30:00', fn () => $this->reveal($viewers[6], $sellers[6], 'produce', 901));

        $data = $this->actingAsJwt($admin)->getJson('/api/admin/contact-reveals/summary')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->json('data');

        $this->assertSame(['days', 'total', 'top_viewers', 'top_sellers'], array_keys($data));
        $this->assertSame(30, $data['days']);
        $this->assertSame(21, $data['total']);

        $this->assertCount(5, $data['top_viewers']);
        $this->assertSame([6, 5, 4, 3, 2], array_column($data['top_viewers'], 'count'));
        $this->assertSame(
            [$viewers[1]->id, $viewers[2]->id, $viewers[3]->id, $viewers[4]->id, $viewers[5]->id],
            array_column(array_column($data['top_viewers'], 'user'), 'id'),
        );
        $this->assertCount(5, $data['top_sellers']);
        $this->assertSame([6, 5, 4, 3, 2], array_column($data['top_sellers'], 'count'));
        $this->assertSame(
            [$sellers[1]->id, $sellers[2]->id, $sellers[3]->id, $sellers[4]->id, $sellers[5]->id],
            array_column(array_column($data['top_sellers'], 'user'), 'id'),
        );

        $this->assertSame(['user', 'count'], array_keys($data['top_viewers'][0]));
        $this->assertSame(self::PUBLIC_USER_KEYS, array_keys($data['top_viewers'][0]['user']));
        $this->assertSame('Viewer 1', $data['top_viewers'][0]['user']['name']);
        $this->assertSame('Seller 1', $data['top_sellers'][0]['user']['name']);

        // Public user shape only in the summary too.
        $content = json_encode($data);
        $this->assertStringNotContainsString('viewer1@example.com', $content);
        $this->assertStringNotContainsString($viewers[1]->phone, $content);
        $this->assertStringNotContainsString('"phone"', $content);
        $this->assertStringNotContainsString('"email"', $content);

        // ?days=7 -> window 2026-12-20 00:00:00 .. now.
        $week = $this->actingAsJwt($admin)->getJson('/api/admin/contact-reveals/summary?days=7')
            ->assertOk()
            ->json('data');
        $this->assertSame(7, $week['days']);
        $this->assertSame(7, $week['total']);
        $expectedWeek = [$viewers[1]->id => 1, $viewers[2]->id => 2, $viewers[3]->id => 2, $viewers[4]->id => 1, $viewers[5]->id => 1];
        $expectedSellerWeek = [$sellers[1]->id => 1, $sellers[2]->id => 2, $sellers[3]->id => 2, $sellers[4]->id => 1, $sellers[5]->id => 1];
        $this->assertEquals($expectedWeek, $this->countsByUserId($week['top_viewers']));
        $this->assertEquals($expectedSellerWeek, $this->countsByUserId($week['top_sellers']));

        // One day (today): only the 2026-12-26 11:00 reveal falls inside.
        $today = $this->actingAsJwt($admin)->getJson('/api/admin/contact-reveals/summary?days=1')
            ->assertOk()
            ->json('data');
        $this->assertSame(1, $today['days']);
        $this->assertSame(1, $today['total']);
        $this->assertSame([$viewers[5]->id], array_column(array_column($today['top_viewers'], 'user'), 'id'));
        $this->assertSame([1], array_column($today['top_viewers'], 'count'));

        // Top limit follows admin.top_limit.
        config(['admin.top_limit' => 2]);
        $top2 = $this->actingAsJwt($admin)->getJson('/api/admin/contact-reveals/summary')
            ->assertOk()
            ->json('data');
        $this->assertCount(2, $top2['top_viewers']);
        $this->assertCount(2, $top2['top_sellers']);
        $this->assertSame([$viewers[1]->id, $viewers[2]->id], array_column(array_column($top2['top_viewers'], 'user'), 'id'));
        $this->assertSame([6, 5], array_column($top2['top_viewers'], 'count'));
    }

    public function test_summary_zero_state_days_window_and_validation(): void
    {
        Carbon::setTestNow('2026-12-26 12:00:00');
        $admin = $this->admin();
        $viewer = $this->user();
        $seller = $this->user();
        // Older than 30 days, but inside 120 days.
        $this->at('2026-11-20 10:00:00', fn () => $this->reveal($viewer, $seller, 'produce', 1));

        $data = $this->actingAsJwt($admin)->getJson('/api/admin/contact-reveals/summary')
            ->assertOk()
            ->json('data');
        $this->assertSame([
            'days' => 30,
            'total' => 0,
            'top_viewers' => [],
            'top_sellers' => [],
        ], $data);

        $wide = $this->actingAsJwt($admin)->getJson('/api/admin/contact-reveals/summary?days=120')
            ->assertOk()
            ->json('data');
        $this->assertSame(120, $wide['days']);
        $this->assertSame(1, $wide['total']);
        $this->assertSame($viewer->id, $wide['top_viewers'][0]['user']['id']);
        $this->assertSame(1, $wide['top_viewers'][0]['count']);
        $this->assertSame($seller->id, $wide['top_sellers'][0]['user']['id']);
        $this->assertSame(1, $wide['top_sellers'][0]['count']);

        foreach (['days=0', 'days=-1', 'days=abc'] as $query) {
            $this->actingAsJwt($admin)->getJson('/api/admin/contact-reveals/summary?'.$query)
                ->assertUnprocessable()
                ->assertJsonPath('success', false)
                ->assertJsonValidationErrors('days');
        }
    }

    public function test_list_query_count_does_not_grow_with_rows(): void
    {
        Carbon::setTestNow('2026-12-26 12:00:00');
        $admin = $this->admin();
        $admin->forceFill(['last_active_at' => now()])->save();

        $countQueries = function () use ($admin): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAsJwt($admin->fresh())->getJson('/api/admin/contact-reveals')->assertOk();
            $count = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $count;
        };

        $viewer = $this->user();
        $seller = $this->user();
        $this->at('2026-12-20 10:00:00', fn () => $this->reveal($viewer, $seller));
        $small = $countQueries();

        for ($i = 0; $i < 8; $i++) {
            $this->at('2026-12-21 10:00:00', fn () => $this->reveal($this->user(), $this->user(), 'equipment', $i + 1));
        }

        $large = $countQueries();

        $this->assertSame($small, $large, 'The reveal list must not run queries per row (viewer.avatar + seller.avatar eager loaded).');
        $this->assertLessThanOrEqual(10, $large);
    }

    /** @return array<int, int> user id => count */
    private function countsByUserId(array $rows): array
    {
        $counts = [];
        foreach ($rows as $row) {
            $counts[$row['user']['id']] = $row['count'];
        }

        return $counts;
    }
}
