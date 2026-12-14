<?php

namespace Tests\Feature\Messaging;

use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\Equipment;
use App\Models\User;
use App\Models\UserKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

/**
 * BE-3.6: online status (E7) and whether a user with listings still has chat off (MQ2).
 * `can_chat` on listings is tested in tests/Feature/Listing/ListingResourceTest.php.
 */
class OnlineStatusTest extends TestCase
{
    use RefreshDatabase;

    private function lastActive(User $user): ?Carbon
    {
        $value = DB::table('users')->where('id', $user->id)->value('last_active_at');

        return $value ? Carbon::parse($value) : null;
    }

    private function conversation(User $a, User $b): Conversation
    {
        $conversation = Conversation::create([
            'buyer_id' => $a->id, 'seller_id' => $b->id, 'pair_key' => Conversation::pairKey($a->id, $b->id),
        ]);

        foreach ([$a, $b] as $user) {
            ConversationParticipant::create(['conversation_id' => $conversation->id, 'user_id' => $user->id]);
        }

        return $conversation;
    }

    public function test_a_logged_in_request_records_activity_quietly(): void
    {
        $user = User::factory()->create();
        $updatedAt = DB::table('users')->where('id', $user->id)->value('updated_at');

        $this->travel(5)->minutes();
        $this->actingAsJwt($user)->getJson('/api/messages/unread-count')->assertOk();

        $this->assertTrue($this->lastActive($user)->equalTo(now()->startOfSecond()));
        // A plain query: updated_at (and the UserObserver) untouched.
        $this->assertSame($updatedAt, DB::table('users')->where('id', $user->id)->value('updated_at'));
    }

    public function test_it_is_written_at_most_once_a_minute(): void
    {
        $user = User::factory()->create();

        $this->actingAsJwt($user)->getJson('/api/messages/unread-count')->assertOk();
        $first = $this->lastActive($user);

        $this->travel(30)->seconds();
        $this->actingAsJwt($user)->getJson('/api/messages/unread-count')->assertOk();
        $this->assertTrue($this->lastActive($user)->equalTo($first));

        $this->travel(31)->seconds();
        $this->actingAsJwt($user)->getJson('/api/messages/unread-count')->assertOk();
        $this->assertTrue($this->lastActive($user)->gt($first));
    }

    public function test_browsing_public_pages_logged_in_counts_but_guests_and_bad_tokens_do_not(): void
    {
        $user = User::factory()->create();

        $this->getJson('/api/produces')->assertOk();
        $this->withHeaders(['Authorization' => 'Bearer not-a-real-token', 'Accept' => 'application/json'])
            ->getJson('/api/produces')->assertOk();
        $this->assertNull($this->lastActive($user));

        $this->actingAsJwt($user)->getJson('/api/produces')->assertOk();
        $this->assertNotNull($this->lastActive($user));
    }

    public function test_a_token_from_before_a_password_reset_never_counts(): void
    {
        $user = User::factory()->create();
        $token = JWTAuth::fromUser($user);
        $user->forceFill(['password_changed_at' => now()->addMinute()])->save();

        $headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
        $this->withHeaders($headers)->getJson('/api/messages/unread-count')->assertUnauthorized();
        auth()->forgetGuards();
        $this->withHeaders($headers)->getJson('/api/produces')->assertOk();

        $this->assertNull($this->lastActive($user));
    }

    public function test_conversations_show_online_as_a_boolean_only(): void
    {
        $me = User::factory()->create();
        $other = User::factory()->create();
        $conversation = $this->conversation($me, $other);

        $this->actingAsJwt($other)->getJson('/api/messages/unread-count')->assertOk();

        $response = $this->actingAsJwt($me)->getJson("/api/conversations/{$conversation->id}")
            ->assertOk()
            ->assertJsonPath('data.other_user.online', true);
        $this->assertArrayNotHasKey('last_active_at', $response->json('data.other_user'));

        $this->actingAsJwt($me)->getJson('/api/conversations')
            ->assertJsonPath('data.0.other_user.online', true);

        // Past the 2-minute window (config messaging.online_window_minutes)
        $this->travel(config('messaging.online_window_minutes') + 1)->minutes();
        $this->actingAsJwt($me)->getJson("/api/conversations/{$conversation->id}")
            ->assertJsonPath('data.other_user.online', false);
    }

    public function test_keys_me_says_whether_a_user_has_listings_for_the_chat_prompt(): void
    {
        $user = User::factory()->create();

        $this->actingAsJwt($user)->getJson('/api/messaging/keys/me')
            ->assertOk()
            ->assertJsonPath('data.has_keys', false)
            ->assertJsonPath('data.has_listings', false);

        Equipment::create([
            'title' => 'Tractor', 'image_urls' => ['https://example.com/t.jpg'], 'category' => 'tractor',
            'type' => 'for rent', 'condition' => 'used', 'description' => 'Works well', 'price' => 2000,
            'location' => 'Gazipur', 'manufacturing_date' => now()->subYears(3), 'user_id' => $user->id,
        ]);

        // Chat off and a listing: the frontend shows the prompt.
        $this->actingAsJwt($user)->getJson('/api/messaging/keys/me')
            ->assertJsonPath('data.has_keys', false)
            ->assertJsonPath('data.has_listings', true);

        UserKey::create(['user_id' => $user->id, 'version' => 1, 'public_key' => 'cHVibGlj']);

        $this->actingAsJwt($user)->getJson('/api/messaging/keys/me')
            ->assertJsonPath('data.has_keys', true)
            ->assertJsonPath('data.has_listings', true);
    }
}
