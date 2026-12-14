<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\FindsConversations;
use App\Http\Requests\Messaging\StoreConversationKeysRequest;
use App\Services\Messaging\KeyService;
use Illuminate\Http\JsonResponse;

/**
 * POST /conversations/{id}/keys (BE-3.3.6): renew a conversation's key after one of the
 * two users reset their keys. Either participant may do it.
 */
class ConversationKeyController extends Controller
{
    use FindsConversations;

    public function store(int $id, StoreConversationKeysRequest $request, KeyService $keys): JsonResponse
    {
        $conversation = $this->findConversation($id, 'send');

        $version = $keys->rotateConversationKey($conversation, $request->validated('keys'));

        return response()->json(['success' => true, 'data' => ['version' => $version]], 201);
    }
}
