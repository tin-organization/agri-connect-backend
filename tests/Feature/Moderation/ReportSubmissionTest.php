<?php

namespace Tests\Feature\Moderation;

use App\Enums\MessageType;
use App\Enums\ReportReason;
use App\Enums\ReportStatus;
use App\Jobs\ReviewReportJob;
use App\Models\Blog;
use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\Equipment;
use App\Models\Message;
use App\Models\Produce;
use App\Models\Report;
use App\Models\User;
use App\Models\UserKey;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * BE-5.4: reports table and submission API (backend plan §3.10, decisions MOD1/MOD2).
 * AI calls/job internals are BE-5.5; here the job is faked.
 */
class ReportSubmissionTest extends TestCase
{
    use RefreshDatabase;

    private int $nid = 7000000000;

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

    private function produceBy(User $seller, array $overrides = []): Produce
    {
        return Produce::create(array_merge([
            'title' => 'Fresh Rice',
            'image_urls' => ['https://cdn/a.jpg', 'https://cdn/b.jpg'],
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

    private function payload(string $type, int $id, array $overrides = []): array
    {
        return array_merge([
            'reportable_type' => $type,
            'reportable_id' => $id,
            'reason' => 'spam',
        ], $overrides);
    }

    private function chatUser(array $attributes = []): User
    {
        $user = User::factory()->completeProfile((string) $this->nid++)->create($attributes);
        UserKey::create(['user_id' => $user->id, 'version' => 1, 'public_key' => 'cHVibGlj']);

        return $user;
    }

    private function startChat(User $from, User $to): Conversation
    {
        $id = $this->actingAsJwt($from)->postJson('/api/conversations', [
            'seller_id' => $to->id,
            'keys' => [
                ['user_id' => $from->id, 'wrapped_key' => 'a2V5LWE=', 'user_key_version' => 1],
                ['user_id' => $to->id, 'wrapped_key' => 'a2V5LWI=', 'user_key_version' => 1],
            ],
            'ciphertext' => 'Y2lwaGVy',
            'iv' => 'aXZpdml2aXZpdml2',
            'key_version' => 1,
        ])->assertCreated()->json('data.conversation.id');

        return Conversation::findOrFail($id);
    }

    private function rawMessage(Conversation $conversation, User $sender, MessageType $type = MessageType::TEXT): Message
    {
        return Message::create([
            'conversation_id' => $conversation->id,
            'sender_id' => $sender->id,
            'type' => $type,
            'ciphertext' => $type === MessageType::SYSTEM ? null : 'bXNn',
            'iv' => $type === MessageType::SYSTEM ? null : 'aXZpdml2aXZpdml2',
            'key_version' => $type === MessageType::SYSTEM ? null : 1,
            'body' => $type === MessageType::SYSTEM ? 'Security key changed' : null,
        ]);
    }

    public function test_guests_cannot_submit_reports(): void
    {
        $this->postJson('/api/reports', $this->payload('blog', 1))->assertUnauthorized();
    }

    public function test_listings_and_blog_posts_are_reported_with_a_server_snapshot(): void
    {
        Queue::fake();

        $seller = $this->user(['name' => 'Seller']);
        $author = $this->user(['name' => 'Author']);
        $reporter = $this->user();

        $produce = $this->produceBy($seller);
        $equipment = $this->equipmentBy($seller);
        $blog = $this->blogBy($author);

        $cases = [
            [
                'type' => 'produce', 'id' => $produce->id, 'owner' => $seller->id,
                'snapshot' => [
                    'listing_kind' => 'produce',
                    'title' => 'Fresh Rice',
                    'description' => 'Good rice',
                    'category' => 'grains',
                    'price' => '50.00',
                    'unit' => 'kg',
                    'available_units_left' => 10,
                    'location' => 'Gazipur',
                    'harvest_date' => '2026-12-20',
                    'image_urls' => ['https://cdn/a.jpg', 'https://cdn/b.jpg'],
                ],
            ],
            [
                'type' => 'equipment', 'id' => $equipment->id, 'owner' => $seller->id,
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
            ],
            [
                'type' => 'blog', 'id' => $blog->id, 'owner' => $author->id,
                'snapshot' => [
                    'title' => 'Farming Tips',
                    'description' => 'Use compost for healthy soil.',
                    'category' => 'Farming Tips',
                    'image_url' => 'https://cdn/blog.jpg',
                    'blogger_name' => 'Author',
                ],
            ],
        ];

        foreach ($cases as $case) {
            $response = $this->actingAsJwt($reporter)
                ->postJson('/api/reports', $this->payload($case['type'], $case['id'], ['details' => 'Reported text']))
                ->assertCreated()
                ->assertJsonPath('success', true)
                ->assertJsonPath('data.status', 'pending_ai');

            $this->assertSame(['id', 'status'], array_keys($response->json('data')));

            $report = Report::findOrFail($response->json('data.id'));
            $this->assertSame($reporter->id, $report->reporter_id);
            $this->assertSame($case['type'], $report->reportable_type);
            $this->assertSame($case['id'], $report->reportable_id);
            $this->assertSame($case['owner'], $report->reported_user_id);
            $this->assertSame(ReportReason::SPAM, $report->reason);
            $this->assertSame('Reported text', $report->details);
            $this->assertSame(ReportStatus::PENDING_AI, $report->status);
            $this->assertNull($report->ai_report);
            $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $report->snapshot_hash);
            $this->assertSame($case['snapshot'], $report->snapshot);

            Queue::assertPushed(ReviewReportJob::class, fn (ReviewReportJob $job) => $job->reportId === $report->id);
        }

        Queue::assertPushed(ReviewReportJob::class, 3);
    }

    public function test_the_snapshot_survives_editing_and_deleting_the_target(): void
    {
        Queue::fake();

        $seller = $this->user();
        $author = $this->user();
        $reporter = $this->user();
        $produce = $this->produceBy($seller, ['title' => 'Original title']);
        $blog = $this->blogBy($author, ['title' => 'Original blog']);

        $produceReportId = $this->actingAsJwt($reporter)
            ->postJson('/api/reports', $this->payload('produce', $produce->id))
            ->assertCreated()->json('data.id');
        $blogReportId = $this->actingAsJwt($reporter)
            ->postJson('/api/reports', $this->payload('blog', $blog->id))
            ->assertCreated()->json('data.id');

        $produceReport = Report::findOrFail($produceReportId);
        $blogReport = Report::findOrFail($blogReportId);
        $produceSnapshot = $produceReport->snapshot;
        $blogSnapshot = $blogReport->snapshot;

        $produce->update(['title' => 'Edited title', 'description' => 'Edited description']);
        $blog->update(['title' => 'Edited blog', 'description' => 'Edited blog body']);
        $this->assertSame($produceSnapshot, $produceReport->fresh()->snapshot);
        $this->assertSame($blogSnapshot, $blogReport->fresh()->snapshot);

        $produceId = $produce->id;
        $blogId = $blog->id;
        $produce->delete();
        $blog->delete();

        $produceReport->refresh();
        $blogReport->refresh();
        $this->assertSame($produceId, $produceReport->reportable_id);
        $this->assertSame($blogId, $blogReport->reportable_id);
        $this->assertSame($produceSnapshot, $produceReport->snapshot);
        $this->assertSame($blogSnapshot, $blogReport->snapshot);
        $this->assertNull($produceReport->reportable);
        $this->assertNull($blogReport->reportable);
    }

    public function test_a_message_is_reported_with_the_decrypted_text_from_the_browser(): void
    {
        Queue::fake();

        $buyer = $this->chatUser();
        $seller = $this->chatUser();
        $conversation = $this->startChat($buyer, $seller);
        $message = Message::where('conversation_id', $conversation->id)->firstOrFail();

        $response = $this->actingAsJwt($seller)->postJson('/api/reports', [
            'reportable_type' => 'message',
            'reportable_id' => $message->id,
            'reason' => 'scam_fraud',
            'details' => 'Asked for advance payment',
            'message_text' => 'Send me 1000 taka first',
        ])->assertCreated()
            ->assertJsonPath('data.status', 'pending_ai');

        $report = Report::findOrFail($response->json('data.id'));
        $this->assertSame($seller->id, $report->reporter_id);
        $this->assertSame('message', $report->reportable_type);
        $this->assertSame($message->id, $report->reportable_id);
        $this->assertSame($buyer->id, $report->reported_user_id);
        $this->assertSame(ReportReason::SCAM_FRAUD, $report->reason);
        $this->assertSame('Asked for advance payment', $report->details);
        $this->assertSame([
            'conversation_id' => $conversation->id,
            'message_id' => $message->id,
            'sender_id' => $buyer->id,
            'message_type' => 'text',
            'message_text' => 'Send me 1000 taka first',
            'attachment_count' => 0,
        ], $report->snapshot);

        // The message itself stays encrypted and untouched.
        $this->assertSame('Y2lwaGVy', $message->fresh()->ciphertext);

        // The snapshot keeps the text if the message is later wiped for everyone.
        $message->forceFill([
            'ciphertext' => null, 'iv' => null, 'key_version' => null, 'deleted_for_everyone_at' => now(),
        ])->save();
        $this->assertSame('Send me 1000 taka first', $report->fresh()->snapshot['message_text']);

        Queue::assertPushed(ReviewReportJob::class, 1);
    }

    public function test_attachment_only_messages_can_be_reported_without_text(): void
    {
        Queue::fake();

        $buyer = $this->chatUser();
        $seller = $this->chatUser();
        $conversation = $this->startChat($buyer, $seller);
        $message = $this->rawMessage($conversation, $buyer, MessageType::ATTACHMENT);
        $message->attachments()->create([
            'file_url' => 'https://cdn/encrypted-attachment',
            'file_name' => 'attachment-1',
            'file_type' => 'application/octet-stream',
            'size' => 42,
            'public_id' => 'messages/1/1',
        ]);

        $response = $this->actingAsJwt($seller)->postJson('/api/reports', $this->payload('message', $message->id, [
            'reason' => 'inappropriate_content',
        ]))->assertCreated();

        $report = Report::findOrFail($response->json('data.id'));
        $this->assertSame('attachment', $report->snapshot['message_type']);
        $this->assertSame('', $report->snapshot['message_text']);
        $this->assertSame(1, $report->snapshot['attachment_count']);
    }

    public function test_message_reports_require_a_visible_message_of_a_participant(): void
    {
        Queue::fake();

        $buyer = $this->chatUser();
        $seller = $this->chatUser();
        $third = $this->user();
        $conversation = $this->startChat($buyer, $seller);
        $first = Message::where('conversation_id', $conversation->id)->firstOrFail();
        $payload = fn (int $messageId) => $this->payload('message', $messageId, ['message_text' => 'Reported text']);

        // Unknown message.
        $this->actingAsJwt($seller)->postJson('/api/reports', $payload(999999))
            ->assertNotFound()->assertJsonPath('code', 'TARGET_NOT_FOUND');

        // Not a participant.
        $this->actingAsJwt($third)->postJson('/api/reports', $payload($first->id))
            ->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');

        // Reporting your own message is not allowed.
        $this->actingAsJwt($buyer)->postJson('/api/reports', $payload($first->id))
            ->assertStatus(422)->assertJsonPath('code', 'CANNOT_REPORT_OWN');

        // Hidden by "delete for me".
        $hidden = $this->rawMessage($conversation, $buyer);
        $hidden->hiddenFor()->attach($seller->id, ['created_at' => now()]);
        $this->actingAsJwt($seller)->postJson('/api/reports', $payload($hidden->id))
            ->assertStatus(422)->assertJsonPath('code', 'NOT_REPORTABLE');

        // Before my cleared point ("delete chat").
        $cleared = $this->rawMessage($conversation, $buyer);
        ConversationParticipant::where('conversation_id', $conversation->id)
            ->where('user_id', $seller->id)
            ->update(['cleared_up_to_message_id' => $cleared->id]);
        $this->actingAsJwt($seller)->postJson('/api/reports', $payload($cleared->id))
            ->assertStatus(422)->assertJsonPath('code', 'NOT_REPORTABLE');

        // System messages.
        $system = Message::create([
            'conversation_id' => $conversation->id, 'sender_id' => null, 'type' => MessageType::SYSTEM,
            'body' => 'Security key changed', 'metadata' => ['event' => 'key_changed'],
        ]);
        $this->actingAsJwt($seller)->postJson('/api/reports', $payload($system->id))
            ->assertStatus(422)->assertJsonPath('code', 'NOT_REPORTABLE');

        // Deleted for everyone.
        $deleted = $this->rawMessage($conversation, $buyer);
        $deleted->forceFill(['ciphertext' => null, 'iv' => null, 'key_version' => null, 'deleted_for_everyone_at' => now()])->save();
        $this->actingAsJwt($seller)->postJson('/api/reports', $payload($deleted->id))
            ->assertStatus(422)->assertJsonPath('code', 'NOT_REPORTABLE');

        $this->assertSame(0, Report::count());
    }

    public function test_a_reporter_cannot_duplicate_an_open_report_but_can_report_again_once_resolved(): void
    {
        Queue::fake();

        $seller = $this->user();
        $reporter = $this->user();
        $other = $this->user();
        $produce = $this->produceBy($seller);

        $first = $this->actingAsJwt($reporter)
            ->postJson('/api/reports', $this->payload('produce', $produce->id))
            ->assertCreated();

        $this->actingAsJwt($reporter)
            ->postJson('/api/reports', $this->payload('produce', $produce->id))
            ->assertStatus(409)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'ALREADY_REPORTED');
        $this->assertSame(1, Report::count());

        // Another user can still report the same content.
        $this->actingAsJwt($other)
            ->postJson('/api/reports', $this->payload('produce', $produce->id))
            ->assertCreated();
        $this->assertSame(2, Report::count());

        // Once resolved, the same reporter may report it again.
        Report::findOrFail($first->json('data.id'))->forceFill(['status' => ReportStatus::RESOLVED])->save();
        $this->actingAsJwt($reporter)
            ->postJson('/api/reports', $this->payload('produce', $produce->id))
            ->assertCreated();
        $this->assertSame(3, Report::count());
        Queue::assertPushed(ReviewReportJob::class, 3);
    }

    public function test_users_cannot_report_their_own_content(): void
    {
        Queue::fake();

        $owner = $this->user();
        $produce = $this->produceBy($owner);
        $equipment = $this->equipmentBy($owner);
        $blog = $this->blogBy($owner);

        foreach ([['produce', $produce->id], ['equipment', $equipment->id], ['blog', $blog->id]] as [$type, $id]) {
            $this->actingAsJwt($owner)->postJson('/api/reports', $this->payload($type, $id))
                ->assertStatus(422)
                ->assertJsonPath('success', false)
                ->assertJsonPath('code', 'CANNOT_REPORT_OWN');
        }

        $this->assertSame(0, Report::count());
        Queue::assertNothingPushed();
    }

    public function test_unknown_targets_are_404(): void
    {
        Queue::fake();
        $reporter = $this->user();

        foreach ([['produce', []], ['equipment', []], ['blog', []], ['message', ['message_text' => 'x']]] as [$type, $extra]) {
            $this->actingAsJwt($reporter)
                ->postJson('/api/reports', $this->payload($type, 999999, $extra))
                ->assertNotFound()
                ->assertJsonPath('success', false)
                ->assertJsonPath('code', 'TARGET_NOT_FOUND');
        }

        $this->assertSame(0, Report::count());
    }

    public function test_a_report_reuses_an_existing_successful_ai_report_for_the_same_content(): void
    {
        Queue::fake();

        $seller = $this->user();
        $firstReporter = $this->user();
        $secondReporter = $this->user();
        $thirdReporter = $this->user();
        $produce = $this->produceBy($seller);

        $first = $this->actingAsJwt($firstReporter)
            ->postJson('/api/reports', $this->payload('produce', $produce->id))
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending_ai');
        $firstReport = Report::findOrFail($first->json('data.id'));

        $aiReport = [
            'verdict' => 'no_violation',
            'categories' => [],
            'severity' => 'low',
            'confidence' => 0.9,
            'summary' => 'Looks like a normal listing.',
            'recommendation' => 'no_action',
            'evidence' => [],
        ];
        $firstReport->forceFill([
            'status' => ReportStatus::AI_REVIEWED,
            'ai_report' => $aiReport,
            'ai_model' => 'gemini-test',
            'ai_checked_at' => now(),
        ])->save();

        $second = $this->actingAsJwt($secondReporter)
            ->postJson('/api/reports', $this->payload('produce', $produce->id))
            ->assertCreated()
            ->assertJsonPath('data.status', 'ai_reviewed');
        $secondReport = Report::findOrFail($second->json('data.id'));

        $this->assertSame($aiReport, $secondReport->ai_report);
        $this->assertSame('gemini-test', $secondReport->ai_model);
        $this->assertNotNull($secondReport->ai_checked_at);
        $this->assertSame($firstReport->snapshot_hash, $secondReport->snapshot_hash);

        // The reused report did not need another AI job.
        Queue::assertPushed(ReviewReportJob::class, 1);

        // Edited content has a new hash and gets a fresh check.
        $produce->update(['title' => 'Changed title']);
        $third = $this->actingAsJwt($thirdReporter)
            ->postJson('/api/reports', $this->payload('produce', $produce->id))
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending_ai');

        $this->assertNotSame($firstReport->snapshot_hash, Report::findOrFail($third->json('data.id'))->snapshot_hash);
        Queue::assertPushed(ReviewReportJob::class, 2);
    }

    public function test_reporting_is_rate_limited_per_user(): void
    {
        Queue::fake();
        config(['moderation.reports.per_hour' => 2]);

        $seller = $this->user();
        $first = $this->user();
        $second = $this->user();
        $p1 = $this->produceBy($seller);
        $p2 = $this->produceBy($seller);
        $p3 = $this->produceBy($seller);

        $this->actingAsJwt($first)->postJson('/api/reports', $this->payload('produce', $p1->id))->assertCreated();
        $this->actingAsJwt($first)->postJson('/api/reports', $this->payload('produce', $p2->id))->assertCreated();
        $this->actingAsJwt($first)->postJson('/api/reports', $this->payload('produce', $p3->id))
            ->assertStatus(429)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error', 'You are reporting too often. Please try again later.');

        $this->assertSame(2, Report::count());

        // Another user has their own allowance.
        $this->actingAsJwt($second)->postJson('/api/reports', $this->payload('produce', $p3->id))->assertCreated();
        $this->assertSame(3, Report::count());
    }

    public function test_report_submission_validates_its_fields(): void
    {
        Queue::fake();
        $reporter = $this->user();
        $produce = $this->produceBy($this->user());

        $this->actingAsJwt($reporter)->postJson('/api/reports', ['reportable_type' => 'produce', 'reason' => 'spam'])
            ->assertUnprocessable()->assertJsonValidationErrors('reportable_id');
        $this->actingAsJwt($reporter)->postJson('/api/reports', $this->payload('user', $produce->id))
            ->assertUnprocessable()->assertJsonValidationErrors('reportable_type');
        $this->actingAsJwt($reporter)->postJson('/api/reports', $this->payload('produce', $produce->id, ['reason' => 'because']))
            ->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->actingAsJwt($reporter)->postJson('/api/reports', $this->payload('produce', $produce->id, [
            'details' => str_repeat('a', config('moderation.reports.details_max') + 1),
        ]))->assertUnprocessable()->assertJsonValidationErrors('details');
        $this->actingAsJwt($reporter)->postJson('/api/reports', $this->payload('produce', $produce->id, [
            'message_text' => str_repeat('a', config('moderation.reports.message_text_max') + 1),
        ]))->assertUnprocessable()->assertJsonValidationErrors('message_text');

        $this->assertSame(0, Report::count());
        Queue::assertNothingPushed();
    }
}
