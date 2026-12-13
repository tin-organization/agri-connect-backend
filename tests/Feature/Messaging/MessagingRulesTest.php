<?php

namespace Tests\Feature\Messaging;

use App\Models\Conversation;
use App\Models\Message;
use App\Models\Produce;
use App\Models\User;
use App\Models\UserKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * BE-3.7: the messaging rules through the API, for the cases that MessageServiceTest,
 * MessagingKeysTest and ConversationsApiTest don't already cover (see the BE-3.7 notes in
 * docs/work_process_backend.md for which test covers each item).
 */
class MessagingRulesTest extends TestCase
{
    use RefreshDatabase;

    private int $nid = 2000000000;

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

    private function keysFor(User $a, User $b): array
    {
        return ['keys' => [
            ['user_id' => $a->id, 'wrapped_key' => 'a2V5LWE=', 'user_key_version' => 1],
            ['user_id' => $b->id, 'wrapped_key' => 'a2V5LWI=', 'user_key_version' => 1],
        ]];
    }

    private function start(User $from, User $to, array $extra = [], bool $withContent = true): TestResponse
    {
        return $this->actingAsJwt($from)->postJson('/api/conversations', array_merge(
            ['seller_id' => $to->id], $this->keysFor($from, $to), $withContent ? $this->content() : [], $extra,
        ));
    }

    private function startChat(User $from, User $to): Conversation
    {
        return Conversation::findOrFail($this->start($from, $to)->assertCreated()->json('data.conversation.id'));
    }

    private function sendTo(Conversation $conversation, User $from, array $extra = [], bool $withContent = true): TestResponse
    {
        return $this->actingAsJwt($from)->postJson(
            "/api/conversations/{$conversation->id}/messages",
            array_merge($withContent ? $this->content() : [], $extra),
        );
    }

    private function produceBy(User $user): Produce
    {
        return Produce::create([
            'title' => 'Rice', 'image_urls' => ['https://example.com/a.jpg'], 'description' => 'Fresh',
            'category' => 'grains', 'price' => 50, 'unit' => 'kg', 'available_units_left' => 10,
            'location' => 'Gazipur', 'harvest_date' => now()->subDay(), 'user_id' => $user->id,
        ]);
    }

    private function unread(User $user, Conversation $conversation): array
    {
        return [
            $this->actingAsJwt($user)->getJson("/api/conversations/{$conversation->id}")->assertOk()->json('data.unread_count'),
            $this->actingAsJwt($user)->getJson('/api/messages/unread-count')->assertOk()->json('data.unread_count'),
        ];
    }

    /** 3.7.1 */
    public function test_a_third_user_is_refused_on_every_chat_endpoint(): void
    {
        $conversation = $this->startChat($a = $this->chatUser(), $b = $this->chatUser());
        $message = Message::firstOrFail();
        $stranger = $this->chatUser();
        $id = $conversation->id;

        $this->actingAsJwt($stranger)->postJson("/api/conversations/{$id}/read", ['last_read_message_id' => $message->id])->assertForbidden();
        $this->actingAsJwt($stranger)->patchJson("/api/conversations/{$id}/state", ['pinned' => true])->assertForbidden();
        $this->actingAsJwt($stranger)->getJson("/api/conversations/{$id}/messages/changes?since=".urlencode(now()->subHour()->toIso8601String()))->assertForbidden();
        $this->actingAsJwt($stranger)->postJson("/api/conversations/{$id}/keys", $this->keysFor($a, $b))->assertForbidden();
        $this->actingAsJwt($stranger)->deleteJson("/api/messages/{$message->id}?for=everyone")->assertForbidden();

        // Nothing changed for the participants.
        $this->assertNull($message->fresh()->deleted_for_everyone_at);
        $this->actingAsJwt($b)->getJson("/api/conversations/{$id}")->assertJsonPath('data.unread_count', 1);
    }

