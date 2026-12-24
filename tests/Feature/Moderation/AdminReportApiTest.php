<?php

namespace Tests\Feature\Moderation;

use App\Enums\MessageType;
use App\Enums\ReportDecision;
use App\Enums\ReportStatus;
use App\Jobs\ReviewReportJob;
use App\Mail\UserWarnedMail;
use App\Models\Blog;
use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\Equipment;
use App\Models\Media;
use App\Models\Message;
use App\Models\Produce;
use App\Models\Report;
use App\Models\User;
use App\Services\Moderation\AiReviewService;
use CloudinaryLabs\CloudinaryLaravel\Facades\Cloudinary;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * BE-5.6: admin report APIs and decisions (backend plan §3.10, decisions MOD3/MOD4).
 * Contracts: portable spec §8 (or `docs/notes/messaging-api.md`).
 */
class AdminReportApiTest extends TestCase
{
    use RefreshDatabase;

    private int $nid = 9000000000;

    protected function setUp(): void
    {
        parent::setUp();

        // On SQLite, an old blogs migration loses `user_id` (Postgres is fine; see BlogOwnershipTest).
        if (! Schema::hasColumn('blogs', 'user_id')) {
            Schema::table('blogs', fn (Blueprint $table) => $table->foreignId('user_id')->nullable()->constrained('users')->cascadeOnDelete());
        }
    }

    private function user(array $attributes = []): User
    {
        return User::factory()->completeProfile((string) $this->nid++)->create($attributes);
    }

    private function admin(): User
    {
        return User::factory()->admin()->create();
    }

    private function produceBy(User $seller, array $overrides = []): Produce
    {
        return Produce::create(array_merge([
            'title' => 'Fresh Rice',
            'image_urls' => ['https://cdn/a.jpg'],
            'description' => 'Good rice',
            'category' => 'grains',
            'price' => 50,
            'unit' => 'kg',
            'available_units_left' => 10,
            'location' => 'Gazipur',
            'harvest_date' => '2026-12-20',
            'user_id' => $seller->id,
        ], $overrides));
    }

    private function equipmentBy(User $seller, array $overrides = []): Equipment
    {
        return Equipment::create(array_merge([
            'title' => 'Tractor',
            'image_urls' => ['https://cdn/t.jpg'],
            'category' => 'tractor',
            'type' => 'for rent',
            'condition' => 'used',
            'description' => 'Works well',
            'price' => 2000,
            'location' => 'Gazipur',
            'manufacturing_date' => '2022-01-15',
            'user_id' => $seller->id,
        ], $overrides));
    }

    private function blogBy(User $author, array $overrides = []): Blog
    {
        return Blog::create(array_merge([
            'title' => 'Farming Tips',
            'description' => 'Use compost for healthy soil.',
            'category' => 'Farming Tips',
            'image_url' => 'https://cdn/blog.jpg',
            'public_id' => 'blogs/1',
            'user_id' => $author->id,
            'blogger_name' => $author->name,
        ], $overrides));
    }

