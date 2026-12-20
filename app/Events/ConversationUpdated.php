<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

/**
 * An inbox/unread change for one user (BE-4.4, plan §3.7): sent to private-user.{id} only.
 * Lightweight on purpose: the browser refreshes its contact list (or applies `unread_count`
 * to the navbar badge) instead of the server preparing a full conversation per recipient.
 *
 * `reason`: message_sent | message_edited | message_deleted | message_hidden | messages_read |
 * state_changed | conversation_deleted. `unread_count` is that user's navbar unread total after
 * the change (muted and deleted chats left out, archived chats counted). Contract:
 * docs/notes/messaging-api.md.
 */
class ConversationUpdated implements ShouldBroadcastNow
{
    use InteractsWithSockets;

    public function __construct(
        public readonly int $userId,
        public readonly int $conversationId,
        public readonly string $reason,
        public readonly int $unreadCount,
    ) {
    }

    public function broadcastOn(): array
    {
        return [new PrivateChannel('user.'.$this->userId)];
    }

    public function broadcastAs(): string
    {
        return 'ConversationUpdated';
    }

    public function broadcastWith(): array
    {
        return [
            'conversation_id' => $this->conversationId,
            'reason' => $this->reason,
            'unread_count' => $this->unreadCount,
        ];
    }
}
