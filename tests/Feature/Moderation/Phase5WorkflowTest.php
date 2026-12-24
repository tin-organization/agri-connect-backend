<?php

namespace Tests\Feature\Moderation;

use App\Enums\MessageType;
use App\Enums\ReportStatus;
use App\Jobs\ReviewReportJob;
use App\Mail\UserWarnedMail;
use App\Models\Blog;
use App\Models\Conversation;
use App\Models\Equipment;
use App\Models\Message;
use App\Models\Produce;
use App\Models\Report;
use App\Models\User;
use App\Models\UserKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * BE-5.7: routes and Phase 5 wrap-up checks (backend plan §3.10).
 * Verifies every moderation route is loaded from routes/api.php with the right middleware,
 * test drivers stay safe, and the full report -> AI -> admin and block -> report -> warn
 * flows work together with faked AI/mail only.
 */
class Phase5WorkflowTest extends TestCase
{
    use RefreshDatabase;

    private const AI_ENDPOINT = 'https://gemini.test/v1beta/openai/chat/completions';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.gemini.key' => 'test-gemini-key',
            'moderation.ai.endpoint' => self::AI_ENDPOINT,
            'moderation.ai.model' => 'gemini-test-model',
            'moderation.ai.timeout' => 5,
        ]);

        Http::preventStrayRequests();
    }

    private function fakeAiReport(array $overrides = []): void
    {
        $content = json_encode(array_merge([
            'verdict' => 'violation',
            'categories' => ['scam_fraud'],
            'severity' => 'medium',
            'confidence' => 0.82,
            'summary' => 'The listing asks for an advance payment, which looks like a scam.',
            'recommendation' => 'remove_content',
            'evidence' => ['Send me 1000 taka first'],
        ], $overrides), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        Http::fake([
            self::AI_ENDPOINT => Http::response([
                'choices' => [['message' => ['content' => $content]]],
            ], 200),
        ]);
    }

    private function produceBy(User $seller): Produce
    {
        return Produce::create([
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
        ]);
    }

    private function chatUser(): User
    {
        $user = User::factory()->completeProfile()->create();
        UserKey::create(['user_id' => $user->id, 'version' => 1, 'public_key' => 'cHVibGlj']);

        return $user;
    }

    public function test_all_moderation_routes_are_loaded_with_the_expected_middleware(): void
    {
        $expected = [
            ['GET', 'api/blocks', ['user.jwt']],
            ['GET', 'api/users/{id}/block', ['user.jwt']],
            ['POST', 'api/users/{id}/block', ['user.jwt']],
            ['DELETE', 'api/users/{id}/block', ['user.jwt']],
            ['POST', 'api/reports', ['user.jwt', 'throttle:reports']],
            ['GET', 'api/admin/reports', ['user.jwt', 'admin']],
            ['GET', 'api/admin/reports/{id}', ['user.jwt', 'admin']],
            ['POST', 'api/admin/reports/{id}/decision', ['user.jwt', 'admin']],
            ['POST', 'api/admin/reports/{id}/recheck', ['user.jwt', 'admin']],
        ];

        $routes = collect(Route::getRoutes()->getRoutes());

        foreach ($expected as [$method, $uri, $middleware]) {
            $route = $routes->first(
                fn ($route) => in_array($method, $route->methods(), true) && $route->uri() === $uri,
            );

            $this->assertNotNull($route, "Missing moderation route: {$method} {$uri}");

            $assigned = $route->gatherMiddleware();
            foreach ($middleware as $name) {
                $this->assertContains($name, $assigned, "Route {$method} {$uri} is missing middleware {$name}");
            }
        }
    }

    public function test_tests_use_safe_queue_broadcast_and_mail_drivers(): void
    {
        $this->assertSame('sync', config('queue.default'));
        $this->assertSame('log', config('broadcasting.default'));
        $this->assertSame('array', config('mail.default'));
        // Any test that runs the AI job fakes HTTP; stray requests are prevented in the AI tests.
        $this->assertSame('testing', app()->environment());
    }

    public function test_report_ai_review_and_admin_remove_content_work_end_to_end(): void
    {
        $this->fakeAiReport();
        Mail::fake();

        $seller = User::factory()->completeProfile()->create();
        $reporter = User::factory()->completeProfile()->create();
        $admin = User::factory()->admin()->create();
        $produce = $this->produceBy($seller);

        $submitted = $this->actingAsJwt($reporter)->postJson('/api/reports', [
            'reportable_type' => 'produce',
            'reportable_id' => $produce->id,
            'reason' => 'scam_fraud',
            'details' => 'Asked for advance payment',
        ])->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'pending_ai');

        $reportId = $submitted->json('data.id');
        // The sync test queue ran ReviewReportJob inline with the faked AI response.
        $this->assertSame(ReportStatus::AI_REVIEWED, Report::findOrFail($reportId)->status);
        Http::assertSentCount(1);

        $list = $this->actingAsJwt($admin)
            ->getJson('/api/admin/reports?status=ai_reviewed&type=produce&verdict=violation')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $reportId)
            ->assertJsonPath('data.0.ai_verdict', 'violation')
            ->assertJsonPath('data.0.related_count', 1);

        $this->assertNull($list->json('data.0.decision'));

        $detail = $this->actingAsJwt($admin)->getJson("/api/admin/reports/{$reportId}")
            ->assertOk()
            ->assertJsonPath('data.snapshot.title', 'Fresh Rice')
            ->assertJsonPath('data.ai_report.verdict', 'violation')
            ->assertJsonPath('data.reporter.id', $reporter->id)
            ->assertJsonPath('data.reported_user.id', $seller->id)
            ->assertJsonPath('data.decided_by', null)
            ->assertJsonPath('data.related_count', 1);

        $this->assertSame(['id', 'name', 'avatar_url', 'district', 'member_since'], array_keys($detail->json('data.reporter')));

        $this->actingAsJwt($admin)
            ->postJson("/api/admin/reports/{$reportId}/decision", [
                'decision' => 'remove_content',
                'note' => 'Removed after review.',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'resolved')
            ->assertJsonPath('data.decision', 'remove_content')
            ->assertJsonPath('data.decision_note', 'Removed after review.')
            ->assertJsonPath('data.decided_by.id', $admin->id)
            ->assertJsonPath('data.snapshot.title', 'Fresh Rice');

        $this->assertModelMissing($produce);
        $report = Report::findOrFail($reportId);
        $this->assertSame(ReportStatus::RESOLVED, $report->status);
        $this->assertSame('Fresh Rice', $report->snapshot['title']);
        Mail::assertNothingSent();
    }

    public function test_blocking_then_reporting_a_message_and_warning_the_sender_work_end_to_end(): void
    {
        $this->fakeAiReport();
        Mail::fake();

        $buyer = $this->chatUser();
        $seller = $this->chatUser();
        $admin = User::factory()->admin()->create();

        $started = $this->actingAsJwt($buyer)->postJson('/api/conversations', [
            'seller_id' => $seller->id,
            'keys' => [
                ['user_id' => $buyer->id, 'wrapped_key' => 'a2V5LWE=', 'user_key_version' => 1],
                ['user_id' => $seller->id, 'wrapped_key' => 'a2V5LWI=', 'user_key_version' => 1],
            ],
            'ciphertext' => 'Y2lwaGVy',
            'iv' => 'aXZpdml2aXZpdml2',
            'key_version' => 1,
        ])->assertCreated();

        $conversationId = $started->json('data.conversation.id');
        $firstMessageId = $started->json('data.message.id');
        $messagePayload = ['ciphertext' => 'bXNn', 'iv' => 'aXZpdml2aXZpdml2', 'key_version' => 1];

        // Block the seller: sending stops, the block appears in my list, unblocking restores sending.
        $this->actingAsJwt($buyer)->postJson("/api/users/{$seller->id}/block")->assertOk();
        $this->actingAsJwt($buyer)->getJson('/api/blocks')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $seller->id);

        $this->actingAsJwt($buyer)->postJson("/api/conversations/{$conversationId}/messages", $messagePayload)
            ->assertForbidden()
            ->assertJsonPath('code', 'USER_UNAVAILABLE');

        $this->actingAsJwt($buyer)->deleteJson("/api/users/{$seller->id}/block")->assertOk();
        $this->actingAsJwt($buyer)->postJson("/api/conversations/{$conversationId}/messages", $messagePayload)
            ->assertCreated();

        // The seller reports the buyer's first message with the decrypted text from the browser.
        $reportId = $this->actingAsJwt($seller)->postJson('/api/reports', [
            'reportable_type' => 'message',
            'reportable_id' => $firstMessageId,
            'reason' => 'scam_fraud',
            'message_text' => 'Send me 1000 taka first',
        ])->assertCreated()
            ->assertJsonPath('data.status', 'pending_ai')
            ->json('data.id');

        $this->assertSame(ReportStatus::AI_REVIEWED, Report::findOrFail($reportId)->status);
        $this->assertSame('Send me 1000 taka first', Report::findOrFail($reportId)->snapshot['message_text']);

        $this->actingAsJwt($admin)
            ->postJson("/api/admin/reports/{$reportId}/decision", [
                'decision' => 'warn_user',
                'note' => 'Please follow the community rules.',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'resolved')
            ->assertJsonPath('data.decision', 'warn_user');

        Mail::assertSent(UserWarnedMail::class, function (UserWarnedMail $mail) use ($buyer) {
            return $mail->hasTo($buyer->email)
                && $mail->adminNote === 'Please follow the community rules.';
        });
        Http::assertSentCount(1);
    }
}
