<?php

namespace Tests\Feature\Messaging;

use App\Events\ConversationUpdated;
use App\Events\MessageDeleted;
use App\Events\MessageSent;
use App\Events\MessagesRead;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Produce;
use App\Models\User;
use App\Models\UserKey;
use Illuminate\Broadcasting\Broadcasters\NullBroadcaster;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\TestCase;

/**
 * BE-4 (plan §3.7, decision Q5): real-time delivery with Pusher.
 * Channel authorisation (BE-4.2/4.3), the four broadcast events and their payloads (BE-4.4/4.5),
 * and the polling fallback when the broadcaster is unreachable.
 *
 * Broadcast payload contract (docs/notes/messaging-api.md):
 *  - MessageSent / MessageDeleted on private-conversation.{id}: { message } in the Message API shape,
 *    without is_mine (the browser knows who it is).
 *  - MessagesRead on private-conversation.{id}: { conversation_id, user_id, last_read_message_id }.
 *  - ConversationUpdated on private-user.{id}: { conversation_id, reason, unread_count }
 *    (that user's navbar total).
 */
class BroadcastingTest extends TestCase
{
    use RefreshDatabase;

    private const EVENTS = [MessageSent::class, MessageDeleted::class, MessagesRead::class, ConversationUpdated::class];

    private int $nid = 2000000000;

    private function chatUser(array $attributes = []): User
    {
        $user = User::factory()->completeProfile((string) $this->nid++)->create($attributes);
        UserKey::create(['user_id' => $user->id, 'version' => 1, 'public_key' => 'cHVibGlj']);

        return $user;
    }

    private function content(string $ciphertext = 'Y2lwaGVy', int $version = 1): array
    {
        return ['ciphertext' => $ciphertext, 'iv' => 'aXZpdml2aXZpdml2', 'key_version' => $version];
    }

    private function keysFor(User $a, User $b): array
    {
        return ['keys' => [
            ['user_id' => $a->id, 'wrapped_key' => 'a2V5LWE=', 'user_key_version' => 1],
            ['user_id' => $b->id, 'wrapped_key' => 'a2V5LWI=', 'user_key_version' => 1],
        ]];
    }

    private function start(User $from, User $to, array $extra = []): TestResponse
    {
        return $this->actingAsJwt($from)->postJson('/api/conversations', array_merge(
            ['seller_id' => $to->id], $this->keysFor($from, $to), $this->content(), $extra,
        ));
    }

    /** @return array{0: Conversation, 1: Message} */
    private function startChat(User $from, User $to, array $extra = []): array
    {
        $response = $this->start($from, $to, $extra)->assertCreated();

        return [
            Conversation::findOrFail($response->json('data.conversation.id')),
            Message::findOrFail($response->json('data.message.id')),
        ];
    }

    private function sendTo(Conversation $conversation, User $from, array $extra = []): TestResponse
    {
        return $this->actingAsJwt($from)->postJson("/api/conversations/{$conversation->id}/messages", array_merge($this->content(), $extra));
    }

    private function produceBy(User $user): Produce
    {
        return Produce::create([
            'title' => 'Rice', 'image_urls' => ['https://example.com/a.jpg'], 'description' => 'Fresh',
            'category' => 'grains', 'price' => 50, 'unit' => 'kg', 'available_units_left' => 10,
            'location' => 'Gazipur', 'harvest_date' => now()->subDay(), 'user_id' => $user->id,
        ]);
    }

    private function fakeEvents(): void
    {
        Event::fake(self::EVENTS);
    }

    /** The payloads of the ConversationUpdated events sent to this user's private channel. */
    private function inboxUpdatesFor(int $userId): array
    {
        return Event::dispatched(ConversationUpdated::class)
            ->map(fn (array $arguments) => $arguments[0])
            ->filter(fn (ConversationUpdated $event) => (string) $event->broadcastOn()[0] === "private-user.{$userId}")
            ->map(fn (ConversationUpdated $event) => $event->broadcastWith())
            ->values()
            ->all();
    }

