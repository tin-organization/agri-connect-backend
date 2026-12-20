<?php

use App\Models\Conversation;
use Illuminate\Support\Facades\Broadcast;

/*
|--------------------------------------------------------------------------
| Broadcast Channels (BE-4.3, plan §3.7)
|--------------------------------------------------------------------------
|
| Authorised by POST /api/broadcasting/auth (user.jwt). The frontend subscribes through
| Echo/Pusher as private-conversation.{id} and private-user.{id}.
|
*/

// A chat's events (MessageSent, MessageDeleted, MessagesRead, typing client events):
// only the two participants may listen.
Broadcast::channel('conversation.{id}', function ($user, string $id) {
    if (! ctype_digit($id)) {
        return false;
    }

    $conversation = Conversation::find((int) $id);

    return $conversation !== null && $conversation->hasParticipant($user);
});

// One user's own inbox and unread updates (ConversationUpdated): that user only.
Broadcast::channel('user.{id}', function ($user, string $id) {
    return (string) $user->id === $id;
});