    /** 3.7.2 */
    public function test_a_card_needs_encrypted_content_and_the_other_persons_listing(): void
    {
        $buyer = $this->chatUser();
        $seller = $this->chatUser();
        $card = fn (Produce $produce) => ['listing_type' => 'produce', 'listing_id' => $produce->id];
        $sellers = $this->produceBy($seller);

        // A card alone, without encrypted text, is refused (R1: a card needs text).
        $this->start($buyer, $seller, $card($sellers), withContent: false)
            ->assertStatus(422)->assertJsonValidationErrors(['ciphertext', 'iv', 'key_version']);
        $this->assertSame(0, Conversation::count());

        $conversation = $this->startChat($buyer, $seller);
        $this->sendTo($conversation, $buyer, $card($sellers), withContent: false)
            ->assertStatus(422)->assertJsonValidationErrors('ciphertext');

        // Only a listing of the other person: not my own, not a third user's.
        $this->sendTo($conversation, $buyer, $card($this->produceBy($buyer)))
            ->assertStatus(422)->assertJsonPath('code', 'LISTING_NOT_OTHERS');
        $this->sendTo($conversation, $buyer, $card($this->produceBy($this->chatUser())))
            ->assertStatus(422)->assertJsonPath('code', 'LISTING_NOT_OTHERS');
        $this->start($buyer, $this->chatUser(), $card($sellers))
            ->assertStatus(422)->assertJsonPath('code', 'LISTING_NOT_OTHERS');

        $this->sendTo($conversation, $buyer, $card($sellers))->assertCreated()->assertJsonPath('data.card.listing_id', $sellers->id);
        $this->assertSame(2, Message::count());
    }

    /** 3.7.3 */
    public function test_starting_again_with_the_same_seller_reuses_the_one_chat(): void
    {
        $buyer = $this->chatUser();
        $seller = $this->chatUser();
        $conversation = $this->startChat($buyer, $seller);

        $this->start($buyer, $seller)->assertStatus(409)
            ->assertJsonPath('code', 'CONVERSATION_EXISTS')->assertJsonPath('conversation_id', $conversation->id);

        // The refused start stored nothing; the frontend sends to the existing chat instead.
        $this->assertSame(1, Conversation::count());
        $this->assertSame(1, Message::count());
        $this->sendTo($conversation, $buyer)->assertCreated();
        $this->assertSame(1, Conversation::count());
        $this->assertSame(2, Message::count());
    }

    /** 3.7.4 */
    public function test_unread_leaves_out_deleted_hidden_and_deleted_chats(): void
    {
        $conversation = $this->startChat($seller = $this->chatUser(), $me = $this->chatUser());
        // Replying moves my read point to my message (BE-3.4), and my own messages are never unread.
        $this->sendTo($conversation, $me)->assertCreated();
        $this->assertSame([0, 0], $this->unread($me, $conversation));

        $this->sendTo($conversation, $seller)->assertCreated();
        $second = $this->sendTo($conversation, $seller)->json('data.id');
        $third = $this->sendTo($conversation, $seller)->json('data.id');

        $this->assertSame([3, 3], $this->unread($me, $conversation));

        $this->actingAsJwt($seller)->deleteJson("/api/messages/{$second}?for=everyone")->assertOk();
        $this->assertSame([2, 2], $this->unread($me, $conversation));

        $this->actingAsJwt($me)->deleteJson("/api/messages/{$third}?for=me")->assertOk();
        $this->assertSame([1, 1], $this->unread($me, $conversation));

        // Delete chat: gone from the total; a new message brings it back with only that message unread.
        $this->actingAsJwt($me)->deleteJson("/api/conversations/{$conversation->id}")->assertOk();
        $this->actingAsJwt($me)->getJson('/api/messages/unread-count')->assertJsonPath('data.unread_count', 0);
        $this->sendTo($conversation, $seller)->assertCreated();
        $this->assertSame([1, 1], $this->unread($me, $conversation));
    }

