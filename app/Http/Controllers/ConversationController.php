<?php

namespace App\Http\Controllers;

use App\Exceptions\MessagingException;
use App\Http\Controllers\Concerns\FindsConversations;
use App\Http\Requests\Messaging\ListConversationsRequest;
use App\Http\Requests\Messaging\MarkReadRequest;
use App\Http\Requests\Messaging\StartConversationRequest;
use App\Http\Requests\Messaging\UpdateConversationStateRequest;
use App\Http\Resources\ConversationResource;
use App\Http\Resources\MessageResource;
use App\Models\Conversation;
use App\Models\User;
use App\Services\Messaging\ChatBroadcaster;
use App\Services\Messaging\InboxService;
use App\Services\Messaging\MessageService;
use Illuminate\Http\JsonResponse;

/**
 * Conversations (BE-3.5, plan §3.5). Routes in routes/messaging.php, all behind `user.jwt`.
 * Responses: { success: true, data } (lists add `pagination`); refusals: MessagingException.
 */
class ConversationController extends Controller
{
    use FindsConversations;

    public function __construct(
        private readonly InboxService $inbox,
        private readonly ChatBroadcaster $broadcasts,
    ) {
    }

    /** GET /conversations?search=&filter=&per_page= : the contact list. */
    public function index(ListConversationsRequest $request): JsonResponse
    {
        $user = auth()->user();
        $page = $this->inbox
            ->conversations($user, $request->validated('filter'), $request->validated('search'))
            ->paginate($request->validated('per_page') ?? config('messaging.inbox_per_page'));

        $this->inbox->prepare($page->getCollection(), $user);

        return response()->json([
            'success' => true,
            'data' => ConversationResource::collection($page->getCollection()),
            'pagination' => [
                'current_page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
            ],
        ]);
    }

    /** GET /conversations/with/{userId}: the existing chat with that user, or null. Creates nothing. */
    public function with(int $userId): JsonResponse
    {
        $user = auth()->user();

        if ($userId === $user->id) {
            throw new MessagingException("You can't message yourself.", 422, 'CANNOT_MESSAGE_SELF');
        }

        $conversation = Conversation::between($user, $userId)->first();

        return response()->json([
            'success' => true,
            'data' => $conversation ? $this->resource($conversation) : null,
        ]);
    }

    /** POST /conversations: start a chat with its first message (plan §3.4). */
    public function store(StartConversationRequest $request, MessageService $messages): JsonResponse
    {
        $seller = User::query()->find($request->validated('seller_id'));

        if (! $seller) {
            throw new MessagingException('User not found.', 404, 'USER_NOT_FOUND');
        }

        [$conversation, $message] = $messages->start(
            auth()->user(),
            $seller,
            $request->validated('keys'),
            $request->safe()->only(['ciphertext', 'iv', 'key_version']),
            $request->file('files', []),
            $this->findListing($request->validated('listing_type'), $request->validated('listing_id')),
        );

        return response()->json([
            'success' => true,
            'data' => [
                'conversation' => $this->resource($conversation),
                'message' => new MessageResource($message->load(['attachments', 'listing'])),
            ],
        ], 201);
    }

    /** GET /conversations/{id} */
    public function show(int $id): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->resource($this->findConversation($id))]);
    }

    /** POST /conversations/{id}/read: never moves backwards. */
    public function read(int $id, MarkReadRequest $request): JsonResponse
    {
        $user = auth()->user();
        $conversation = $this->findConversation($id);
        $messageId = (int) $request->validated('last_read_message_id');

        if (! $conversation->messages()->whereKey($messageId)->exists()) {
            throw new MessagingException('That message is not in this conversation.', 422, 'INVALID_MESSAGE');
        }

        $participant = $this->inbox->participant($conversation, $user);

        if ($messageId > (int) $participant->last_read_message_id) {
            $participant->forceFill(['last_read_message_id' => $messageId])->save();
            // Instant read ticks for the other user, and the reader's inbox/unread badge (BE-4.5).
            $this->broadcasts->messagesRead($conversation, $user, $messageId);
        }

        return response()->json(['success' => true, 'data' => [
            'last_read_message_id' => $participant->last_read_message_id,
            'unread_count' => $this->inbox->unreadCounts($user, [$conversation->id])[$conversation->id] ?? 0,
        ]]);
    }

    /** PATCH /conversations/{id}/state: pinned (at most messaging.max_pinned), muted, archived. */
    public function updateState(int $id, UpdateConversationStateRequest $request): JsonResponse
    {
        $user = auth()->user();
        $conversation = $this->findConversation($id);
        $participant = $this->inbox->participant($conversation, $user);
        $state = $request->validated();

        if (($state['pinned'] ?? false) && $participant->pinned_at === null) {
            $max = config('messaging.max_pinned');
            $pinned = $user->conversations()
                ->wherePivotNotNull('pinned_at')
                ->wherePivotNull('deleted_at')
                ->count();

            if ($pinned >= $max) {
                throw new MessagingException("You can pin up to {$max} chats.", 422, 'PIN_LIMIT');
            }
        }

        foreach (['pinned' => 'pinned_at', 'muted' => 'muted_at', 'archived' => 'archived_at'] as $field => $column) {
            if (array_key_exists($field, $state)) {
                $participant->{$column} = $state[$field] ? ($participant->{$column} ?? now()) : null;
            }
        }

        $participant->save();
        // Ordering and the unread total (mute) may have changed for this user's inbox (BE-4.5).
        $this->broadcasts->stateChanged($conversation, $user);

        return response()->json(['success' => true, 'data' => $this->resource($conversation->unsetRelation('participants'))]);
    }

    /** DELETE /conversations/{id}: delete the chat for me (E4). */
    public function destroy(int $id, MessageService $messages): JsonResponse
    {
        $wiped = $messages->clearConversation($this->findConversation($id), auth()->user());

        return response()->json(['success' => true, 'data' => ['wiped' => $wiped]]);
    }

    private function resource(Conversation $conversation): ConversationResource
    {
        $this->inbox->prepare((new Conversation)->newCollection([$conversation]), auth()->user());

        return new ConversationResource($conversation);
    }
}
