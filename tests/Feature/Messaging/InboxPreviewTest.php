<?php

namespace Tests\Feature\Messaging;

use App\Enums\MessageType;
use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\Media;
use App\Models\Message;
use App\Models\Produce;
use App\Models\User;
use App\Models\UserKey;
use App\Services\Messaging\InboxService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * BE-6.1: the contact list's preview (`last_message`), latest card and other user are loaded in
 * bulk (no query per chat), with the same meaning as before.
 */
class InboxPreviewTest extends TestCase
{
    use RefreshDatabase;

    private int $nid = 4000000000;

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

    private function startChat(User $from, User $to, array $extra = []): Conversation
    {
        $response = $this->actingAsJwt($from)->postJson('/api/conversations', array_merge([
            'seller_id' => $to->id,
            'keys' => [
                ['user_id' => $from->id, 'wrapped_key' => 'a2V5LWE=', 'user_key_version' => 1],
                ['user_id' => $to->id, 'wrapped_key' => 'a2V5LWI=', 'user_key_version' => 1],
            ],
        ], $this->content(), $extra))->assertCreated();

        return Conversation::findOrFail($response->json('data.conversation.id'));
    }

    /** Sends a message and returns its id. */
    private function send(Conversation $conversation, User $from, array $extra = []): int
    {
        return $this->actingAsJwt($from)
            ->postJson("/api/conversations/{$conversation->id}/messages", array_merge($this->content(), $extra))
            ->assertCreated()
            ->json('data.id');
    }

    private function produceBy(User $user): Produce
    {
        return Produce::create([
            'title' => 'Rice', 'image_urls' => ['https://example.com/a.jpg'], 'description' => 'Fresh',
            'category' => 'grains', 'price' => 50, 'unit' => 'kg', 'available_units_left' => 10,
            'location' => 'Gazipur', 'harvest_date' => now()->subDay(), 'user_id' => $user->id,
        ]);
    }

    /** The contact list row for one conversation, as $user sees it. */
    private function rowFor(User $user, Conversation $conversation): array
    {
        $rows = $this->actingAsJwt($user)->getJson('/api/conversations')->assertOk()->json('data');

        return collect($rows)->firstWhere('id', $conversation->id);
    }

    public function test_system_messages_are_skipped_and_a_chat_with_only_system_messages_has_no_preview(): void
    {
        $me = $this->chatUser();
        $other = $this->chatUser();

        $conversation = $this->startChat($other, $me);
        $textId = Message::where('conversation_id', $conversation->id)->value('id');
        Message::create([
            'conversation_id' => $conversation->id, 'type' => MessageType::SYSTEM, 'body' => 'Security key changed',
            'metadata' => ['event' => 'key_changed', 'user_id' => $other->id, 'key_version' => 2],
        ]);

        $row = $this->rowFor($me, $conversation);
        $this->assertSame($textId, $row['last_message']['id']);
        $this->assertSame('text', $row['last_message']['type']);
        $this->assertSame('Y2lwaGVy', $row['last_message']['ciphertext']);

        // A chat whose only message is a system line: no preview.
        $third = $this->chatUser();
        $onlySystem = Conversation::create(['buyer_id' => $third->id, 'seller_id' => $me->id, 'pair_key' => Conversation::pairKey($third->id, $me->id)]);
        $onlySystem->last_message_at = now()->addMinute();
        $onlySystem->save();
        ConversationParticipant::create(['conversation_id' => $onlySystem->id, 'user_id' => $third->id]);
        ConversationParticipant::create(['conversation_id' => $onlySystem->id, 'user_id' => $me->id]);
        Message::create([
            'conversation_id' => $onlySystem->id, 'type' => MessageType::SYSTEM, 'body' => 'Security key changed',
            'metadata' => ['event' => 'key_changed', 'user_id' => $third->id, 'key_version' => 2],
        ]);

        $this->assertNull($this->rowFor($me, $onlySystem)['last_message']);
    }

    public function test_a_message_deleted_for_everyone_stays_as_the_preview(): void
    {
        $me = $this->chatUser();
        $other = $this->chatUser();

        $conversation = $this->startChat($other, $me);
        $newest = $this->send($conversation, $other);
        $this->actingAsJwt($other)->deleteJson("/api/messages/{$newest}?for=everyone")->assertOk();

        foreach ([$me, $other] as $user) {
            $row = $this->rowFor($user, $conversation);
            $this->assertSame($newest, $row['last_message']['id']);
            $this->assertTrue($row['last_message']['deleted']);
            $this->assertNull($row['last_message']['ciphertext']);
        }
    }

