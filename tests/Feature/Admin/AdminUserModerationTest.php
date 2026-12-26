<?php

namespace Tests\Feature\Admin;

use App\Enums\AdminActionType;
use App\Enums\ReportDecision;
use App\Enums\ReportStatus;
use App\Enums\UserRole;
use App\Jobs\ReviewReportJob;
use App\Models\AdminAction;
use App\Models\Produce;
use App\Models\Report;
use App\Models\User;
use App\Models\UserKey;
use App\Services\Admin\AdminUserService;
use App\Services\Moderation\AiReviewService;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use RuntimeException;
use Tests\TestCase;

/**
 * BE-9.3.2: direct admin suspend/unsuspend (backend plan §3.15, decision AD3).
 */
class AdminUserModerationTest extends TestCase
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

    private const UNAVAILABLE = [
        'success' => false,
        'error' => "You can't message this user right now.",
        'message' => "You can't message this user right now.",
        'code' => 'USER_UNAVAILABLE',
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

    private function admin(): User
    {
        return User::factory()->admin()->create([
            'name' => 'Site Admin',
            'email' => 'admin@agri.test',
        ]);
    }

    private function produceBy(User $seller): Produce
    {
        return Produce::create([
            'title' => 'Fresh Rice', 'image_urls' => ['https://cdn/a.jpg'], 'description' => 'Good rice',
            'category' => 'grains', 'price' => 50, 'unit' => 'kg', 'available_units_left' => 10,
            'location' => 'Gazipur', 'harvest_date' => '2026-12-20', 'user_id' => $seller->id,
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

    private function sellerWithChat(): User
    {
        $user = User::factory()->completeProfile('7100000500')->create([
            'show_phone_on_listings' => true,
        ]);
        UserKey::create(['user_id' => $user->id, 'version' => 1, 'public_key' => 'cHVibGlj']);

        return $user;
    }

    private function chatPayload(User $from, User $to): array
    {
        return [
            'seller_id' => $to->id,
            'keys' => [
                ['user_id' => $from->id, 'wrapped_key' => 'a2V5LWE=', 'user_key_version' => 1],
                ['user_id' => $to->id, 'wrapped_key' => 'a2V5LWI=', 'user_key_version' => 1],
            ],
            'ciphertext' => 'Y2lwaGVy',
            'iv' => 'aXZpdml2aXZpdml2',
            'key_version' => 1,
        ];
    }

    public function test_suspend_resolves_open_reports_both_ways_audits_and_returns_counts(): void
    {
        Carbon::setTestNow('2026-12-26 12:00:00');
        $admin = $this->admin();
        $seller = User::factory()->completeProfile('7100000001')->create([
            'name' => 'Rahim Uddin',
            'email' => 'rahim@example.com',
        ]);
        $other = User::factory()->create(['name' => 'Other User']);
        $reporter = User::factory()->create();
        $this->produceBy($seller);

        $openAbout = [
            $this->makeReport(['reporter_id' => $reporter->id, 'reported_user_id' => $seller->id, 'reportable_id' => 1, 'status' => 'ai_reviewed']),
            $this->makeReport(['reporter_id' => $reporter->id, 'reported_user_id' => $seller->id, 'reportable_id' => 2, 'status' => 'pending_ai']),
            $this->makeReport(['reporter_id' => $reporter->id, 'reported_user_id' => $seller->id, 'reportable_id' => 3, 'status' => 'ai_failed']),
        ];
        $resolvedAbout = $this->makeReport([
            'reporter_id' => $reporter->id, 'reported_user_id' => $seller->id, 'reportable_id' => 4,
            'status' => 'resolved', 'decision' => 'no_action', 'decision_note' => 'Old decision',
            'decided_by' => $admin->id, 'decided_at' => '2026-11-01 10:00:00',
        ]);
        $openFiled = [
            $this->makeReport(['reporter_id' => $seller->id, 'reported_user_id' => $other->id, 'reportable_id' => 5, 'status' => 'ai_reviewed']),
            $this->makeReport(['reporter_id' => $seller->id, 'reported_user_id' => $other->id, 'reportable_id' => 6, 'status' => 'pending_ai']),
            $this->makeReport(['reporter_id' => $seller->id, 'reported_user_id' => $other->id, 'reportable_id' => 7, 'status' => 'ai_failed']),
        ];
        $resolvedFiled = $this->makeReport([
            'reporter_id' => $seller->id, 'reported_user_id' => $other->id, 'reportable_id' => 8,
            'status' => 'resolved', 'decision' => 'warn_user', 'decision_note' => 'Old warning',
            'decided_by' => $admin->id, 'decided_at' => '2026-11-02 10:00:00',
        ]);
        $unrelatedOpen = $this->makeReport([
            'reporter_id' => $reporter->id, 'reported_user_id' => $other->id, 'reportable_id' => 9,
            'status' => 'pending_ai',
        ]);

        $response = $this->actingAsJwt($admin)
            ->postJson("/api/admin/users/{$seller->id}/suspend", ['reason' => 'Repeated scams.'])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.id', $seller->id)
            ->assertJsonPath('data.name', 'Rahim Uddin')
            ->assertJsonPath('data.suspended_at', '2026-12-26T12:00:00+00:00')
            ->assertJsonPath('data.role', 'user')
            ->assertJsonPath('data.produce_count', 1)
            ->assertJsonPath('cascade', ['reports_about_resolved' => 3, 'reports_filed_resolved' => 3]);

        $this->assertSame(self::ADMIN_USER_KEYS, array_keys($response->json('data')));

        $suspendedAt = $seller->fresh()->suspended_at;
        $this->assertNotNull($suspendedAt);
        $this->assertSame('2026-12-26 12:00:00', $suspendedAt->toDateTimeString());
        $this->assertTrue($seller->fresh()->isSuspended());

        foreach ($openAbout as $report) {
            $fresh = $report->fresh();
            $this->assertSame(ReportStatus::RESOLVED, $fresh->status);
            $this->assertSame(ReportDecision::SUSPEND_USER, $fresh->decision);
            $this->assertSame('Suspended manually by admin: Repeated scams.', $fresh->decision_note);
            $this->assertSame($admin->id, $fresh->decided_by);
            $this->assertSame('2026-12-26 12:00:00', $fresh->decided_at->toDateTimeString());
            $this->assertSame('2026-12-26 12:00:00', $fresh->updated_at->toDateTimeString());
        }

        foreach ($openFiled as $report) {
            $fresh = $report->fresh();
            $this->assertSame(ReportStatus::RESOLVED, $fresh->status);
            $this->assertSame(ReportDecision::NO_ACTION, $fresh->decision);
            $this->assertSame('Reporter suspended by admin: Repeated scams.', $fresh->decision_note);
            $this->assertSame($admin->id, $fresh->decided_by);
            $this->assertSame('2026-12-26 12:00:00', $fresh->decided_at->toDateTimeString());
        }

        // Already-resolved reports keep their original decision and note.
        $this->assertSame(ReportDecision::NO_ACTION, $resolvedAbout->fresh()->decision);
        $this->assertSame('Old decision', $resolvedAbout->fresh()->decision_note);
        $this->assertSame('2026-11-01 10:00:00', $resolvedAbout->fresh()->decided_at->toDateTimeString());
        $this->assertSame(ReportDecision::WARN_USER, $resolvedFiled->fresh()->decision);
        $this->assertSame('Old warning', $resolvedFiled->fresh()->decision_note);
        $this->assertSame('2026-11-02 10:00:00', $resolvedFiled->fresh()->decided_at->toDateTimeString());

        // Unrelated reports and the other user are untouched.
        $this->assertSame(ReportStatus::PENDING_AI, $unrelatedOpen->fresh()->status);
        $this->assertNull($unrelatedOpen->fresh()->decision);
        $this->assertNull($unrelatedOpen->fresh()->decided_by);
        $this->assertNull($unrelatedOpen->fresh()->decided_at);
        $this->assertNull($other->fresh()->suspended_at);

        // Audit row: action, target label, reason and cascade counts in meta.
        $this->assertSame(1, AdminAction::count());
        $audit = AdminAction::first();
        $this->assertSame($admin->id, $audit->admin_id);
        $this->assertSame(AdminActionType::USER_SUSPENDED, $audit->action);
        $this->assertSame('user', $audit->target_type);
        $this->assertSame($seller->id, $audit->target_id);
        $this->assertSame('Rahim Uddin', $audit->target_label);
        $this->assertSame('Repeated scams.', $audit->reason);
        $this->assertSame(['reports_about_resolved' => 3, 'reports_filed_resolved' => 3], $audit->meta);
        $this->assertSame('2026-12-26 12:00:00', $audit->created_at->toDateTimeString());
    }

    public function test_suspend_without_a_reason_uses_plain_notes_and_null_audit_reason(): void
    {
        $admin = $this->admin();
        $target = User::factory()->completeProfile('7100000010')->create(['name' => 'No Reason Target']);
        $other = User::factory()->create();
        $about = $this->makeReport(['reporter_id' => $other->id, 'reported_user_id' => $target->id]);
        $filed = $this->makeReport(['reporter_id' => $target->id, 'reported_user_id' => $other->id]);

        $this->actingAsJwt($admin)->postJson("/api/admin/users/{$target->id}/suspend")
            ->assertOk()
            ->assertJsonPath('cascade', ['reports_about_resolved' => 1, 'reports_filed_resolved' => 1]);

        $this->assertSame('Suspended manually by admin', $about->fresh()->decision_note);
        $this->assertSame('Reporter suspended by admin', $filed->fresh()->decision_note);
        $audit = AdminAction::query()->where('target_id', $target->id)->firstOrFail();
        $this->assertNull($audit->reason);
        $this->assertSame(['reports_about_resolved' => 1, 'reports_filed_resolved' => 1], $audit->meta);

        // A whitespace-only reason is treated as no reason (no trailing colon).
        $target2 = User::factory()->completeProfile('7100000011')->create(['name' => 'Blank Reason Target']);
        $about2 = $this->makeReport(['reporter_id' => $other->id, 'reported_user_id' => $target2->id]);

        $this->actingAsJwt($admin)->postJson("/api/admin/users/{$target2->id}/suspend", ['reason' => '   '])
            ->assertOk();
        $this->assertSame('Suspended manually by admin', $about2->fresh()->decision_note);
        $this->assertNull(AdminAction::query()->where('target_id', $target2->id)->firstOrFail()->reason);
    }

    public function test_suspend_reason_is_capped_and_an_overlong_reason_writes_nothing(): void
    {
        $admin = $this->admin();
        $target = User::factory()->completeProfile('7100000020')->create(['name' => 'Cap Target']);
        $other = User::factory()->create();
        $report = $this->makeReport([
            'reporter_id' => $other->id, 'reported_user_id' => $target->id, 'status' => 'pending_ai',
        ]);

        $this->actingAsJwt($admin)
            ->postJson("/api/admin/users/{$target->id}/suspend", ['reason' => str_repeat('a', 501)])
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonValidationErrors('reason');

        $this->assertNull($target->fresh()->suspended_at);
        $this->assertSame(ReportStatus::PENDING_AI, $report->fresh()->status);
        $this->assertNull($report->fresh()->decision);
        $this->assertSame(0, AdminAction::count());

        $max = str_repeat('b', 500);
        $this->actingAsJwt($admin)
            ->postJson("/api/admin/users/{$target->id}/suspend", ['reason' => $max])
            ->assertOk()
            ->assertJsonPath('cascade.reports_about_resolved', 1);

        $this->assertSame('Suspended manually by admin: '.$max, $report->fresh()->decision_note);
        $this->assertSame($max, AdminAction::firstOrFail()->reason);
    }

    public function test_suspend_and_unsuspend_guards(): void
    {
        Carbon::setTestNow('2026-12-26 12:00:00');
        $admin = $this->admin();
        $other = User::factory()->create();

        // Cannot suspend yourself.
        $this->actingAsJwt($admin)->postJson("/api/admin/users/{$admin->id}/suspend")
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'CANNOT_SUSPEND_SELF');
        $this->assertNull($admin->fresh()->suspended_at);

        // Unknown users are 404 for both actions.
        $this->actingAsJwt($admin)->postJson('/api/admin/users/999999/suspend')
            ->assertNotFound()
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'USER_NOT_FOUND');
        $this->actingAsJwt($admin)->postJson('/api/admin/users/999999/unsuspend')
            ->assertNotFound()
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'USER_NOT_FOUND');

        // Already suspended: 409, nothing changes, open reports stay open, no audit row.
        $already = User::factory()->completeProfile('7100000030')->create([
            'name' => 'Already Suspended',
            'suspended_at' => '2026-12-01 00:00:00',
        ]);
        $open = $this->makeReport(['reporter_id' => $other->id, 'reported_user_id' => $already->id]);

        $this->actingAsJwt($admin)
            ->postJson("/api/admin/users/{$already->id}/suspend", ['reason' => 'Again'])
            ->assertStatus(409)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'ALREADY_SUSPENDED');

        $this->assertSame('2026-12-01 00:00:00', $already->fresh()->suspended_at->toDateTimeString());
        $this->assertSame(ReportStatus::PENDING_AI, $open->fresh()->status);
        $this->assertNull($open->fresh()->decision);
        $this->assertNull($open->fresh()->decided_at);
        $this->assertSame(0, AdminAction::count());

        // Not suspended: unsuspend is refused.
        $this->actingAsJwt($admin)->postJson("/api/admin/users/{$other->id}/unsuspend")
            ->assertStatus(409)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'NOT_SUSPENDED');
        $this->assertSame(0, AdminAction::count());
    }

    public function test_unsuspend_clears_suspension_audits_and_does_not_touch_reports(): void
    {
        Carbon::setTestNow('2026-12-26 12:00:00');
        $admin = $this->admin();
        $target = User::factory()->completeProfile('7100000040')->create([
            'name' => 'Suspended User',
            'suspended_at' => '2026-12-01 00:00:00',
        ]);
        $other = User::factory()->create();
        $this->produceBy($target);

        $resolvedAbout = $this->makeReport([
            'reporter_id' => $other->id, 'reported_user_id' => $target->id,
            'status' => 'resolved', 'decision' => 'suspend_user',
            'decision_note' => 'Suspended manually by admin: Old reason',
            'decided_by' => $admin->id, 'decided_at' => '2026-12-01 00:00:00',
        ]);
        $resolvedFiled = $this->makeReport([
            'reporter_id' => $target->id, 'reported_user_id' => $other->id,
            'status' => 'resolved', 'decision' => 'no_action',
            'decision_note' => 'Reporter suspended by admin: Old reason',
            'decided_by' => $admin->id, 'decided_at' => '2026-12-01 00:00:00',
        ]);
        $stillOpen = $this->makeReport([
            'reporter_id' => $other->id, 'reported_user_id' => $target->id, 'status' => 'pending_ai',
        ]);

        $response = $this->actingAsJwt($admin)->postJson("/api/admin/users/{$target->id}/unsuspend")
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.id', $target->id)
            ->assertJsonPath('data.suspended_at', null)
            ->assertJsonPath('data.produce_count', 1)
            ->assertJsonMissingPath('cascade');

        $this->assertSame(self::ADMIN_USER_KEYS, array_keys($response->json('data')));
        $this->assertNull($target->fresh()->suspended_at);
        $this->assertFalse($target->fresh()->isSuspended());

        // Resolved reports keep their decisions; open reports are not resolved either.
        $this->assertSame(ReportStatus::RESOLVED, $resolvedAbout->fresh()->status);
        $this->assertSame(ReportDecision::SUSPEND_USER, $resolvedAbout->fresh()->decision);
        $this->assertSame('Suspended manually by admin: Old reason', $resolvedAbout->fresh()->decision_note);
        $this->assertSame('2026-12-01 00:00:00', $resolvedAbout->fresh()->decided_at->toDateTimeString());
        $this->assertSame(ReportDecision::NO_ACTION, $resolvedFiled->fresh()->decision);
        $this->assertSame('Reporter suspended by admin: Old reason', $resolvedFiled->fresh()->decision_note);
        $this->assertSame(ReportStatus::PENDING_AI, $stillOpen->fresh()->status);
        $this->assertNull($stillOpen->fresh()->decision);

        $this->assertSame(1, AdminAction::count());
        $audit = AdminAction::first();
        $this->assertSame($admin->id, $audit->admin_id);
        $this->assertSame(AdminActionType::USER_UNSUSPENDED, $audit->action);
        $this->assertSame('user', $audit->target_type);
        $this->assertSame($target->id, $audit->target_id);
        $this->assertSame('Suspended User', $audit->target_label);
        $this->assertNull($audit->reason);
        $this->assertNull($audit->meta);
        $this->assertSame('2026-12-26 12:00:00', $audit->created_at->toDateTimeString());

        // Unsuspending again is refused and adds no audit row.
        $this->actingAsJwt($admin)->postJson("/api/admin/users/{$target->id}/unsuspend")
            ->assertStatus(409)
            ->assertJsonPath('code', 'NOT_SUSPENDED');
        $this->assertSame(1, AdminAction::count());
    }

    public function test_direct_suspend_enforces_suspension_and_unsuspend_lifts_it(): void
    {
        $admin = $this->admin();
        $seller = $this->sellerWithChat();
        $buyer = User::factory()->completeProfile('7100000200')->create();
        // The buyer has chat turned on too, so the refusal below can only come from the suspension.
        UserKey::create(['user_id' => $buyer->id, 'version' => 1, 'public_key' => 'cHVibGlj']);
        $produce = $this->produceBy($seller);
        $token = JWTAuth::fromUser($seller);

        // Before suspension: listing contact, phone reveal and the existing token work.
        $this->actingAsJwt($buyer)->getJson("/api/produces/{$produce->id}")
            ->assertOk()
            ->assertJsonPath('data.contact', ['can_chat' => true, 'phone_available' => true]);
        $this->actingAsJwt($buyer)->getJson("/api/listings/produce/{$produce->id}/contact")
            ->assertOk()
            ->assertJsonPath('phone', $seller->phone);

        $this->actingAsJwt($admin)->postJson("/api/admin/users/{$seller->id}/suspend")->assertOk();
        $this->assertTrue($seller->fresh()->isSuspended());

        // The existing token (issued before the suspension) is refused with ACCOUNT_SUSPENDED.
        auth()->forgetGuards();
        $this->withHeaders(['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'])
            ->getJson('/api/profile')
            ->assertForbidden()
            ->assertJsonPath('code', 'ACCOUNT_SUSPENDED');

        // Listings stay visible but uninteractable; chats get the generic refusal.
        $this->actingAsJwt($buyer)->getJson("/api/produces/{$produce->id}")
            ->assertOk()
            ->assertJsonPath('data.contact', ['can_chat' => false, 'phone_available' => false]);
        $this->actingAsJwt($buyer)->getJson("/api/listings/produce/{$produce->id}/contact")
            ->assertNotFound()
            ->assertJsonPath('phone_available', false)
            ->assertJsonMissingPath('phone');
        $this->actingAsJwt($buyer)->postJson('/api/conversations', $this->chatPayload($buyer, $seller))
            ->assertForbidden()
            ->assertExactJson(self::UNAVAILABLE);

        // Unsuspend restores the old token, contact flags, phone reveal and chat start.
        $this->actingAsJwt($admin)->postJson("/api/admin/users/{$seller->id}/unsuspend")
            ->assertOk()
            ->assertJsonPath('data.suspended_at', null);

        auth()->forgetGuards();
        $this->withHeaders(['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'])
            ->getJson('/api/profile')
            ->assertOk()
            ->assertJsonPath('id', $seller->id);

        $this->actingAsJwt($buyer)->getJson("/api/produces/{$produce->id}")
            ->assertOk()
            ->assertJsonPath('data.contact', ['can_chat' => true, 'phone_available' => true]);
        $this->actingAsJwt($buyer)->getJson("/api/listings/produce/{$produce->id}/contact")
            ->assertOk()
            ->assertJsonPath('phone', $seller->phone);
        $this->actingAsJwt($buyer)->postJson('/api/conversations', $this->chatPayload($buyer, $seller->fresh()))
            ->assertCreated();
    }

    public function test_login_is_refused_while_directly_suspended_and_works_after_unsuspend(): void
    {
        $admin = $this->admin();
        $seller = User::factory()->completeProfile('7100000501')->create([
            'email' => 'seller@example.com',
            'password' => bcrypt('secret123'),
            'show_phone_on_listings' => true,
        ]);
        $service = app(AdminUserService::class);

        $service->suspend($seller->id, $admin, 'Repeated scams.');

        $this->postJson('/api/login', ['email' => 'seller@example.com', 'password' => 'secret123'])
            ->assertForbidden()
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'ACCOUNT_SUSPENDED')
            ->assertJsonMissingPath('token');

        $service->unsuspend($seller->id, $admin);

        $this->postJson('/api/login', ['email' => 'seller@example.com', 'password' => 'secret123'])
            ->assertOk()
            ->assertJsonPath('user.id', $seller->id)
            ->assertJsonPath('user.is_admin', false);
    }

    public function test_pending_ai_jobs_go_stale_after_suspension_and_are_discarded(): void
    {
        Http::preventStrayRequests();
        Http::fake();
        Carbon::setTestNow('2026-12-26 12:00:00');
        $admin = $this->admin();
        $target = User::factory()->completeProfile('7100000300')->create(['name' => 'Pending Target']);
        $other = User::factory()->create();

        $about = $this->makeReport([
            'reporter_id' => $other->id, 'reported_user_id' => $target->id, 'status' => 'pending_ai',
        ]);
        $filed = $this->makeReport([
            'reporter_id' => $target->id, 'reported_user_id' => $other->id, 'status' => 'pending_ai',
        ]);

        $this->actingAsJwt($admin)->postJson("/api/admin/users/{$target->id}/suspend")
            ->assertOk()
            ->assertJsonPath('cascade', ['reports_about_resolved' => 1, 'reports_filed_resolved' => 1]);

        foreach ([$about, $filed] as $report) {
            $fresh = $report->fresh();
            $this->assertSame(ReportStatus::RESOLVED, $fresh->status);
            $this->assertNull($fresh->ai_report);
            $this->assertNull($fresh->ai_checked_at);
        }

        // Already queued jobs run later: they must not call the AI, overwrite the decision or
        // mark the report ai_failed.
        (new ReviewReportJob($about->id))->handle(app(AiReviewService::class));
        (new ReviewReportJob($filed->id))->handle(app(AiReviewService::class));
        (new ReviewReportJob($about->id))->failed(new RuntimeException('late failure'));

        Http::assertNothingSent();

        $this->assertSame(ReportStatus::RESOLVED, $about->fresh()->status);
        $this->assertSame(ReportDecision::SUSPEND_USER, $about->fresh()->decision);
        $this->assertNull($about->fresh()->ai_report);
        $this->assertNull($about->fresh()->ai_model);
        $this->assertSame(ReportStatus::RESOLVED, $filed->fresh()->status);
        $this->assertSame(ReportDecision::NO_ACTION, $filed->fresh()->decision);
        $this->assertNull($filed->fresh()->ai_report);
    }

    public function test_suspend_endpoint_keeps_role_and_suspended_at_non_mass_assignable(): void
    {
        $admin = $this->admin();
        $target = User::factory()->completeProfile('7100000400')->create(['name' => 'Guard Target']);

        $this->actingAsJwt($admin)->postJson("/api/admin/users/{$target->id}/suspend", ['reason' => 'x'])->assertOk();

        $fresh = $target->fresh();
        $this->assertSame(UserRole::USER, $fresh->role);
        $this->assertNotNull($fresh->suspended_at);

        // fill() and User::create() still cannot set these columns.
        $fresh->fill(['role' => 'admin', 'suspended_at' => null]);
        $this->assertSame(UserRole::USER, $fresh->role);
        $this->assertNotNull($fresh->suspended_at);
        $fresh->save();
        $this->assertSame(UserRole::USER, $fresh->fresh()->role);
        $this->assertNotNull($fresh->fresh()->suspended_at);

        $created = User::create([
            'name' => 'New User', 'email' => 'new@example.com', 'password' => bcrypt('password'),
            'role' => 'admin', 'suspended_at' => now(),
        ]);
        $this->assertSame(UserRole::USER, $created->fresh()->role);
        $this->assertNull($created->fresh()->suspended_at);
    }
}
