<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

/**
 * A message deleted for everyone (BE-4.4, plan §3.7), sent to both participants on
 * private-conversation.{id}. The payload is the deleted message in the Message API shape
 * without `is_mine` (`deleted: true`, content and card null). Contract: docs/notes/messaging-api.md.
 */
class MessageDeleted implements ShouldBroadcastNow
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
        return 'MessageDeleted';
    }

    public function broadcastWith(): array
    {
        return ['message' => $this->message];
    }
}
