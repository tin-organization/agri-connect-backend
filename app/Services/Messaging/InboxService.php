<?php

namespace App\Services\Messaging;

use App\Enums\MessageType;
use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\Message;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * What one user sees of their chats (BE-3.5, plan §3.5, §3.12): which messages are visible,
 * unread counts, and the contact list.
 *
 * A message is visible to a user when it is newer than their `cleared_up_to_message_id`
 * ("delete chat") and they haven't hidden it ("delete for me").
 * Unread = visible messages from the other user, newer than `last_read_message_id`, not deleted
 * for everyone. System messages (e.g. "security key changed") are never unread.
 */
class InboxService
{
    /** The user's visible messages in one conversation. */
    public function visibleMessages(Conversation $conversation, User $user): Builder
    {
        $cleared = (int) $this->participant($conversation, $user)?->cleared_up_to_message_id;

        return $conversation->messages()->getQuery()
            ->where('messages.id', '>', $cleared)
            ->whereNotExists(fn (QueryBuilder $q) => $q->from('message_hidden')
                ->whereColumn('message_hidden.message_id', 'messages.id')
                ->where('message_hidden.user_id', $user->id));
    }

    /**
     * The contact list: chats the user hasn't deleted, filtered and searched, pinned first,
     * then by the latest message. `filter`: all (not archived) | buying | selling | archived.
     */
    public function conversations(User $user, ?string $filter, ?string $search): Builder
    {
        $query = Conversation::query()
            ->select('conversations.*')
            ->join('conversation_participants as me', function ($join) use ($user) {
                $join->on('me.conversation_id', '=', 'conversations.id')->where('me.user_id', '=', $user->id);
            })
            ->whereNull('me.deleted_at');

        match ($filter) {
            'archived' => $query->whereNotNull('me.archived_at'),
            'buying' => $query->whereNull('me.archived_at')->where('conversations.buyer_id', $user->id),
            'selling' => $query->whereNull('me.archived_at')->where('conversations.seller_id', $user->id),
            default => $query->whereNull('me.archived_at'),
        };

        if ($search !== null && trim($search) !== '') {
            $like = '%'.addcslashes(mb_strtolower(trim($search)), '\\%_').'%';

            $query->whereExists(fn (QueryBuilder $q) => $q->from('users')
                ->whereRaw('users.id = CASE WHEN conversations.buyer_id = ? THEN conversations.seller_id ELSE conversations.buyer_id END', [$user->id])
                ->whereRaw('LOWER(users.name) LIKE ?', [$like]));
        }

        return $query
            ->orderByRaw('CASE WHEN me.pinned_at IS NULL THEN 1 ELSE 0 END')
            ->orderByDesc('conversations.last_message_at')
            ->orderByDesc('conversations.id');
    }

    /**
     * Load what ConversationResource needs for these conversations, as seen by $user:
     * participants, both users with avatars, the user's keys, unread counts, last visible message.
     */
    public function prepare(Collection $conversations, User $user): Collection
    {
        $conversations->load([
            'participants',
            'buyer.avatar',
            'seller.avatar',
            'keys' => fn ($q) => $q->where('user_id', $user->id)->orderBy('version'),
        ]);

        $unread = $this->unreadCounts($user, $conversations->modelKeys());

        foreach ($conversations as $conversation) {
            $conversation->setAttribute('unread_count', $unread[$conversation->id] ?? 0);
            $conversation->setRelation('lastVisibleMessage', $this->lastVisibleMessage($conversation, $user));
        }

        return $conversations;
    }

    /** @return array<int, int> conversation id => unread count */
    public function unreadCounts(User $user, array $conversationIds): array
    {
        if ($conversationIds === []) {
            return [];
        }

        return $this->unreadQuery($user)
            ->whereIn('messages.conversation_id', $conversationIds)
            ->groupBy('messages.conversation_id')
            ->selectRaw('messages.conversation_id, COUNT(*) as unread')
            ->pluck('unread', 'conversation_id')
            ->map(fn ($count) => (int) $count)
            ->all();
    }

    /** The navbar badge: unread messages in chats the user hasn't deleted or muted. */
    public function totalUnread(User $user): int
    {
        return $this->unreadQuery($user)
            ->whereNull('me.deleted_at')
            ->whereNull('me.muted_at')
            ->count();
    }

    public function participant(Conversation $conversation, User $user): ?ConversationParticipant
    {
        if ($conversation->relationLoaded('participants')) {
            return $conversation->participants->firstWhere('user_id', $user->id);
        }

        return $conversation->participants()->where('user_id', $user->id)->first();
    }

    private function unreadQuery(User $user): QueryBuilder
    {
        return DB::table('messages')
            ->join('conversation_participants as me', function ($join) use ($user) {
                $join->on('me.conversation_id', '=', 'messages.conversation_id')->where('me.user_id', '=', $user->id);
            })
            ->whereNotNull('messages.sender_id')
            ->where('messages.sender_id', '<>', $user->id)
            ->whereNull('messages.deleted_for_everyone_at')
            ->whereRaw('messages.id > COALESCE(me.last_read_message_id, 0)')
            ->whereRaw('messages.id > COALESCE(me.cleared_up_to_message_id, 0)')
            ->whereNotExists(fn (QueryBuilder $q) => $q->from('message_hidden')
                ->whereColumn('message_hidden.message_id', 'messages.id')
                ->where('message_hidden.user_id', $user->id));
    }

    /** The newest visible, non-system message (the contact list's preview line). */
    private function lastVisibleMessage(Conversation $conversation, User $user): ?Message
    {
        return $this->visibleMessages($conversation, $user)
            ->where('type', '<>', MessageType::SYSTEM->value)
            ->with('attachments')
            ->orderByDesc('messages.id')
            ->first();
    }
}
