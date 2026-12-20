<?php

namespace App\Services\Messaging;

use App\Events\ConversationUpdated;
use App\Events\MessageDeleted;
use App\Events\MessageSent;
use App\Events\MessagesRead;
use App\Http\Resources\MessageResource;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Real-time chat events (BE-4.4, BE-4.5; plan §3.7, decision Q5).
 *
 * Events use ShouldBroadcastNow, so they go out during the request without a queue worker.
 * A broadcaster failure (Pusher unreachable, missing credentials) is logged and never breaks the
 * request: the API response stays the source of truth and the browser's polling keeps working.
 *
 * Channels (`routes/channels.php`):
 *  - private-conversation.{id}: MessageSent, MessageDeleted, MessagesRead (both participants only).
 *  - private-user.{id}: ConversationUpdated (that user only).
 *
 * Payloads (reference for the frontend: docs/notes/messaging-api.md, Real-time):
 *  - MessageSent / MessageDeleted: { message } = Message API shape without is_mine.
 *  - MessagesRead: { conversation_id, user_id, last_read_message_id }.
 *  - ConversationUpdated: { conversation_id, reason, unread_count } where unread_count is the
 *    user's navbar total after the change.
 */
class ChatBroadcaster
{
    public function __construct(private readonly InboxService $inbox)
    {
    }

    /** A new message: the message on the chat channel, and an inbox update for both users. */
    public function messageSent(Conversation $conversation, Message $message): void
    {
        $this->safeBroadcast(new MessageSent($this->messagePayload($message), $conversation->id));
        $this->conversationUpdatedForBoth($conversation, 'message_sent');
    }

    /** An edited message: inbox previews update; the open thread picks the edit up via polling `changes`. */
    public function messageEdited(Conversation $conversation): void
    {
        $this->conversationUpdatedForBoth($conversation, 'message_edited');
    }

    /** Deleted for everyone: the deleted message on the chat channel, and an inbox update for both users. */
    public function messageDeleted(Conversation $conversation, Message $message): void
    {
        $this->safeBroadcast(new MessageDeleted($this->messagePayload($message), $conversation->id));
        $this->conversationUpdatedForBoth($conversation, 'message_deleted');
    }

    /** "Delete for me": hidden for one user only, so only their own inbox/unread can change. */
    public function messageHidden(Conversation $conversation, User $user): void
    {
        $this->conversationUpdated($conversation->id, $user->id, 'message_hidden');
    }

    /** The read point moved forward: read receipt on the chat channel, inbox/badge update for the reader. */
    public function messagesRead(Conversation $conversation, User $reader, int $lastReadMessageId): void
    {
        $this->safeBroadcast(new MessagesRead($conversation->id, $reader->id, $lastReadMessageId));
        $this->conversationUpdated($conversation->id, $reader->id, 'messages_read');
    }

    /** Pin, mute or archive changed: that user's inbox ordering and unread total (mute) may change. */
    public function stateChanged(Conversation $conversation, User $user): void
    {
        $this->conversationUpdated($conversation->id, $user->id, 'state_changed');
    }

    /**
     * "Delete chat" for one user (E4). When everything was wiped and the conversation is gone,
     * the other participant's inbox changes too, so they are notified as well.
     */
    public function conversationDeleted(Conversation $conversation, int $userId, bool $wiped): void
    {
        $this->conversationUpdated($conversation->id, $userId, 'conversation_deleted');

        if ($wiped) {
            $this->conversationUpdated($conversation->id, $conversation->otherParticipantId($userId), 'conversation_deleted');
        }
    }

    private function conversationUpdatedForBoth(Conversation $conversation, string $reason): void
    {
        $this->conversationUpdated($conversation->id, $conversation->buyer_id, $reason);
        $this->conversationUpdated($conversation->id, $conversation->seller_id, $reason);
    }

    private function conversationUpdated(int $conversationId, int $userId, string $reason): void
    {
        $this->safeBroadcast(new ConversationUpdated(
            $userId,
            $conversationId,
            $reason,
            $this->inbox->totalUnread($userId),
        ));
    }

    /**
     * The Message API shape without `is_mine`: the same event payload goes to both participants.
     * Plain arrays/scalars after the JSON round trip, so broadcastWith() matches what the browser gets.
     *
     * @return array<string, mixed>
     */
    private function messagePayload(Message $message): array
    {
        return json_decode(json_encode(MessageResource::broadcast($message)), true);
    }

    /** Push a broadcaster outage is logged, not fatal: polling still delivers the data (BE-4.7). */
    private function safeBroadcast(object $event): void
    {
        try {
            event($event);
        } catch (Throwable $e) {
            Log::warning('Could not broadcast a chat event', [
                'event' => $event::class,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
