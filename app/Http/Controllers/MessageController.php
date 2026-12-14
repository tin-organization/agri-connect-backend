<?php

namespace App\Http\Controllers;

use App\Exceptions\MessagingException;
use App\Http\Controllers\Concerns\FindsConversations;
use App\Http\Requests\Messaging\DeleteMessageRequest;
use App\Http\Requests\Messaging\EditMessageRequest;
use App\Http\Requests\Messaging\ListMessagesRequest;
use App\Http\Requests\Messaging\MessageChangesRequest;
use App\Http\Requests\Messaging\SendMessageRequest;
use App\Http\Resources\MessageResource;
use App\Services\Messaging\InboxService;
use App\Services\Messaging\MessageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;

/**
 * Messages (BE-3.5, plan §3.5). Routes in routes/messaging.php, all behind `user.jwt`.
 * Message pages are returned newest first (owner, 2026-12-13), with `meta.has_more_before`
 * (older messages exist) and `meta.has_more_after` (newer messages exist) for loading more.
 */
class MessageController extends Controller
{
    use FindsConversations;

    private const WITH = ['attachments', 'listing'];

    public function __construct(private readonly InboxService $inbox, private readonly MessageService $messages)
    {
    }

    /** GET /conversations/{id}/messages?before=|after=|around=&limit= */
    public function index(int $id, ListMessagesRequest $request): JsonResponse
    {
        $user = auth()->user();
        $conversation = $this->findConversation($id);
        $visible = fn () => $this->inbox->visibleMessages($conversation, $user)->with(self::WITH);
        $limit = (int) ($request->validated('limit') ?? config('messaging.page_size'));

        if ($before = $request->validated('before')) {
            $page = $visible()->where('messages.id', '<', $before)->orderByDesc('messages.id')->limit($limit)->get();
        } elseif (($after = $request->validated('after')) !== null) {
            $page = $visible()->where('messages.id', '>', $after)->orderBy('messages.id')->limit($limit)->get();
        } elseif ($around = $request->validated('around')) {
            if (! $visible()->whereKey($around)->exists()) {
                throw new MessagingException('Message not found.', 404, 'MESSAGE_NOT_FOUND');
            }

            $newer = intdiv($limit, 2);
            $page = $visible()->where('messages.id', '<=', $around)->orderByDesc('messages.id')->limit($limit - $newer)->get()
                ->concat($visible()->where('messages.id', '>', $around)->orderBy('messages.id')->limit($newer)->get());
        } else {
            $page = $visible()->orderByDesc('messages.id')->limit($limit)->get();
        }

        $page = $page->sortByDesc('id')->values();

        return response()->json([
            'success' => true,
            'data' => MessageResource::collection($page),
            'meta' => [
                'has_more_before' => $page->isNotEmpty() && $visible()->where('messages.id', '<', $page->last()->id)->exists(),
                'has_more_after' => $page->isNotEmpty() && $visible()->where('messages.id', '>', $page->first()->id)->exists(),
            ],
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

        $changed = $this->inbox->visibleMessages($conversation, auth()->user())
            ->with(self::WITH)
            ->where('messages.updated_at', '>=', Carbon::parse($request->validated('since')))
            ->where(fn ($q) => $q->whereNotNull('edited_at')->orWhereNotNull('deleted_for_everyone_at'))
            ->orderBy('messages.updated_at')
            ->limit(config('messaging.changes_limit'))
            ->get();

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
}
