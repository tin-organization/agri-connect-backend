<?php

namespace App\Http\Controllers\Concerns;

use App\Exceptions\MessagingException;
use App\Models\Conversation;
use App\Models\Message;
use App\Support\ListingTypes;
use Illuminate\Database\Eloquent\Model;

/**
 * Lookups shared by the messaging controllers: 404 when missing, 403 when the current user
 * isn't one of the two participants (ConversationPolicy).
 */
trait FindsConversations
{
    protected function findConversation(int $id, string $ability = 'view'): Conversation
    {
        $conversation = Conversation::query()->find($id);

        if (! $conversation) {
            throw new MessagingException('Conversation not found.', 404, 'CONVERSATION_NOT_FOUND');
        }

        if (auth()->user()->cannot($ability, $conversation)) {
            throw new MessagingException('You are not part of this conversation.', 403, 'FORBIDDEN');
        }

        return $conversation;
    }

    protected function findMessage(int $id): Message
    {
        $message = Message::query()->find($id);

        if (! $message) {
            throw new MessagingException('Message not found.', 404, 'MESSAGE_NOT_FOUND');
        }

        $this->findConversation($message->conversation_id);

        return $message;
    }

    /** The attached card's listing, or null when none was sent. 422 when it doesn't exist. */
    protected function findListing(?string $type, ?int $id): ?Model
    {
        if ($type === null || $id === null) {
            return null;
        }

        $listing = ListingTypes::find($type, $id);

        if (! $listing) {
            throw new MessagingException('That listing no longer exists.', 422, 'LISTING_NOT_FOUND');
        }

        return $listing;
    }
}
