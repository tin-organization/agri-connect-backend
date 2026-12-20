<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

/**
 * A new message in a chat (BE-4.4, plan §3.7). Broadcast at once (ShouldBroadcastNow, so
 * QUEUE_CONNECTION=sync adds no queue worker) to both participants on private-conversation.{id}.
 *
 * The payload is the Message API shape without `is_mine`: the same payload goes to both
 * users, and each browser knows who it is (sender_id). Contract: docs/notes/messaging-api.md.
 */
class MessageSent implements ShouldBroadcastNow
{
    use InteractsWithSockets;

    /**
     * @param  array<string, mixed>  $message  MessageResource data without is_mine
     */
    public function __construct(
        public readonly array $message,
        public readonly int $conversationId,
    ) {
    }

    public function broadcastOn(): array
    {
        return [new PrivateChannel('conversation.'.$this->conversationId)];
    }

    public function broadcastAs(): string
    {
        return 'MessageSent';
    }

    public function broadcastWith(): array
    {
        return ['message' => $this->message];
    }
}
