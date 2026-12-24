<?php

namespace App\Services\Messaging;

use App\Enums\MessageType;
use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\Message;
use App\Models\User;
use App\Models\UserBlock;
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
    /**
     * The user's visible messages in one conversation. `$participant` is the user's row when the
     * caller already has it (BE-6.3.1), so the same lookup is not repeated for every query.
     */
    public function visibleMessages(Conversation $conversation, User $user, ?ConversationParticipant $participant = null): Builder
    {
        $cleared = (int) ($participant ?? $this->participant($conversation, $user))?->cleared_up_to_message_id;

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
     * participants, the other user with avatar, the user's keys, unread counts, last visible
     * message, latest listing card. Everything is loaded in bulk, whatever the page size.
     */
    public function prepare(Collection $conversations, User $user): Collection
    {
        if ($conversations->isEmpty()) {
            return $conversations;
        }

        $conversations->loadMissing([
            'participants',
            'keys' => fn ($q) => $q->where('user_id', $user->id)->orderBy('version'),
        ]);
        $this->loadOtherUsers($conversations, $user);

        $ids = $conversations->modelKeys();
        $unread = $this->unreadCounts($user, $ids);
        $cards = $this->latestCards($user, $ids);
        $messages = $this->latestVisibleMessages($user, $ids);

        foreach ($conversations as $conversation) {
            $conversation->setAttribute('unread_count', $unread[$conversation->id] ?? 0);
            // Read-only display data, like unread_count: never save a prepared conversation.
            $conversation->setAttribute('latest_card', $cards[$conversation->id] ?? null);
            $conversation->setRelation('lastVisibleMessage', $messages[$conversation->id] ?? null);
        }

        return $conversations;
    }

    /**
     * Conversation details for the open thread (SP1, SP3; BE-6.2.2 / BE-6.2.3): both participants
     * (reusing the query already loaded for message visibility), the other user with avatar and
     * the user's locked keys. The inbox-only fields stay empty — `last_message` null, `latest_card`
     * null, `unread_count` 0 — because the thread never reads them.
     */
    public function prepareForThread(Conversation $conversation, User $user): Conversation
    {
        $conversation->loadMissing([
            'participants',
            'keys' => fn ($q) => $q->where('user_id', $user->id)->orderBy('version'),
        ]);
        $this->loadOtherUsers(new Collection([$conversation]), $user);

        return $conversation;
    }

    /**
     * The other participant of each conversation (never my own side of the chat) with their avatar:
     * one users query (+ one media query when an avatar is set) for any number of conversations.
     * Attached to the `buyer` or `seller` relation ConversationResource reads.
     */
    private function loadOtherUsers(Collection $conversations, User $user): void
    {
        // `blocked_by_me` (BE-5.2, BL1) comes from a subquery in the same users query: no extra
        // round trip, and never from a per-user lookup in ConversationResource.
        $others = User::query()
            ->with('avatar')
            ->addSelect(['blocked_by_me' => UserBlock::query()
                ->selectRaw('1')
                ->whereColumn('user_blocks.blocked_id', 'users.id')
                ->where('user_blocks.blocker_id', $user->id)
                ->limit(1),
            ])
            ->whereIn('id', $conversations->map(fn (Conversation $c) => $c->otherParticipantId($user))->unique()->values()->all())
            ->get()
            ->keyBy('id');

        foreach ($conversations as $conversation) {
            $otherId = $conversation->otherParticipantId($user);
            $conversation->setRelation($conversation->buyer_id === $user->id ? 'seller' : 'buyer', $others->get($otherId));
        }
    }

    /** @return array<int, int> conversation id => unread count */
    public function unreadCounts(User $user, array $conversationIds): array
    {
        if ($conversationIds === []) {
            return [];
        }

        return $this->unreadQuery($user->id)
            ->whereIn('messages.conversation_id', $conversationIds)
            ->groupBy('messages.conversation_id')
            ->selectRaw('messages.conversation_id, COUNT(*) as unread')
            ->pluck('unread', 'conversation_id')
            ->map(fn ($count) => (int) $count)
            ->all();
    }

    /**
     * The navbar badge: unread messages in chats the user hasn't deleted or muted.
     * Also takes a user id, so chat broadcasts can compute it without loading the user (BE-4.5).
     */
    public function totalUnread(User|int $user): int
    {
        $userId = $user instanceof User ? $user->id : $user;

        return $this->unreadQuery($userId)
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

    /**
     * The latest listing card each conversation shows this user (BE-3.9, E22): the newest message
     * with a card that they can still see and that wasn't deleted for everyone. One query for any
     * number of conversations (BE-6.1.3). The frontend skips sending a card that is already the
     * latest one.
     *
     * @return array<int, array{message_id: int, listing_type: string, listing_id: int}> conversation id => card
     */
    public function latestCards(User $user, array $conversationIds): array
    {
        if ($conversationIds === []) {
            return [];
        }

        $latestIds = $this->visibleRowsQuery($user->id)
            ->whereIn('messages.conversation_id', $conversationIds)
            ->whereNotNull('messages.listing_type')
            ->whereNull('messages.deleted_for_everyone_at')
            ->groupBy('messages.conversation_id')
            ->selectRaw('MAX(messages.id) as id');

        return DB::table('messages')
            ->joinSub($latestIds, 'latest', fn ($join) => $join->on('messages.id', '=', 'latest.id'))
            ->get(['messages.id', 'messages.conversation_id', 'messages.listing_type', 'messages.listing_id'])
            ->mapWithKeys(fn ($row) => [(int) $row->conversation_id => [
                'message_id' => (int) $row->id,
                'listing_type' => $row->listing_type,
                'listing_id' => (int) $row->listing_id,
            ]])
            ->all();
    }

    /**
     * The contact list's preview line for each conversation: its newest visible, non-system
     * message (BE-6.1.1). One ranked query plus one attachments load for any number of
     * conversations. Deleted-for-everyone rows are kept (shown as deleted); `listing` is not
     * loaded (so `card.available` stays null in the inbox, as before).
     *
     * @return array<int, Message> conversation id => message
     */
    public function latestVisibleMessages(User $user, array $conversationIds): array
    {
        if ($conversationIds === []) {
            return [];
        }

        $ranked = $this->visibleRowsQuery($user->id)
            ->whereIn('messages.conversation_id', $conversationIds)
            ->where('messages.type', '<>', MessageType::SYSTEM->value)
            ->select('messages.*')
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY messages.conversation_id ORDER BY messages.id DESC) AS rn');

        $rows = DB::query()->fromSub($ranked, 'ranked')->where('rn', 1)->get();

        $messages = new Collection($rows->map(function ($row) {
            $data = (array) $row;
            unset($data['rn']);

            return (new Message)->newFromBuilder($data);
        })->all());
        $messages->load('attachments');

        return $messages->keyBy('conversation_id')->all();
    }

    private function unreadQuery(int $userId): QueryBuilder
    {
        return $this->visibleRowsQuery($userId)
            ->whereNotNull('messages.sender_id')
            ->where('messages.sender_id', '<>', $userId)
            ->whereNull('messages.deleted_for_everyone_at')
            ->whereRaw('messages.id > COALESCE(me.last_read_message_id, 0)');
    }

    /** Message rows the user can see (after their cleared point, not hidden), joined to their participant row as `me`. */
    private function visibleRowsQuery(int $userId): QueryBuilder
    {
        return DB::table('messages')
            ->join('conversation_participants as me', function ($join) use ($userId) {
                $join->on('me.conversation_id', '=', 'messages.conversation_id')->where('me.user_id', '=', $userId);
            })
            ->whereRaw('messages.id > COALESCE(me.cleared_up_to_message_id, 0)')
            ->whereNotExists(fn (QueryBuilder $q) => $q->from('message_hidden')
                ->whereColumn('message_hidden.message_id', 'messages.id')
                ->where('message_hidden.user_id', $userId));
    }

    /** The newest visible, non-system message of one conversation (the contact list's preview line). */
    private function lastVisibleMessage(Conversation $conversation, User $user): ?Message
    {
        return $this->visibleMessages($conversation, $user)
            ->where('type', '<>', MessageType::SYSTEM->value)
            ->with('attachments')
            ->orderByDesc('messages.id')
            ->first();
    }
}