    private function makeReport(array $overrides = []): Report
    {
        $snapshot = $overrides['snapshot'] ?? [
            'listing_kind' => 'produce',
            'title' => 'Fresh Rice',
            'description' => 'Good rice',
            'category' => 'grains',
            'price' => '50.00',
            'unit' => 'kg',
            'available_units_left' => 10,
            'location' => 'Gazipur',
            'harvest_date' => '2026-12-20',
            'image_urls' => ['https://cdn/a.jpg'],
        ];
        unset($overrides['snapshot']);

        return Report::create(array_merge([
            'reporter_id' => $this->user()->id,
            'reportable_type' => 'produce',
            'reportable_id' => 1,
            'reported_user_id' => $this->user()->id,
            'reason' => 'spam',
            'details' => 'Looks like spam',
            'snapshot' => $snapshot,
            'snapshot_hash' => hash('sha256', json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
            'status' => ReportStatus::PENDING_AI->value,
        ], $overrides));
    }

    private function sampleAiReport(array $overrides = []): array
    {
        return array_merge([
            'verdict' => 'violation',
            'categories' => ['scam_fraud'],
            'severity' => 'medium',
            'confidence' => 0.82,
            'summary' => 'The listing asks for an advance payment, which looks like a scam.',
            'recommendation' => 'remove_content',
            'evidence' => ['Send me 1000 taka first'],
        ], $overrides);
    }

    private function chatWithMessage(array $messageOverrides = []): array
    {
        $buyer = $this->user();
        $seller = $this->user();

        $conversation = Conversation::create([
            'buyer_id' => $buyer->id,
            'seller_id' => $seller->id,
            'pair_key' => Conversation::pairKey($buyer->id, $seller->id),
        ]);

        foreach ([$buyer, $seller] as $participant) {
            ConversationParticipant::create(['conversation_id' => $conversation->id, 'user_id' => $participant->id]);
        }

        $message = Message::create(array_merge([
            'conversation_id' => $conversation->id,
            'sender_id' => $buyer->id,
            'type' => MessageType::TEXT,
            'ciphertext' => 'Y2lwaGVy',
            'iv' => 'aXZpdml2aXZpdml2',
            'key_version' => 1,
        ], $messageOverrides));

        return [$buyer, $seller, $conversation, $message];
    }

    public function test_guests_and_non_admins_cannot_use_admin_report_endpoints(): void
    {
        $report = $this->makeReport();

        $requests = [
            ['GET', '/api/admin/reports', []],
            ['GET', "/api/admin/reports/{$report->id}", []],
            ['POST', "/api/admin/reports/{$report->id}/decision", ['decision' => 'no_action']],
            ['POST', "/api/admin/reports/{$report->id}/recheck", []],
        ];

        foreach ($requests as [$method, $url, $payload]) {
            $this->json($method, $url, $payload)->assertUnauthorized();
        }

        $user = $this->user();
        foreach ($requests as [$method, $url, $payload]) {
            $this->actingAsJwt($user)->json($method, $url, $payload)
                ->assertForbidden()
                ->assertJsonPath('success', false)
                ->assertJsonPath('code', 'FORBIDDEN');
        }

        $admin = $this->admin();
        $this->actingAsJwt($admin)->getJson('/api/admin/reports')->assertOk();
    }

    public function test_admins_can_list_filter_and_paginate_reports(): void
    {
        $admin = $this->admin();
        $reporter = $this->user();
        $seller = $this->user();
        $produce = $this->produceBy($seller);
        $aiReport = $this->sampleAiReport();

        $this->travel(1)->minutes();
        $r1 = $this->makeReport([
            'reporter_id' => $reporter->id,
            'reportable_type' => 'produce',
            'reportable_id' => $produce->id,
            'reported_user_id' => $seller->id,
            'status' => ReportStatus::PENDING_AI->value,
        ]);
        $this->travel(1)->minutes();
        $r2 = $this->makeReport([
            'reporter_id' => $reporter->id,
            'reportable_type' => 'produce',
            'reportable_id' => $produce->id,
            'reported_user_id' => $seller->id,
            'status' => ReportStatus::AI_REVIEWED->value,
            'ai_report' => $aiReport,
            'ai_model' => 'gemini-test',
            'ai_checked_at' => now(),
        ]);
        $this->travel(1)->minutes();
        $r3 = $this->makeReport([
            'reporter_id' => $reporter->id,
            'reportable_type' => 'blog',
            'reportable_id' => 55,
            'reported_user_id' => $seller->id,
            'status' => ReportStatus::AI_FAILED->value,
        ]);

        $response = $this->actingAsJwt($admin)->getJson('/api/admin/reports')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.id', $r3->id)
            ->assertJsonPath('data.1.id', $r2->id)
            ->assertJsonPath('data.2.id', $r1->id)
            ->assertJsonPath('pagination.current_page', 1)
            ->assertJsonPath('pagination.per_page', 20)
            ->assertJsonPath('pagination.total', 3)
            ->assertJsonPath('pagination.last_page', 1);

        $row2 = $response->json('data.1');
        $this->assertSame([
            'id', 'reportable_type', 'reportable_id', 'reported_user_id', 'reporter_id',
            'reason', 'details', 'status', 'created_at',
            'ai_verdict', 'ai_severity', 'ai_confidence', 'ai_recommendation', 'ai_summary',
            'related_count', 'decision', 'decided_at',
        ], array_keys($row2));
        $this->assertSame('violation', $row2['ai_verdict']);
        $this->assertSame('medium', $row2['ai_severity']);
        $this->assertEquals(0.82, $row2['ai_confidence']);
        $this->assertSame('remove_content', $row2['ai_recommendation']);
        $this->assertSame($aiReport['summary'], $row2['ai_summary']);
        $this->assertSame(2, $row2['related_count']);
        $this->assertNull($row2['decision']);
        $this->assertNull($row2['decided_at']);

        $row3 = $response->json('data.0');
        $this->assertNull($row3['ai_verdict']);
        $this->assertNull($row3['ai_severity']);
        $this->assertNull($row3['ai_confidence']);
        $this->assertNull($row3['ai_summary']);
        $this->assertSame(1, $row3['related_count']);

        $this->assertArrayNotHasKey('email', $response->json('data.0'));

        // Filters.
        $this->actingAsJwt($admin)->getJson('/api/admin/reports?status=ai_reviewed')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $r2->id);
        $this->actingAsJwt($admin)->getJson('/api/admin/reports?type=produce')
            ->assertOk()->assertJsonCount(2, 'data');
        $this->actingAsJwt($admin)->getJson('/api/admin/reports?verdict=violation')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $r2->id);
        $this->actingAsJwt($admin)->getJson('/api/admin/reports?type=produce&status=pending_ai')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $r1->id);
        $this->actingAsJwt($admin)->getJson('/api/admin/reports?status=ai_failed&type=blog')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $r3->id);

        // Pagination and per_page cap/validation.
        $this->actingAsJwt($admin)->getJson('/api/admin/reports?per_page=1&page=2')
            ->assertOk()
            ->assertJsonPath('data.0.id', $r2->id)
            ->assertJsonPath('pagination.current_page', 2)
            ->assertJsonPath('pagination.per_page', 1)
            ->assertJsonPath('pagination.last_page', 3);
        $this->actingAsJwt($admin)->getJson('/api/admin/reports?per_page=500')
            ->assertOk()->assertJsonPath('pagination.per_page', 50);

        $this->actingAsJwt($admin)->getJson('/api/admin/reports?status=open')
            ->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->actingAsJwt($admin)->getJson('/api/admin/reports?type=user')
            ->assertUnprocessable()->assertJsonValidationErrors('type');
        $this->actingAsJwt($admin)->getJson('/api/admin/reports?verdict=maybe')
            ->assertUnprocessable()->assertJsonValidationErrors('verdict');
        $this->actingAsJwt($admin)->getJson('/api/admin/reports?per_page=0')
            ->assertUnprocessable()->assertJsonValidationErrors('per_page');
        $this->actingAsJwt($admin)->getJson('/api/admin/reports?page=0')
            ->assertUnprocessable()->assertJsonValidationErrors('page');
    }

    public function test_admins_can_view_a_report_with_snapshot_ai_report_and_public_users(): void
    {
        $admin = $this->admin();
        $reporter = $this->user(['name' => 'Reporter', 'district' => 'Dhaka']);
        $reported = $this->user(['name' => 'Seller', 'district' => 'Gazipur']);
        $snapshot = [
            'conversation_id' => 12,
            'message_id' => 345,
            'sender_id' => $reported->id,
            'message_type' => 'text',
            'message_text' => 'Send me 1000 taka first',
            'attachment_count' => 0,
        ];
        $ai = $this->sampleAiReport();

        $report = $this->makeReport([
            'reporter_id' => $reporter->id,
            'reportable_type' => 'message',
            'reportable_id' => 345,
            'reported_user_id' => $reported->id,
            'reason' => 'scam_fraud',
            'details' => 'Asked for advance payment',
            'snapshot' => $snapshot,
            'status' => ReportStatus::AI_REVIEWED->value,
            'ai_report' => $ai,
            'ai_model' => 'gemini-test',
            'ai_checked_at' => now(),
        ]);
        $this->makeReport([
            'reporter_id' => $this->user()->id,
            'reportable_type' => 'message',
            'reportable_id' => 345,
            'reported_user_id' => $reported->id,
        ]);

        $response = $this->actingAsJwt($admin)->getJson("/api/admin/reports/{$report->id}")
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.id', $report->id)
            ->assertJsonPath('data.status', 'ai_reviewed')
            ->assertJsonPath('data.decision', null)
            ->assertJsonPath('data.decided_by', null)
            ->assertJsonPath('data.related_count', 2);

        $this->assertSame([
            'id', 'reporter_id', 'reportable_type', 'reportable_id', 'reported_user_id',
            'reason', 'details', 'status', 'created_at', 'updated_at',
            'ai_model', 'ai_checked_at', 'decision', 'decision_note', 'decided_at',
            'snapshot', 'ai_report', 'reporter', 'reported_user', 'decided_by', 'related_count',
        ], array_keys($response->json('data')));
        $this->assertSame($snapshot, $response->json('data.snapshot'));
        $this->assertSame($ai, $response->json('data.ai_report'));
        $this->assertSame('Reporter', $response->json('data.reporter.name'));
        $this->assertSame('Seller', $response->json('data.reported_user.name'));
        $this->assertSame(['id', 'name', 'avatar_url', 'district', 'member_since'], array_keys($response->json('data.reporter')));
        $this->assertSame(['id', 'name', 'avatar_url', 'district', 'member_since'], array_keys($response->json('data.reported_user')));
        $this->assertArrayNotHasKey('email', $response->json('data.reporter'));
        $this->assertArrayNotHasKey('phone', $response->json('data.reported_user'));

        $this->actingAsJwt($admin)->getJson('/api/admin/reports/999999')
            ->assertNotFound()
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'REPORT_NOT_FOUND');
    }

    public function test_no_action_closes_the_report_without_side_effects(): void
    {
        Mail::fake();
        $admin = $this->admin();
        $report = $this->makeReport(['status' => ReportStatus::AI_FAILED->value]);

        $response = $this->actingAsJwt($admin)
            ->postJson("/api/admin/reports/{$report->id}/decision", [
                'decision' => 'no_action',
                'note' => 'Not a violation.',
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'resolved')
            ->assertJsonPath('data.decision', 'no_action')
            ->assertJsonPath('data.decision_note', 'Not a violation.')
            ->assertJsonPath('data.decided_by.id', $admin->id)
            ->assertJsonPath('data.decided_by.name', $admin->name);

        $this->assertNotNull($response->json('data.decided_at'));
        $this->assertSame(['id', 'name', 'avatar_url', 'district', 'member_since'], array_keys($response->json('data.decided_by')));

        $report->refresh();
        $this->assertSame(ReportStatus::RESOLVED, $report->status);
        $this->assertSame(ReportDecision::NO_ACTION, $report->decision);
        $this->assertSame('Not a violation.', $report->decision_note);
        $this->assertSame($admin->id, $report->decided_by);
        $this->assertNotNull($report->decided_at);
        Mail::assertNothingSent();

        // Already resolved.
        $this->actingAsJwt($admin)
            ->postJson("/api/admin/reports/{$report->id}/decision", ['decision' => 'remove_content'])
            ->assertStatus(409)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'REPORT_RESOLVED')
            ->assertJsonPath('message', 'This report is already resolved.');

        $this->actingAsJwt($admin)
            ->postJson('/api/admin/reports/999999/decision', ['decision' => 'no_action'])
            ->assertNotFound()
            ->assertJsonPath('code', 'REPORT_NOT_FOUND');

        // Validation.
        $open = $this->makeReport();
        $this->actingAsJwt($admin)
            ->postJson("/api/admin/reports/{$open->id}/decision", ['decision' => 'ban_everything'])
            ->assertUnprocessable()->assertJsonValidationErrors('decision');
        $this->actingAsJwt($admin)
            ->postJson("/api/admin/reports/{$open->id}/decision", [])
            ->assertUnprocessable()->assertJsonValidationErrors('decision');
        $this->actingAsJwt($admin)
            ->postJson("/api/admin/reports/{$open->id}/decision", [
                'decision' => 'no_action',
                'note' => str_repeat('a', config('moderation.reports.decision_note_max') + 1),
            ])
            ->assertUnprocessable()->assertJsonValidationErrors('note');
    }

    public function test_remove_content_deletes_listings_and_blog(): void
    {
        Mail::fake();
        $admin = $this->admin();
        $seller = $this->user();
        $author = $this->user();
        $reporter = $this->user();

        $produce = $this->produceBy($seller);
        $equipment = $this->equipmentBy($seller);
        $blog = $this->blogBy($author, ['public_id' => 'blogs/delete-me']);
        $blogSnapshot = [
            'title' => 'Farming Tips',
            'description' => 'Use compost for healthy soil.',
            'category' => 'Farming Tips',
            'image_url' => 'https://cdn/blog.jpg',
            'blogger_name' => $author->name,
        ];

        $produceReport = $this->makeReport([
            'reporter_id' => $reporter->id,
            'reportable_type' => 'produce',
            'reportable_id' => $produce->id,
            'reported_user_id' => $seller->id,
            'status' => ReportStatus::AI_REVIEWED->value,
        ]);
        $equipmentReport = $this->makeReport([
            'reporter_id' => $reporter->id,
            'reportable_type' => 'equipment',
            'reportable_id' => $equipment->id,
            'reported_user_id' => $seller->id,
            'snapshot' => [
                'listing_kind' => 'equipment',
                'title' => 'Tractor',
                'description' => 'Works well',
                'category' => 'tractor',
                'equipment_type' => 'for rent',
                'condition' => 'used',
                'price' => '2000.00',
                'location' => 'Gazipur',
                'manufacturing_date' => '2022-01-15',
                'image_urls' => ['https://cdn/t.jpg'],
            ],
            'status' => ReportStatus::AI_REVIEWED->value,
        ]);
        $blogReport = $this->makeReport([
            'reporter_id' => $reporter->id,
            'reportable_type' => 'blog',
            'reportable_id' => $blog->id,
            'reported_user_id' => $author->id,
            'details' => 'Misleading advice',
            'snapshot' => $blogSnapshot,
            'status' => ReportStatus::AI_REVIEWED->value,
        ]);

        Cloudinary::shouldReceive('destroy')->once()->with('blogs/delete-me')->andReturnNull();

        foreach ([$produceReport, $equipmentReport, $blogReport] as $report) {
            $this->actingAsJwt($admin)
                ->postJson("/api/admin/reports/{$report->id}/decision", [
                    'decision' => 'remove_content',
                    'note' => 'Removed after review.',
                ])
                ->assertOk()
                ->assertJsonPath('data.status', 'resolved')
                ->assertJsonPath('data.decision', 'remove_content')
                ->assertJsonPath('data.decision_note', 'Removed after review.');
        }

        $this->assertModelMissing($produce);
        $this->assertModelMissing($equipment);
        $this->assertModelMissing($blog);

        $this->assertSame('Fresh Rice', $produceReport->fresh()->snapshot['title']);
        $this->assertSame('Tractor', $equipmentReport->fresh()->snapshot['title']);
        $this->assertSame($blogSnapshot, $blogReport->fresh()->snapshot);
        Mail::assertNothingSent();
    }

    public function test_remove_content_wipes_a_reported_message_for_everyone_and_broadcasts_it(): void
    {
        Mail::fake();
        Event::fake();
        $admin = $this->admin();
        [$buyer, $seller, $conversation, $message] = $this->chatWithMessage();

        $attachment = $message->attachments()->create([
            'file_url' => 'https://cdn/encrypted',
            'file_name' => 'attachment-1',
            'file_type' => 'application/octet-stream',
            'size' => 44,
            'public_id' => "messages/{$conversation->id}/1",
        ]);

        $report = $this->makeReport([
            'reporter_id' => $seller->id,
            'reportable_type' => 'message',
            'reportable_id' => $message->id,
            'reported_user_id' => $buyer->id,
            'reason' => 'scam_fraud',
            'snapshot' => [
                'conversation_id' => $conversation->id,
                'message_id' => $message->id,
                'sender_id' => $buyer->id,
                'message_type' => 'attachment',
                'message_text' => 'Send money first',
                'attachment_count' => 1,
            ],
            'status' => ReportStatus::AI_REVIEWED->value,
        ]);

        Cloudinary::shouldReceive('destroy')
            ->once()
            ->with("messages/{$conversation->id}/1", ['resource_type' => 'raw'])
            ->andReturnNull();

        $this->actingAsJwt($admin)
            ->postJson("/api/admin/reports/{$report->id}/decision", ['decision' => 'remove_content'])
            ->assertOk()
            ->assertJsonPath('data.status', 'resolved')
            ->assertJsonPath('data.decision', 'remove_content');

        $message->refresh();
        $this->assertNull($message->ciphertext);
        $this->assertNull($message->iv);
        $this->assertNull($message->key_version);
        $this->assertNull($message->metadata);
        $this->assertNull($message->listing_type);
        $this->assertNull($message->listing_id);
        $this->assertNull($message->reply_to_message_id);
        $this->assertNotNull($message->deleted_for_everyone_at);
        $this->assertModelMissing($attachment);
        Event::assertDispatched(\App\Events\MessageDeleted::class);
        $this->assertSame('Send money first', $report->fresh()->snapshot['message_text']);
        Mail::assertNothingSent();
    }

    public function test_warn_user_sends_an_email_and_records_the_decision(): void
    {
        Mail::fake();
        $admin = $this->admin();
        $reported = $this->user(['name' => 'Karim', 'email' => 'karim@example.com']);
        $report = $this->makeReport([
            'reported_user_id' => $reported->id,
            'status' => ReportStatus::AI_REVIEWED->value,
        ]);

        $this->actingAsJwt($admin)
            ->postJson("/api/admin/reports/{$report->id}/decision", [
                'decision' => 'warn_user',
                'note' => 'Keep your listings accurate.',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'resolved')
            ->assertJsonPath('data.decision', 'warn_user')
            ->assertJsonPath('data.decision_note', 'Keep your listings accurate.');

        Mail::assertSent(UserWarnedMail::class, function (UserWarnedMail $mail) use ($reported) {
            return $mail->hasTo($reported->email)
                && $mail->adminNote === 'Keep your listings accurate.';
        });
        $this->assertSame(1, Mail::sent(UserWarnedMail::class)->count());
        $this->assertSame(ReportDecision::WARN_USER, $report->fresh()->decision);
    }

    public function test_warn_decision_is_recorded_even_when_the_email_fails(): void
    {
        Log::spy();
        Mail::swap(new class {
            public function to(mixed $users): never
            {
                throw new RuntimeException('SMTP is down');
            }
        });

        $admin = $this->admin();
        $report = $this->makeReport(['status' => ReportStatus::AI_REVIEWED->value]);

        $this->actingAsJwt($admin)
            ->postJson("/api/admin/reports/{$report->id}/decision", [
                'decision' => 'warn_user',
                'note' => 'Warning note.',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'resolved')
            ->assertJsonPath('data.decision', 'warn_user');

        $this->assertSame(ReportStatus::RESOLVED, $report->fresh()->status);
        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message) => $message === 'Could not send the warning email.')
            ->once();
    }

    public function test_suspend_user_sets_suspended_at_and_cascades_to_other_open_reports_about_that_user(): void
    {
        Mail::fake();
        $admin = $this->admin();
        $seller = $this->user();
        $otherUser = $this->user();
        $reporter = $this->user();

        $origin = $this->makeReport([
            'reporter_id' => $reporter->id,
            'reportable_type' => 'produce',
            'reportable_id' => 101,
            'reported_user_id' => $seller->id,
            'status' => ReportStatus::AI_REVIEWED->value,
        ]);
        $openReviewed = $this->makeReport([
            'reporter_id' => $this->user()->id,
            'reportable_type' => 'blog',
            'reportable_id' => 202,
            'reported_user_id' => $seller->id,
            'status' => ReportStatus::AI_REVIEWED->value,
        ]);
        $openPending = $this->makeReport([
            'reporter_id' => $this->user()->id,
            'reportable_type' => 'message',
            'reportable_id' => 303,
            'reported_user_id' => $seller->id,
            'status' => ReportStatus::PENDING_AI->value,
        ]);
        $openFailed = $this->makeReport([
            'reporter_id' => $this->user()->id,
            'reportable_type' => 'equipment',
            'reportable_id' => 404,
            'reported_user_id' => $seller->id,
            'status' => ReportStatus::AI_FAILED->value,
        ]);
        $alreadyResolved = $this->makeReport([
            'reporter_id' => $this->user()->id,
            'reportable_type' => 'produce',
            'reportable_id' => 505,
            'reported_user_id' => $seller->id,
            'status' => ReportStatus::RESOLVED->value,
            'decision' => 'no_action',
            'decision_note' => 'Old decision',
            'decided_by' => $admin->id,
            'decided_at' => now()->subHour(),
        ]);
        $otherUserReport = $this->makeReport([
            'reporter_id' => $this->user()->id,
            'reportable_type' => 'produce',
            'reportable_id' => 606,
            'reported_user_id' => $otherUser->id,
            'status' => ReportStatus::PENDING_AI->value,
        ]);

        $response = $this->actingAsJwt($admin)
            ->postJson("/api/admin/reports/{$origin->id}/decision", [
                'decision' => 'suspend_user',
                'note' => 'Repeated scams.',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'resolved')
            ->assertJsonPath('data.decision', 'suspend_user')
            ->assertJsonPath('data.decision_note', 'Repeated scams.')
            ->assertJsonPath('data.decided_by.id', $admin->id);

        $origin->refresh();
        $decidedAt = $origin->decided_at;
        $this->assertNotNull($decidedAt);
        $this->assertSame($admin->id, $origin->decided_by);

        $seller->refresh();
        $this->assertNotNull($seller->suspended_at);
        $this->assertTrue($seller->suspended_at->equalTo($decidedAt));
        $this->assertTrue($seller->isSuspended());

        $cascadeNote = "Suspended due to report #{$origin->id}: Repeated scams.";
        foreach ([$openReviewed, $openPending, $openFailed] as $cascaded) {
            $cascaded->refresh();
            $this->assertSame(ReportStatus::RESOLVED, $cascaded->status);
            $this->assertSame(ReportDecision::SUSPEND_USER, $cascaded->decision);
            $this->assertSame($cascadeNote, $cascaded->decision_note);
            $this->assertSame($admin->id, $cascaded->decided_by);
            $this->assertTrue($cascaded->decided_at->equalTo($decidedAt));
        }

        $alreadyResolved->refresh();
        $this->assertSame(ReportDecision::NO_ACTION, $alreadyResolved->decision);
        $this->assertSame('Old decision', $alreadyResolved->decision_note);
        $this->assertNotSame($decidedAt->timestamp, $alreadyResolved->decided_at->timestamp);

        $otherUserReport->refresh();
        $this->assertSame(ReportStatus::PENDING_AI, $otherUserReport->status);
        $this->assertNull($otherUserReport->decision);
        $this->assertNull($otherUser->fresh()->suspended_at);

        // The suspended user cannot log in anymore.
        $this->postJson('/api/login', ['email' => $seller->email, 'password' => 'password'])
            ->assertForbidden()
            ->assertJsonPath('code', 'ACCOUNT_SUSPENDED');

        // Cascade note without an admin note has no trailing colon.
        $originNoNote = $this->makeReport([
            'reporter_id' => $this->user()->id,
            'reportable_type' => 'produce',
            'reportable_id' => 707,
            'reported_user_id' => $otherUser->id,
            'status' => ReportStatus::AI_REVIEWED->value,
        ]);
        $cascadeNoNote = $this->makeReport([
            'reporter_id' => $this->user()->id,
            'reportable_type' => 'produce',
            'reportable_id' => 808,
            'reported_user_id' => $otherUser->id,
            'status' => ReportStatus::AI_REVIEWED->value,
        ]);
        $this->actingAsJwt($admin)
            ->postJson("/api/admin/reports/{$originNoNote->id}/decision", ['decision' => 'suspend_user'])
            ->assertOk();
        $this->assertSame(
            "Suspended due to report #{$originNoNote->id}",
            $cascadeNoNote->fresh()->decision_note,
        );
        Mail::assertNothingSent();
    }

    public function test_a_decision_made_while_ai_is_pending_overrides_it_and_discards_the_stale_result(): void
    {
        Http::fake();
        $admin = $this->admin();
        $report = $this->makeReport(['status' => ReportStatus::PENDING_AI->value]);

        $this->actingAsJwt($admin)
            ->postJson("/api/admin/reports/{$report->id}/decision", ['decision' => 'no_action'])
            ->assertOk()
            ->assertJsonPath('data.status', 'resolved')
            ->assertJsonPath('data.decision', 'no_action');

        // The queued job runs later: it must not call the AI or overwrite the resolved report.
        (new ReviewReportJob($report->id))->handle(app(AiReviewService::class));

        Http::assertNothingSent();
        $report->refresh();
        $this->assertSame(ReportStatus::RESOLVED, $report->status);
        $this->assertSame(ReportDecision::NO_ACTION, $report->decision);
        $this->assertNull($report->ai_report);
        $this->assertNull($report->ai_model);
        $this->assertNull($report->ai_checked_at);
    }

    public function test_admin_can_recheck_only_failed_or_reviewed_reports(): void
    {
        Queue::fake();
        $admin = $this->admin();

        $failed = $this->makeReport(['status' => ReportStatus::AI_FAILED->value]);
        $reviewed = $this->makeReport([
            'status' => ReportStatus::AI_REVIEWED->value,
            'ai_report' => $this->sampleAiReport(),
            'ai_model' => 'old-model',
            'ai_checked_at' => now()->subHour(),
        ]);
        $pending = $this->makeReport(['status' => ReportStatus::PENDING_AI->value]);
        $resolved = $this->makeReport(['status' => ReportStatus::RESOLVED->value]);

        $this->actingAsJwt($admin)->postJson("/api/admin/reports/{$failed->id}/recheck")
            ->assertOk()
            ->assertJsonPath('data.status', 'pending_ai')
            ->assertJsonPath('data.ai_report', null);

        $this->actingAsJwt($admin)->postJson("/api/admin/reports/{$reviewed->id}/recheck")
            ->assertOk()
            ->assertJsonPath('data.status', 'pending_ai')
            ->assertJsonPath('data.ai_report', null)
            ->assertJsonPath('data.ai_model', null)
            ->assertJsonPath('data.ai_checked_at', null);

        Queue::assertPushed(ReviewReportJob::class, 2);
        Queue::assertPushed(ReviewReportJob::class, fn (ReviewReportJob $job) => $job->reportId === $failed->id);
        Queue::assertPushed(ReviewReportJob::class, fn (ReviewReportJob $job) => $job->reportId === $reviewed->id);

        $this->actingAsJwt($admin)->postJson("/api/admin/reports/{$pending->id}/recheck")
            ->assertStatus(409)
            ->assertJsonPath('code', 'REPORT_PENDING');
        $this->actingAsJwt($admin)->postJson("/api/admin/reports/{$resolved->id}/recheck")
            ->assertStatus(409)
            ->assertJsonPath('code', 'REPORT_RESOLVED');
        $this->actingAsJwt($admin)->postJson('/api/admin/reports/999999/recheck')
            ->assertNotFound()
            ->assertJsonPath('code', 'REPORT_NOT_FOUND');

        Queue::assertPushed(ReviewReportJob::class, 2);
    }
}
