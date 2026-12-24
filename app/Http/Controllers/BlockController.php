<?php

namespace App\Http\Controllers;

use App\Exceptions\ModerationException;
use App\Http\Resources\UserPublicResource;
use App\Models\User;
use App\Models\UserBlock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Blocking (BE-5.2, backend plan §3.10, decision BL1). Routes in routes/moderation.php, all `user.jwt`.
 * `blocked_by_me` is only ever returned to the blocker; the blocked side is never told.
 * How blocking stops chats/contact is enforced in BE-5.3.
 */
class BlockController extends Controller
{
    /** GET /blocks: the users I blocked, newest first. */
    public function index(Request $request): JsonResponse
    {
        $default = (int) config('moderation.blocks.per_page');
        $max = (int) config('moderation.blocks.max_per_page');
        $perPage = max(1, min($request->integer('per_page', $default), $max));

        $blocks = UserBlock::query()
            ->where('blocker_id', auth()->id())
            ->with(['blocked' => fn ($query) => $query->with('avatar')])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        return response()->json([
            'success' => true,
            'data' => $blocks->getCollection()->map(fn (UserBlock $block) => array_merge(
                (new UserPublicResource($block->blocked))->resolve($request),
                ['blocked_at' => $block->created_at?->toIso8601String()],
            ))->values()->all(),
            'pagination' => [
                'current_page' => $blocks->currentPage(),
                'per_page' => $blocks->perPage(),
                'total' => $blocks->total(),
                'last_page' => $blocks->lastPage(),
            ],
        ]);
    }

    /** GET /users/{id}/block: `blocked_by_me` for the details pages. */
    public function show(int $id): JsonResponse
    {
        $target = $this->findUser($id);

        return response()->json([
            'success' => true,
            'data' => ['blocked_by_me' => auth()->user()->hasBlocked($target)],
        ]);
    }

    /** POST /users/{id}/block: idempotent. 422 on yourself, 404 for an unknown user. */
    public function store(int $id): JsonResponse
    {
        $me = auth()->user();

        if ($id === $me->id) {
            throw new ModerationException("You can't block yourself.", 422, 'CANNOT_BLOCK_SELF');
        }

        $target = $this->findUser($id);

        UserBlock::firstOrCreate([
            'blocker_id' => $me->id,
            'blocked_id' => $target->id,
        ]);

        return response()->json([
            'success' => true,
            'data' => ['blocked_by_me' => true],
        ]);
    }

    /** DELETE /users/{id}/block: idempotent. */
    public function destroy(int $id): JsonResponse
    {
        $target = $this->findUser($id);

        UserBlock::query()
            ->where('blocker_id', auth()->id())
            ->where('blocked_id', $target->id)
            ->delete();

        return response()->json([
            'success' => true,
            'data' => ['blocked_by_me' => false],
        ]);
    }

    private function findUser(int $id): User
    {
        $user = User::query()->find($id);

        if (! $user) {
            throw new ModerationException('User not found.', 404, 'USER_NOT_FOUND');
        }

        return $user;
    }
}