    private function usePusherBroadcaster(): void
    {
        config()->set('broadcasting.default', 'pusher');
        config()->set('broadcasting.connections.pusher.key', 'test-key');
        config()->set('broadcasting.connections.pusher.secret', 'test-secret');
        config()->set('broadcasting.connections.pusher.app_id', 'test-app');
        config()->set('broadcasting.connections.pusher.options.cluster', 'mt1');
        config()->set('broadcasting.connections.pusher.options.host', 'api-mt1.pusher.com');
        app(BroadcastManager::class)->forgetDrivers();
        // Channels are registered on whichever driver was the default at boot (log in phpunit.xml);
        // register them again on the fresh pusher broadcaster so the real channel callbacks are checked.
        require base_path('routes/channels.php');
    }

    public function test_broadcast_auth_requires_a_login_and_authorises_only_participants_and_the_user_themselves(): void
    {
        $buyer = $this->chatUser();
        $seller = $this->chatUser();
        $stranger = $this->chatUser();
        [$conversation] = $this->startChat($buyer, $seller);
        $this->usePusherBroadcaster();

        $auth = fn (User $user, string $channel) => $this->actingAsJwt($user)->postJson('/api/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => $channel,
        ]);

        $this->flushHeaders();
        $this->postJson('/api/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => 'private-conversation.'.$conversation->id,
        ])->assertUnauthorized();

        // Both participants may join the conversation channel; Pusher gets a valid signature for it.
        foreach ([$buyer, $seller] as $participant) {
            $allowed = $auth($participant, 'private-conversation.'.$conversation->id)
                ->assertOk()
                ->assertJsonStructure(['auth']);
            $this->assertStringStartsWith('test-key:', $allowed->json('auth'));
        }

        // A third user, an unknown chat and a malformed/unknown channel are refused.
        $auth($stranger, 'private-conversation.'.$conversation->id)->assertForbidden();
        $auth($buyer, 'private-conversation.999999')->assertForbidden();
        $auth($buyer, 'private-conversation.abc')->assertForbidden();
        $auth($buyer, 'private-something.1')->assertForbidden();

        // The user channel is only for that user.
        $auth($buyer, 'private-user.'.$buyer->id)->assertOk()->assertJsonStructure(['auth']);
        $auth($seller, 'private-user.'.$buyer->id)->assertForbidden();
        $auth($stranger, 'private-user.'.$seller->id)->assertForbidden();
    }

    public function test_sending_a_message_broadcasts_the_message_and_both_inboxes(): void
    {
        $this->fakeEvents();
        $buyer = $this->chatUser(['name' => 'Rahim']);
        $seller = $this->chatUser(['name' => 'Karim']);
        $produce = $this->produceBy($seller);

        [$conversation, $message] = $this->startChat($buyer, $seller, [
            'listing_type' => 'produce', 'listing_id' => $produce->id,
        ]);

        Event::assertDispatchedTimes(MessageSent::class, 1);
        Event::assertDispatched(MessageSent::class, function (MessageSent $event) use ($buyer, $conversation, $message) {
            $this->assertInstanceOf(ShouldBroadcastNow::class, $event);
            $this->assertSame(['private-conversation.'.$conversation->id], array_map('strval', $event->broadcastOn()));
            $this->assertSame('MessageSent', $event->broadcastAs());

            $payload = $event->broadcastWith();
            $this->assertSame(['message'], array_keys($payload));
            $sent = $payload['message'];
            $this->assertSame($message->id, $sent['id']);
            $this->assertSame($conversation->id, $sent['conversation_id']);
            $this->assertSame($buyer->id, $sent['sender_id']);
            $this->assertSame('Y2lwaGVy', $sent['ciphertext']);
            $this->assertSame('aXZpdml2aXZpdml2', $sent['iv']);
            $this->assertSame(1, $sent['key_version']);
            $this->assertSame('text', $sent['type']);
            $this->assertFalse($sent['deleted']);
            $this->assertArrayNotHasKey('is_mine', $sent);
            $this->assertSame('Rice', $sent['card']['snapshot']['title']);
            $this->assertTrue($sent['card']['available']);
            $this->assertSame([], $sent['attachments']);

            return true;
        });

        Event::assertDispatchedTimes(ConversationUpdated::class, 2);
        $firstUpdate = Event::dispatched(ConversationUpdated::class)->first()[0];
        $this->assertInstanceOf(ShouldBroadcastNow::class, $firstUpdate);
        $this->assertSame('ConversationUpdated', $firstUpdate->broadcastAs());
        $this->assertSame([
            ['conversation_id' => $conversation->id, 'reason' => 'message_sent', 'unread_count' => 0],
        ], $this->inboxUpdatesFor($buyer->id));
        $this->assertSame([
            ['conversation_id' => $conversation->id, 'reason' => 'message_sent', 'unread_count' => 1],
        ], $this->inboxUpdatesFor($seller->id));

        // A reply from the other side: the payload has no is_mine, and both inbox totals update.
        $this->fakeEvents();
        $replyId = $this->sendTo($conversation, $seller)->assertCreated()->json('data.id');

        Event::assertDispatchedTimes(MessageSent::class, 1);
        Event::assertDispatched(MessageSent::class, function (MessageSent $event) use ($seller, $replyId) {
            $sent = $event->broadcastWith()['message'];

            return $sent['id'] === $replyId && $sent['sender_id'] === $seller->id && ! array_key_exists('is_mine', $sent);
        });
        $this->assertSame([
            ['conversation_id' => $conversation->id, 'reason' => 'message_sent', 'unread_count' => 1],
        ], $this->inboxUpdatesFor($buyer->id));
        $this->assertSame([
            ['conversation_id' => $conversation->id, 'reason' => 'message_sent', 'unread_count' => 0],
        ], $this->inboxUpdatesFor($seller->id));
    }

    public function test_editing_a_message_updates_both_inboxes_without_resending_the_message(): void
    {
        [$conversation, $message] = $this->startChat($buyer = $this->chatUser(), $seller = $this->chatUser());
        $this->fakeEvents();

        $this->actingAsJwt($buyer)->patchJson("/api/messages/{$message->id}", $this->content('bmV3'))->assertOk();

        Event::assertNotDispatched(MessageSent::class);
        Event::assertNotDispatched(MessageDeleted::class);
        Event::assertNotDispatched(MessagesRead::class);
        Event::assertDispatchedTimes(ConversationUpdated::class, 2);
        $this->assertSame([
            ['conversation_id' => $conversation->id, 'reason' => 'message_edited', 'unread_count' => 0],
        ], $this->inboxUpdatesFor($buyer->id));
        $this->assertSame([
            ['conversation_id' => $conversation->id, 'reason' => 'message_edited', 'unread_count' => 1],
        ], $this->inboxUpdatesFor($seller->id));
    }

    public function test_deleting_for_everyone_broadcasts_the_deleted_message_and_updates_both_inboxes(): void
    {
        [$conversation, $message] = $this->startChat($buyer = $this->chatUser(), $seller = $this->chatUser());
        $this->fakeEvents();

        $this->actingAsJwt($buyer)->deleteJson("/api/messages/{$message->id}?for=everyone")
            ->assertOk()
            ->assertJsonPath('data.deleted', true);

        Event::assertNotDispatched(MessageSent::class);
        Event::assertDispatchedTimes(MessageDeleted::class, 1);
        Event::assertDispatched(MessageDeleted::class, function (MessageDeleted $event) use ($conversation, $message) {
            $this->assertInstanceOf(ShouldBroadcastNow::class, $event);
            $this->assertSame(['private-conversation.'.$conversation->id], array_map('strval', $event->broadcastOn()));
            $this->assertSame('MessageDeleted', $event->broadcastAs());

            $payload = $event->broadcastWith();
            $this->assertSame(['message'], array_keys($payload));
            $deleted = $payload['message'];
            $this->assertSame($message->id, $deleted['id']);
            $this->assertTrue($deleted['deleted']);
            $this->assertNull($deleted['ciphertext']);
            $this->assertNull($deleted['card']);
            $this->assertSame([], $deleted['attachments']);
            $this->assertArrayNotHasKey('is_mine', $deleted);

            return true;
        });
        Event::assertDispatchedTimes(ConversationUpdated::class, 2);
        // The deleted message no longer counts as unread for the seller.
        $this->assertSame([
            ['conversation_id' => $conversation->id, 'reason' => 'message_deleted', 'unread_count' => 0],
        ], $this->inboxUpdatesFor($buyer->id));
        $this->assertSame([
            ['conversation_id' => $conversation->id, 'reason' => 'message_deleted', 'unread_count' => 0],
        ], $this->inboxUpdatesFor($seller->id));

        // Deleting it again is harmless and broadcasts nothing.
        $this->fakeEvents();
        $this->actingAsJwt($buyer)->deleteJson("/api/messages/{$message->id}?for=everyone")->assertOk();
        Event::assertNotDispatched(MessageDeleted::class);
        Event::assertNotDispatched(ConversationUpdated::class);
    }

    public function test_deleting_for_me_only_updates_the_acting_users_inbox(): void
    {
        [$conversation, $message] = $this->startChat($buyer = $this->chatUser(), $seller = $this->chatUser());
        $this->fakeEvents();

        // The seller had one unread message; hiding it brings their total down to zero.
        $this->actingAsJwt($seller)->deleteJson("/api/messages/{$message->id}?for=me")->assertOk();

        Event::assertNotDispatched(MessageDeleted::class);
        Event::assertNotDispatched(MessageSent::class);
        Event::assertDispatchedTimes(ConversationUpdated::class, 1);
        $this->assertSame([
            ['conversation_id' => $conversation->id, 'reason' => 'message_hidden', 'unread_count' => 0],
        ], $this->inboxUpdatesFor($seller->id));
        $this->assertSame([], $this->inboxUpdatesFor($buyer->id));
    }

    public function test_marking_a_chat_read_broadcasts_the_read_point_and_only_updates_the_readers_inbox(): void
    {
        [$conversation, $message] = $this->startChat($buyer = $this->chatUser(), $seller = $this->chatUser());
        $this->fakeEvents();

        $this->actingAsJwt($seller)
            ->postJson("/api/conversations/{$conversation->id}/read", ['last_read_message_id' => $message->id])
            ->assertOk()
            ->assertJsonPath('data.last_read_message_id', $message->id)
            ->assertJsonPath('data.unread_count', 0);

        Event::assertDispatchedTimes(MessagesRead::class, 1);
        Event::assertDispatched(MessagesRead::class, function (MessagesRead $event) use ($conversation, $seller, $message) {
            $this->assertInstanceOf(ShouldBroadcastNow::class, $event);
            $this->assertSame(['private-conversation.'.$conversation->id], array_map('strval', $event->broadcastOn()));
            $this->assertSame('MessagesRead', $event->broadcastAs());
            $this->assertSame([
                'conversation_id' => $conversation->id,
                'user_id' => $seller->id,
                'last_read_message_id' => $message->id,
            ], $event->broadcastWith());

            return true;
        });
        Event::assertDispatchedTimes(ConversationUpdated::class, 1);
        $this->assertSame([
            ['conversation_id' => $conversation->id, 'reason' => 'messages_read', 'unread_count' => 0],
        ], $this->inboxUpdatesFor($seller->id));
        $this->assertSame([], $this->inboxUpdatesFor($buyer->id));

        // Reading up to the same point changes nothing, so nothing is broadcast.
        $this->fakeEvents();
        $this->actingAsJwt($seller)
            ->postJson("/api/conversations/{$conversation->id}/read", ['last_read_message_id' => $message->id])
            ->assertOk();
        Event::assertNotDispatched(MessagesRead::class);
        Event::assertNotDispatched(ConversationUpdated::class);

        // A refused read (message not in this chat) broadcasts nothing.
        $this->fakeEvents();
        $this->actingAsJwt($seller)
            ->postJson("/api/conversations/{$conversation->id}/read", ['last_read_message_id' => 999999])
            ->assertStatus(422)
            ->assertJsonPath('code', 'INVALID_MESSAGE');
        Event::assertNotDispatched(MessagesRead::class);
        Event::assertNotDispatched(ConversationUpdated::class);
    }

    public function test_state_changes_and_deleting_a_chat_update_that_users_inbox(): void
    {
        $buyer = $this->chatUser();
        $seller = $this->chatUser();
        [$conversation] = $this->startChat($buyer, $seller);
        $this->sendTo($conversation, $seller)->assertCreated(); // one unread for the buyer

        $this->fakeEvents();
        $this->actingAsJwt($buyer)->patchJson("/api/conversations/{$conversation->id}/state", ['muted' => true])->assertOk();

        Event::assertDispatchedTimes(ConversationUpdated::class, 1);
        $this->assertSame([
            ['conversation_id' => $conversation->id, 'reason' => 'state_changed', 'unread_count' => 0],
        ], $this->inboxUpdatesFor($buyer->id));
        $this->assertSame([], $this->inboxUpdatesFor($seller->id));

        // The buyer deletes the chat for themselves: they are notified; the seller still has it.
        $this->fakeEvents();
        $this->actingAsJwt($buyer)->deleteJson("/api/conversations/{$conversation->id}")
            ->assertOk()
            ->assertJsonPath('data.wiped', false);

        Event::assertDispatchedTimes(ConversationUpdated::class, 1);
        $this->assertSame([
            ['conversation_id' => $conversation->id, 'reason' => 'conversation_deleted', 'unread_count' => 0],
        ], $this->inboxUpdatesFor($buyer->id));
        $this->assertSame([], $this->inboxUpdatesFor($seller->id));

        // The seller deletes it too: everything is wiped, so both users are notified.
        $this->fakeEvents();
        $this->actingAsJwt($seller)->deleteJson("/api/conversations/{$conversation->id}")
            ->assertOk()
            ->assertJsonPath('data.wiped', true);

        Event::assertDispatchedTimes(ConversationUpdated::class, 2);
        $this->assertSame([
            ['conversation_id' => $conversation->id, 'reason' => 'conversation_deleted', 'unread_count' => 0],
        ], $this->inboxUpdatesFor($seller->id));
        $this->assertSame([
            ['conversation_id' => $conversation->id, 'reason' => 'conversation_deleted', 'unread_count' => 0],
        ], $this->inboxUpdatesFor($buyer->id));
    }

    public function test_events_are_not_broadcast_when_the_action_is_refused(): void
    {
        $buyer = $this->chatUser();
        $seller = $this->chatUser();
        $stranger = $this->chatUser();
        [$conversation, $message] = $this->startChat($buyer, $seller);
        $this->fakeEvents();

        // Stale key version: 409 KEY_VERSION_OUTDATED, nothing stored or broadcast.
        $this->sendTo($conversation, $buyer, ['key_version' => 2])
            ->assertStatus(409)
            ->assertJsonPath('code', 'KEY_VERSION_OUTDATED');
        // Not the sender: 403 NOT_SENDER.
        $this->actingAsJwt($seller)->patchJson("/api/messages/{$message->id}", $this->content('bmV3'))
            ->assertForbidden()
            ->assertJsonPath('code', 'NOT_SENDER');
        // A third user: refused on read, message delete and chat delete.
        $this->actingAsJwt($stranger)
            ->postJson("/api/conversations/{$conversation->id}/read", ['last_read_message_id' => $message->id])
            ->assertForbidden();
        $this->actingAsJwt($stranger)->deleteJson("/api/messages/{$message->id}?for=everyone")->assertForbidden();
        $this->actingAsJwt($stranger)->deleteJson("/api/conversations/{$conversation->id}")->assertForbidden();

        foreach (self::EVENTS as $event) {
            Event::assertNotDispatched($event);
        }
    }

    public function test_a_failing_broadcaster_does_not_break_requests_so_polling_still_works(): void
    {
        Broadcast::extend('exploding', fn () => new class extends NullBroadcaster
        {
            public function broadcast(array $channels, $event, array $payload = [])
            {
                throw new RuntimeException('Pusher is down');
            }
        });
        config()->set('broadcasting.connections.exploding', ['driver' => 'exploding']);
        config()->set('broadcasting.default', 'exploding');
        app(BroadcastManager::class)->forgetDrivers();
        Log::spy();

        $buyer = $this->chatUser();
        $seller = $this->chatUser();
        [$conversation] = $this->startChat($buyer, $seller);

        // Sending still answers 201 and stores the message; the broadcast failure is only logged.
        $replyId = $this->sendTo($conversation, $seller)
            ->assertCreated()
            ->assertJsonPath('data.sender_id', $seller->id)
            ->json('data.id');
        $this->assertNotNull(Message::find($replyId));

        $this->actingAsJwt($buyer)
            ->postJson("/api/conversations/{$conversation->id}/read", ['last_read_message_id' => $replyId])
            ->assertOk()
            ->assertJsonPath('data.unread_count', 0);

        $this->actingAsJwt($seller)
            ->deleteJson("/api/messages/{$replyId}?for=everyone")
            ->assertOk()
            ->assertJsonPath('data.deleted', true);

        Log::shouldHaveReceived('warning')->atLeast()->once();
    }
}
