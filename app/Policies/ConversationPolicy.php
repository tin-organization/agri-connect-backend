<?php

namespace App\Policies;

use App\Models\Conversation;
use App\Models\User;

/**
 * Only the two users in a conversation can read it or write to it (plan §3.5, BE-3.2.1).
 * Blocking (phase 5) will be added to `send`.
 */
class ConversationPolicy
{
    public function view(User $user, Conversation $conversation): bool
    {
        return $conversation->hasParticipant($user);
    }

    public function send(User $user, Conversation $conversation): bool
    {
        return $conversation->hasParticipant($user);
    }
}