    public function test_a_hidden_message_is_skipped_only_for_the_user_who_hid_it(): void
    {
        $me = $this->chatUser();
        $other = $this->chatUser();

        $conversation = $this->startChat($other, $me);
        $first = Message::where('conversation_id', $conversation->id)->value('id');
        $second = $this->send($conversation, $other);

        $this->actingAsJwt($me)->deleteJson("/api/messages/{$second}?for=me")->assertOk();

        $this->assertSame($first, $this->rowFor($me, $conversation)['last_message']['id']);
        $this->assertSame($second, $this->rowFor($other, $conversation)['last_message']['id']);
    }

    public function test_messages_before_my_cleared_point_are_skipped(): void
    {
        $me = $this->chatUser();
        $other = $this->chatUser();

        $conversation = $this->startChat($other, $me);
        $old = Message::where('conversation_id', $conversation->id)->value('id');
        $this->send($conversation, $other);

        // Delete chat for me, then the other person writes again: the chat returns with only the new message.
        $this->actingAsJwt($me)->deleteJson("/api/conversations/{$conversation->id}")->assertOk();
        $fresh = $this->send($conversation, $other);

        $row = $this->rowFor($me, $conversation);
        $this->assertNotNull($row);
        $this->assertSame($fresh, $row['last_message']['id']);
        $this->assertNotSame($old, $row['last_message']['id']);
        $this->assertSame($fresh, $this->rowFor($other, $conversation)['last_message']['id']);
    }

    public function test_inbox_preview_does_not_load_the_listing_but_keeps_attachments(): void
    {
        $buyer = $this->chatUser();
        $seller = $this->chatUser();
        $produce = $this->produceBy($seller);

        $withCard = $this->startChat($buyer, $seller, ['listing_type' => 'produce', 'listing_id' => $produce->id]);
        $cardMessage = Message::where('conversation_id', $withCard->id)->sole();
        $media = $cardMessage->attachments()->create([
            'file_url' => 'https://cdn/att', 'file_name' => 'attachment-1', 'file_type' => 'application/octet-stream',
            'size' => 42, 'public_id' => 'messages/1/1',
        ]);

        $plain = $this->startChat($buyer, $this->chatUser());

        $rows = collect($this->actingAsJwt($buyer)->getJson('/api/conversations')->assertOk()->json('data'))->keyBy('id');

        $preview = $rows[$withCard->id]['last_message'];
        $this->assertSame($cardMessage->id, $preview['id']);
        $this->assertNull($preview['card']['available']); // listing not loaded in the inbox, as before
        $this->assertSame('Rice', $preview['card']['snapshot']['title']);
        $this->assertSame([['id' => $media->id, 'url' => 'https://cdn/att', 'size' => 42]], $preview['attachments']);

        $this->assertSame([], $rows[$plain->id]['last_message']['attachments']);
    }

    public function test_an_empty_inbox_has_no_rows(): void
    {
        $user = $this->chatUser();

        $this->actingAsJwt($user)->getJson('/api/conversations')->assertOk()
            ->assertJsonPath('data', [])
            ->assertJsonPath('pagination.total', 0);
    }

