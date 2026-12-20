<?php

namespace Tests\Feature\Messaging;

use App\Models\Conversation;
use App\Models\Media;
use App\Models\Produce;
use App\Models\User;
use App\Models\UserKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * BE-6.2 (SP1, SP3): the chat-open endpoint returns the thread's conversation folded into the
 * messages response, with the inbox-only fields left empty; GET /conversations/{id} and
 * GET /conversations/with/{userId} still return the full conversation; both participants are
 * read in one query and reused for message visibility.
 */
class ThreadConversationTest extends TestCase
{
    use RefreshDatabase;

    private int $nid = 5000000000;

    private function chatUser(array $attributes = []): User
    {
        $user = User::factory()->completeProfile((string) $this->nid++)->create($attributes);
        UserKey::create(['user_id' => $user->id, 'version' => 1, 'public_key' => 'cHVibGlj']);

        return $user;
    }

    private function content(string $ciphertext = 'Y2lwaGVy'): array
    {
        return ['ciphertext' => $ciphertext, 'iv' => 'aXZpdml2aXZpdml2', 'key_version' => 1];
    }

    private function produceBy(User $user): Produce
    {
        return Produce::create([
            'title' => 'Rice', 'image_urls' => ['https://example.com/a.jpg'], 'description' => 'Fresh',
            'category' => 'grains', 'price' => 50, 'unit' => 'kg', 'available_units_left' => 10,
            'location' => 'Gazipur', 'harvest_date' => now()->subDay(), 'user_id' => $user->id,
        ]);
    }

    /**
     * Buyer (Rahim) starts the chat with a listing card; seller (Karim, online, with an avatar)
     * answers with a plain message.
     *
     * @return array{buyer: User, seller: User, conversation: Conversation, produce: Produce, cardMessage: int, reply: int}
     */
    private function scenario(): array
    {
        $seller = $this->chatUser(['name' => 'Karim', 'last_active_at' => now()]);
        $buyer = $this->chatUser(['name' => 'Rahim']);
        $avatar = Media::create([
            'medially_type' => 'user', 'medially_id' => $seller->id,
            'file_url' => 'https://cdn/avatars/karim.jpg', 'file_name' => 'avatar', 'file_type' => 'image/jpeg',
            'size' => 120, 'public_id' => 'avatars/karim',
        ]);
        DB::table('users')->where('id', $seller->id)->update(['avatar_media_id' => $avatar->id]);
        $produce = $this->produceBy($seller);

        $started = $this->actingAsJwt($buyer)->postJson('/api/conversations', [
            'seller_id' => $seller->id,
            'keys' => [
                ['user_id' => $buyer->id, 'wrapped_key' => 'a2V5LWE=', 'user_key_version' => 1],
                ['user_id' => $seller->id, 'wrapped_key' => 'a2V5LWI=', 'user_key_version' => 1],
            ],
            'listing_type' => 'produce', 'listing_id' => $produce->id,
        ] + $this->content('Y2FyZA=='))->assertCreated();
        $conversation = Conversation::findOrFail($started->json('data.conversation.id'));
        $cardMessage = $started->json('data.message.id');

        $reply = $this->actingAsJwt($seller)
            ->postJson("/api/conversations/{$conversation->id}/messages", $this->content('cmVwbHk='))
            ->assertCreated()
            ->json('data.id');

        return compact('buyer', 'seller', 'conversation', 'produce', 'cardMessage', 'reply');
    }

