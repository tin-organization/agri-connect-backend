<?php

namespace App\Http\Controllers;

use App\Enums\MessageType;
use App\Exceptions\MessagingException;
use App\Http\Controllers\Concerns\FindsConversations;
use App\Http\Requests\Messaging\DeleteMessageRequest;
use App\Http\Requests\Messaging\EditMessageRequest;
use App\Http\Requests\Messaging\ListMessagesRequest;
use App\Http\Requests\Messaging\MessageChangesRequest;
use App\Http\Requests\Messaging\SendMessageRequest;
use App\Http\Resources\ConversationResource;
use App\Http\Resources\MessageResource;
use App\Models\Message;
use App\Services\Messaging\InboxService;
use App\Services\Messaging\MessageService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;

/**
 * Messages (BE-3.5, plan §3.5). Routes in routes/messaging.php, all behind `user.jwt`.
 * Message pages are returned newest first (owner, 2026-12-13), with `meta.has_more_before`
 * (older messages exist) and `meta.has_more_after` (newer messages exist) for loading more.
 * `GET /conversations/{id}/messages` also returns the thread's `conversation` (SP1, BE-6.2.2),
 * prepared with InboxService::prepareForThread(): its inbox-only fields are null / 0 (SP3).
 */
class MessageController extends Controller
{
    use FindsConversations;

    private const WITH = ['attachments', 'listing'];

    public function __construct(private readonly InboxService $inbox, private readonly MessageService $messages)
    {
    }

    /**
     * GET /conversations/{id}/messages?before=|after=|around=&limit=
     *
     * Pages are newest first. `has_more_*` (BE-6.3.2): the paginated direction is read with
     * `limit + 1` rows, so it needs no extra query; the default newest page needs no `exists`
     * (`has_more_after` is always false); `before`, `after` and `around` run at most one `exists`.
     */
    public function index(int $id, ListMessagesRequest $request): JsonResponse
    {
        $user = auth()->user();
        // Both participants in one query: reused for the visibility check (cleared point) and the folded conversation.
        $conversation = $this->findConversation($id)->loadMissing('participants');
        $participant = $this->inbox->participant($conversation, $user);
        $visible = fn () => $this->inbox->visibleMessages($conversation, $user, $participant);
        $limit = (int) ($request->validated('limit') ?? config('messaging.page_size'));

        if ($before = $request->validated('before')) {
            $rows = $visible()->where('messages.id', '<', $before)->orderByDesc('messages.id')->limit($limit + 1)->get();
            $hasMoreBefore = $rows->count() > $limit;
            $page = $rows->take($limit)->sortByDesc('id')->values();
            $hasMoreAfter = $page->isNotEmpty() && $visible()->where('messages.id', '>', $page->first()->id)->exists();
        } elseif (($after = $request->validated('after')) !== null) {
            $rows = $visible()->where('messages.id', '>', $after)->orderBy('messages.id')->limit($limit + 1)->get();
            $hasMoreAfter = $rows->count() > $limit;
            $page = $rows->take($limit)->sortByDesc('id')->values();
            $hasMoreBefore = $page->isNotEmpty() && $visible()->where('messages.id', '<', $page->last()->id)->exists();
        } elseif ($around = $request->validated('around')) {
            if (! $visible()->whereKey($around)->exists()) {
                throw new MessagingException('Message not found.', 404, 'MESSAGE_NOT_FOUND');
            }

            $newer = intdiv($limit, 2);
            $older = $limit - $newer;
            $olderRows = $visible()->where('messages.id', '<=', $around)->orderByDesc('messages.id')->limit($older + 1)->get();
            $newerRows = $visible()->where('messages.id', '>', $around)->orderBy('messages.id')->limit($newer + 1)->get();
            $hasMoreBefore = $olderRows->count() > $older;
            $hasMoreAfter = $newerRows->count() > $newer;
            $page = $olderRows->take($older)->concat($newerRows->take($newer))->sortByDesc('id')->values();
        } else {
            $rows = $visible()->orderByDesc('messages.id')->limit($limit + 1)->get();
            $hasMoreBefore = $rows->count() > $limit;
            $page = $rows->take($limit)->sortByDesc('id')->values();
            $hasMoreAfter = false; // the newest page has nothing newer
        }

        $this->loadMessageRelations($page);
        $this->inbox->prepareForThread($conversation, $user);

        return response()->json([
            'success' => true,
            'data' => MessageResource::collection($page),
            'meta' => [
                'has_more_before' => $hasMoreBefore,
                'has_more_after' => $hasMoreAfter,
            ],
            'conversation' => new ConversationResource($conversation),
        ]);
    }