    public function test_start_and_with_still_return_the_full_conversation(): void
    {
        $buyer = $this->chatUser(['name' => 'Rahim']);
        $seller = $this->chatUser(['name' => 'Karim']);
        $produce = $this->produceBy($seller);

        $started = $this->actingAsJwt($buyer)->postJson('/api/conversations', [
            'seller_id' => $seller->id,
            'keys' => [
                ['user_id' => $buyer->id, 'wrapped_key' => 'a2V5LWE=', 'user_key_version' => 1],
                ['user_id' => $seller->id, 'wrapped_key' => 'a2V5LWI=', 'user_key_version' => 1],
            ],
            'listing_type' => 'produce', 'listing_id' => $produce->id,
        ] + $this->content('Y2FyZA=='))->assertCreated();

        $messageId = $started->json('data.message.id');
        $this->assertSame($messageId, $started->json('data.conversation.last_message.id'));
        $this->assertSame('Y2FyZA==', $started->json('data.conversation.last_message.ciphertext'));
        $this->assertNull($started->json('data.conversation.last_message.card.available'));
        $this->assertSame([], $started->json('data.conversation.last_message.attachments'));
        $this->assertSame(['message_id' => $messageId, 'listing_type' => 'produce', 'listing_id' => $produce->id], $started->json('data.conversation.latest_card'));
        $this->assertSame($seller->id, $started->json('data.conversation.other_user.id'));
        $this->assertSame('Karim', $started->json('data.conversation.other_user.name'));
        $this->assertSame(0, $started->json('data.conversation.unread_count')); // the sender has read their own message
        $this->assertCount(1, $started->json('data.conversation.keys'));

        $with = $this->actingAsJwt($buyer)->getJson("/api/conversations/with/{$seller->id}")->assertOk();
        $this->assertSame($started->json('data.conversation.id'), $with->json('data.id'));
        $this->assertSame($messageId, $with->json('data.last_message.id'));
        $this->assertSame($messageId, $with->json('data.latest_card.message_id'));
        $this->assertSame($seller->id, $with->json('data.other_user.id'));
        $this->assertSame(0, $with->json('data.unread_count'));

        $fromSeller = $this->actingAsJwt($seller)->getJson("/api/conversations/with/{$buyer->id}")->assertOk();
        $this->assertSame('selling', $fromSeller->json('data.role'));
        $this->assertSame(1, $fromSeller->json('data.unread_count'));
        $this->assertSame('Rahim', $fromSeller->json('data.other_user.name'));
        $this->assertSame($messageId, $fromSeller->json('data.last_message.id'));
    }

    public function test_the_newest_visible_messages_of_many_chats_take_two_queries(): void
    {
        $me = $this->chatUser();
        $ids = [];

        foreach (range(1, 4) as $i) {
            $other = $this->chatUser();
            $conversation = $this->startChat($other, $me);
            $id = $this->send($conversation, $other);
            Message::findOrFail($id)->attachments()->create([
                'file_url' => "https://cdn/{$i}", 'file_name' => 'attachment-1', 'file_type' => 'application/octet-stream',
                'size' => 10, 'public_id' => "messages/{$i}/1",
            ]);
            $ids[] = $conversation->id;
        }

        DB::enableQueryLog();
        $messages = app(InboxService::class)->latestVisibleMessages($me, $ids);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertCount(4, $messages);
        $this->assertSame(2, $queries); // ranked query + one attachments load
        foreach ($ids as $id) {
            $this->assertInstanceOf(Message::class, $messages[$id]);
            $this->assertTrue($messages[$id]->relationLoaded('attachments'));
            $this->assertCount(1, $messages[$id]->attachments);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->assertSame([], app(InboxService::class)->latestVisibleMessages($me, []));
        $this->assertSame(0, count(DB::getQueryLog()));
        DB::disableQueryLog();
    }

    public function test_preparing_an_inbox_takes_the_same_queries_for_one_chat_and_for_many(): void
    {
        $me = $this->chatUser();
        $avatar = Media::create([
            'medially_type' => 'user', 'medially_id' => $me->id,
            'file_url' => 'https://cdn/avatar.jpg', 'file_name' => 'avatar', 'file_type' => 'image/jpeg',
            'size' => 100, 'public_id' => 'avatars/1',
        ]);

        foreach (range(1, 5) as $i) {
            $other = $this->chatUser();
            DB::table('users')->where('id', $other->id)->update(['avatar_media_id' => $avatar->id]);
            $conversation = $this->startChat($other, $me);
            $this->send($conversation, $other);
        }

        $inbox = app(InboxService::class);
        $count = function (int $chats) use ($inbox, $me) {
            $conversations = $inbox->conversations($me, null, null)->limit($chats)->get();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $inbox->prepare($conversations, $me);
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return [$queries, $conversations];
        };

        [$oneQueryCount] = $count(1);
        [$fiveQueryCount, $five] = $count(5);

        $this->assertSame($oneQueryCount, $fiveQueryCount);
        $this->assertLessThanOrEqual(10, $fiveQueryCount);
        foreach ($five as $conversation) {
            $this->assertTrue($conversation->relationLoaded('lastVisibleMessage'));
            $this->assertNotNull($conversation->lastVisibleMessage);
            // I'm the seller in these chats: the other user (the buyer) is attached, with their avatar.
            $this->assertTrue($conversation->relationLoaded('buyer'));
            $this->assertSame($conversation->buyer_id, $conversation->buyer->id);
            $this->assertTrue($conversation->buyer->relationLoaded('avatar'));
        }
    }
}
