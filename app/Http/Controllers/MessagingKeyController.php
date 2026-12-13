<?php

namespace App\Http\Controllers;

use App\Exceptions\MessagingException;
use App\Http\Requests\Messaging\ResetKeysRequest;
use App\Http\Requests\Messaging\SetupKeysRequest;
use App\Http\Requests\Messaging\UnlockKeyBackupRequest;
use App\Models\User;
use App\Services\Messaging\KeyService;
use Illuminate\Http\JsonResponse;

/**
 * Messaging keys and the recovery-PIN backup (BE-3.3, plan §3.5, §3.11). Routes in routes/messaging.php.
 * Responses: { success: true, data }. Refusals: MessagingException ({ success: false, error, message, code }).
 */
class MessagingKeyController extends Controller
{
    /** GET /messaging/keys/me */
    public function me(): JsonResponse
    {
        $user = auth()->user()->load(['currentKey', 'keyBackup']);

        return $this->ok([
            'has_keys' => $user->currentKey !== null,
            'version' => $user->currentKey?->version,
            'public_key' => $user->currentKey?->public_key,
            'has_backup' => $user->keyBackup !== null,
            'locked_until' => $user->keyBackup?->isLocked() ? $user->keyBackup->locked_until->toIso8601String() : null,
            // MQ2 (BE-3.6.3): with has_keys false, the frontend prompts users with listings to turn on chat.
            'has_listings' => $user->hasListings(),
        ]);
    }

    /** POST /messaging/keys: turn on chat. */
    public function store(SetupKeysRequest $request, KeyService $keys): JsonResponse
    {
        $key = $keys->setup(auth()->user(), $request->validated());

        return $this->ok(['version' => $key->version, 'public_key' => $key->public_key], 201);
    }

    /** GET /messaging/keys/backup: what the browser needs to turn the PIN into keys. */
    public function backup(): JsonResponse
    {
        $backup = auth()->user()->keyBackup;

        if (! $backup) {
            throw new MessagingException("Chat isn't turned on yet.", 404, 'CHAT_NOT_ENABLED');
        }

        return $this->ok([
            'kdf_salt' => $backup->kdf_salt,
            'kdf_params' => $backup->kdf_params,
            'locked_until' => $backup->isLocked() ? $backup->locked_until->toIso8601String() : null,
        ]);
    }

    /** POST /messaging/keys/backup/unlock */
    public function unlock(UnlockKeyBackupRequest $request, KeyService $keys): JsonResponse
    {
        return $this->ok($keys->unlock(auth()->user(), $request->validated('pin_check')));
    }

    /** POST /messaging/keys/reset: lost PIN. */
    public function reset(ResetKeysRequest $request, KeyService $keys): JsonResponse
    {
        $key = $keys->reset(auth()->user(), $request->validated());

        return $this->ok(['version' => $key->version, 'public_key' => $key->public_key]);
    }

    /** GET /users/{id}/public-key: 404 CHAT_NOT_ENABLED when the user hasn't turned on chat (MQ2). */
    public function publicKey(int $id): JsonResponse
    {
        $user = User::query()->with('currentKey')->find($id);

        if (! $user) {
            throw new MessagingException('User not found.', 404, 'USER_NOT_FOUND');
        }

        if (! $user->currentKey) {
            throw new MessagingException("This user hasn't turned on chat yet.", 404, 'CHAT_NOT_ENABLED');
        }

        return $this->ok([
            'user_id' => $user->id,
            'version' => $user->currentKey->version,
            'public_key' => $user->currentKey->public_key,
        ]);
    }

    private function ok(array $data, int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $data], $status);
    }
}