    /**
     * GET /conversations/{id}/messages/changes?since= : messages edited or deleted for everyone
     * since then (polling picks up changes to older messages). Use `server_time` as the next `since`.
     */
    public function changes(int $id, MessageChangesRequest $request): JsonResponse
    {
        $serverTime = now();
        $conversation = $this->findConversation($id);
        $user = auth()->user();
        $participant = $this->inbox->participant($conversation, $user);

        $changed = $this->inbox->visibleMessages($conversation, $user, $participant)
            ->where('messages.updated_at', '>=', Carbon::parse($request->validated('since')))
            ->where(fn ($q) => $q->whereNotNull('edited_at')->orWhereNotNull('deleted_for_everyone_at'))
            ->orderBy('messages.updated_at')
            ->limit(config('messaging.changes_limit'))
            ->get();
        $this->loadMessageRelations($changed);

        return response()->json([
            'success' => true,
            'data' => MessageResource::collection($changed),
            'server_time' => $serverTime->toIso8601String(),
        ]);
    }

    /** POST /conversations/{id}/messages (multipart when files are attached). */
    public function store(int $id, SendMessageRequest $request): JsonResponse
    {
        $message = $this->messages->send(
            $this->findConversation($id, 'send'),
            auth()->user(),
            $request->safe()->only(['ciphertext', 'iv', 'key_version']),
            $request->file('files', []),
            $this->findListing($request->validated('listing_type'), $request->validated('listing_id')),
            $request->validated('reply_to_message_id'),
        );

        return response()->json(['success' => true, 'data' => new MessageResource($message->load(self::WITH))], 201);
    }

    /** PATCH /messages/{id}: edit (sender, text, within the edit window). */
    public function update(int $id, EditMessageRequest $request): JsonResponse
    {
        $message = $this->messages->edit($this->findMessage($id), auth()->user(), $request->validated());

        return response()->json(['success' => true, 'data' => new MessageResource($message->load(self::WITH))]);
    }

    /** DELETE /messages/{id}?for=me|everyone */
    public function destroy(int $id, DeleteMessageRequest $request): JsonResponse
    {
        $message = $this->findMessage($id);

        if ($request->validated('for') === 'me') {
            $this->messages->deleteForMe($message, auth()->user());

            return response()->json(['success' => true, 'data' => null]);
        }

        $message = $this->messages->deleteForEveryone($message, auth()->user());

        return response()->json(['success' => true, 'data' => new MessageResource($message->load(self::WITH))]);
    }

    /** GET /messages/unread-count: the navbar badge (muted and deleted chats not counted). */
    public function unreadCount(): JsonResponse
    {
        return response()->json(['success' => true, 'data' => [
            'unread_count' => $this->inbox->totalUnread(auth()->user()),
        ]]);
    }

    /**
     * Eager-load only what these messages use (BE-6.3.3): `attachments` for attachment messages
     * not deleted for everyone, `listing` only when a card message is present. MessageResource
     * always emits `attachments` ([] when the relation isn't loaded) and reads `listing` only
     * for cards, so the JSON shape is the same with fewer queries.
     */
    private function loadMessageRelations(Collection $messages): void
    {
        if ($messages->contains(fn (Message $m) => $m->type === MessageType::ATTACHMENT && ! $m->isDeletedForEveryone())) {
            $messages->load('attachments');
        }

        if ($messages->contains(fn (Message $m) => $m->type !== MessageType::SYSTEM && isset($m->metadata['snapshot']))) {
            $messages->load('listing');
        }
    }
}