    /** 3.7.7 */
    public function test_edit_and_delete_windows_through_the_api(): void
    {
        $conversation = $this->startChat($a = $this->chatUser(), $b = $this->chatUser());
        $first = Message::firstOrFail()->id;
        $second = $this->sendTo($conversation, $a)->json('data.id');

        $this->travel(14)->minutes();
        $this->actingAsJwt($a)->patchJson("/api/messages/{$first}", $this->content('ZWRpdC0x'))->assertOk();

        $this->travel(2)->minutes(); // 16 minutes
        $this->actingAsJwt($a)->patchJson("/api/messages/{$first}", $this->content('ZWRpdC0y'))
            ->assertStatus(422)->assertJsonPath('code', 'EDIT_WINDOW_PASSED');

        $this->travel(43)->minutes(); // 59 minutes
        $this->actingAsJwt($a)->deleteJson("/api/messages/{$first}?for=everyone")->assertOk()->assertJsonPath('data.deleted', true);

        $this->travel(2)->minutes(); // 61 minutes
        $this->actingAsJwt($a)->deleteJson("/api/messages/{$second}?for=everyone")
            ->assertStatus(422)->assertJsonPath('code', 'DELETE_WINDOW_PASSED');
        // Only the sender deletes for everyone; anyone can still delete for themselves.
        $this->actingAsJwt($b)->deleteJson("/api/messages/{$second}?for=everyone")->assertForbidden()->assertJsonPath('code', 'NOT_SENDER');
        $this->actingAsJwt($b)->deleteJson("/api/messages/{$second}?for=me")->assertOk();
        $this->assertSame([$first], array_column($this->actingAsJwt($b)->getJson("/api/conversations/{$conversation->id}/messages")->json('data'), 'id'));
    }

    /** 3.7.8 */
    public function test_a_deleted_chat_comes_back_with_only_the_new_messages(): void
    {
        $conversation = $this->startChat($a = $this->chatUser(), $b = $this->chatUser());
        $this->sendTo($conversation, $b)->assertCreated();
        $url = "/api/conversations/{$conversation->id}/messages";

        $this->actingAsJwt($a)->deleteJson("/api/conversations/{$conversation->id}")->assertOk()->assertJsonPath('data.wiped', false);
        $this->actingAsJwt($a)->getJson($url)->assertOk()->assertJsonPath('data', []);

        $new = $this->sendTo($conversation, $b)->json('data.id');

        $this->assertSame([$new], array_column($this->actingAsJwt($a)->getJson($url)->json('data'), 'id'));
        $this->assertCount(3, $this->actingAsJwt($b)->getJson($url)->json('data'));
        $this->actingAsJwt($a)->getJson('/api/conversations')
            ->assertJsonPath('data.0.id', $conversation->id)
            ->assertJsonPath('data.0.deleted', false)
            ->assertJsonPath('data.0.last_message.id', $new);
    }

    /** 3.7.10 */
    public function test_replies_through_the_api_stay_in_the_same_chat(): void
    {
        $me = $this->chatUser();
        $conversation = $this->startChat($me, $b = $this->chatUser());
        $original = Message::firstOrFail()->id;
        $elsewhere = $this->startChat($me, $this->chatUser());
        $foreign = Message::where('conversation_id', $elsewhere->id)->value('id');

        $this->sendTo($conversation, $b, ['reply_to_message_id' => $original])
            ->assertCreated()->assertJsonPath('data.reply_to_message_id', $original);
        $this->sendTo($conversation, $me, ['reply_to_message_id' => $foreign])
            ->assertStatus(422)->assertJsonPath('code', 'INVALID_REPLY');
        $this->sendTo($conversation, $me, ['reply_to_message_id' => 999999])
            ->assertStatus(422)->assertJsonPath('code', 'INVALID_REPLY');
    }
}