    public function test_the_messages_endpoint_returns_the_thread_conversation_with_inbox_fields_left_empty(): void
    {
        ['buyer' => $buyer, 'seller' => $seller, 'conversation' => $conversation, 'cardMessage' => $cardMessage, 'reply' => $reply] = $this->scenario();

        // In the inbox this chat has everything: preview line, latest card, unread count.
        $inboxRow = collect($this->actingAsJwt($buyer)->getJson('/api/conversations')->assertOk()->json('data'))
            ->firstWhere('id', $conversation->id);
        $this->assertSame($reply, $inboxRow['last_message']['id']);
        $this->assertSame($cardMessage, $inboxRow['latest_card']['message_id']);
        $this->assertSame(1, $inboxRow['unread_count']);

        $response = $this->actingAsJwt($buyer)->getJson("/api/conversations/{$conversation->id}/messages")->assertOk();
        $thread = $response->json('conversation');

        $this->assertIsArray($thread);
        $this->assertSame($conversation->id, $thread['id']);
        $this->assertSame('buying', $thread['role']);
        $this->assertSame($seller->id, $thread['other_user']['id']);
        $this->assertSame('Karim', $thread['other_user']['name']);
        $this->assertSame('https://cdn/avatars/karim.jpg', $thread['other_user']['avatar_url']);
        $this->assertTrue($thread['other_user']['online']);
        $this->assertSame(1, $thread['key_version']);
        $this->assertSame([['version' => 1, 'wrapped_key' => 'a2V5LWE=', 'user_key_version' => 1]], $thread['keys']);
        $this->assertSame($cardMessage, $thread['last_read_message_id']);
        $this->assertSame($reply, $thread['other_last_read_message_id']);
        $this->assertNull($thread['cleared_up_to_message_id']);
        $this->assertFalse($thread['pinned']);
        $this->assertFalse($thread['muted']);
        $this->assertFalse($thread['archived']);
        $this->assertFalse($thread['deleted']);

        // The inbox-only fields stay empty on the thread object (SP3).
        $this->assertNull($thread['last_message']);
        $this->assertNull($thread['latest_card']);
        $this->assertSame(0, $thread['unread_count']);

        // Same shape as the full conversation resource; only the three inbox fields are empty.
        $this->assertSame(array_keys($inboxRow), array_keys($thread));

        // The rest of the response is the message page as before.
        $this->assertSame([$reply, $cardMessage], array_column($response->json('data'), 'id'));
        $this->assertSame(['has_more_before' => false, 'has_more_after' => false], $response->json('meta'));

        // The seller gets their own role, keys and the buyer as the other user.
        $sellerThread = $this->actingAsJwt($seller)->getJson("/api/conversations/{$conversation->id}/messages")->assertOk()->json('conversation');
        $this->assertSame('selling', $sellerThread['role']);
        $this->assertSame($buyer->id, $sellerThread['other_user']['id']);
        $this->assertSame('Rahim', $sellerThread['other_user']['name']);
        $this->assertSame('a2V5LWI=', $sellerThread['keys'][0]['wrapped_key']);
        $this->assertNull($sellerThread['last_message']);
        $this->assertNull($sellerThread['latest_card']);
        $this->assertSame(0, $sellerThread['unread_count']);
    }

    public function test_show_and_with_keep_the_full_conversation_like_the_inbox_row(): void
    {
        ['buyer' => $buyer, 'seller' => $seller, 'conversation' => $conversation, 'cardMessage' => $cardMessage, 'reply' => $reply] = $this->scenario();

        $inboxRow = collect($this->actingAsJwt($buyer)->getJson('/api/conversations')->assertOk()->json('data'))
            ->firstWhere('id', $conversation->id);

        $show = $this->actingAsJwt($buyer)->getJson("/api/conversations/{$conversation->id}")->assertOk()->json('data');
        $this->assertSame($inboxRow, $show);
        $this->assertSame($reply, $show['last_message']['id']);
        $this->assertSame($cardMessage, $show['latest_card']['message_id']);
        $this->assertSame(1, $show['unread_count']);

        $with = $this->actingAsJwt($buyer)->getJson("/api/conversations/with/{$seller->id}")->assertOk()->json('data');
        $this->assertSame($inboxRow, $with);

        $fromSeller = $this->actingAsJwt($seller)->getJson("/api/conversations/with/{$buyer->id}")->assertOk()->json('data');
        $this->assertSame('selling', $fromSeller['role']);
        $this->assertSame($cardMessage, $fromSeller['latest_card']['message_id']);
        $this->assertSame($reply, $fromSeller['last_message']['id']);
        $this->assertSame(0, $fromSeller['unread_count']);
    }

    public function test_messages_show_and_changes_read_participants_once_and_the_thread_skips_inbox_fields(): void
    {
        ['buyer' => $buyer, 'conversation' => $conversation] = $this->scenario();

        $queries = function (callable $request) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $request();
            $log = array_column(DB::getQueryLog(), 'query');
            DB::disableQueryLog();

            return $log;
        };
        $count = fn (array $sql, string $needle) => count(array_filter($sql, fn ($q) => str_contains($q, $needle)));

        $messages = $queries(fn () => $this->actingAsJwt($buyer)->getJson("/api/conversations/{$conversation->id}/messages")->assertOk());
        $this->assertSame(1, $count($messages, 'from "conversation_participants"'));
        $this->assertSame(1, $count($messages, 'from "conversations"'));
        foreach ($messages as $sql) {
            $this->assertStringNotContainsString('COUNT(*) as unread', $sql); // unread count not computed (SP3)
            $this->assertStringNotContainsString('MAX(messages.id)', $sql);    // latest card not computed (SP3)
        }

        $show = $queries(fn () => $this->actingAsJwt($buyer)->getJson("/api/conversations/{$conversation->id}")->assertOk());
        $this->assertSame(1, $count($show, 'from "conversation_participants"'));

        $changes = $queries(fn () => $this->actingAsJwt($buyer)
            ->getJson("/api/conversations/{$conversation->id}/messages/changes?since=".urlencode(now()->subMinute()->toIso8601String()))
            ->assertOk());
        $this->assertSame(1, $count($changes, 'from "conversation_participants"'));
    }
}
