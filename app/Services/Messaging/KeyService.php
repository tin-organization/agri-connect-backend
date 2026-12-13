<?php

namespace App\Services\Messaging;

use App\Enums\MessageType;
use App\Exceptions\MessagingException;
use App\Models\Conversation;
use App\Models\ConversationKey;
use App\Models\KeyBackup;
use App\Models\Message;
use App\Models\User;
use App\Models\UserKey;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

/**
 * Messaging keys and the recovery-PIN backup (backend plan §3.11, decisions E1, E2, MQ1, MQ2).
 *
 * The server never sees a private key or a PIN. It stores:
 *  - the user's public key (user_keys, one row per version);
 *  - the private key as encrypted by the browser with the PIN, encrypted once more here
 *    with a key derived from MESSAGING_BACKUP_KEY ("seal"), so a copy of the database alone
 *    isn't enough to start guessing PINs;
 *  - an HMAC of `pin_check` (also keyed from MESSAGING_BACKUP_KEY) to count wrong attempts.
 */
class KeyService
{
    /** POST /messaging/keys: turn on chat (first key pair, version 1). */
    public function setup(User $user, array $data): UserKey
    {
        if ($user->messagingKeys()->exists()) {
            throw new MessagingException(
                'Chat is already turned on. Unlock it with your PIN, or reset your keys.',
                409,
                'KEYS_EXIST',
            );
        }

        try {
            return DB::transaction(function () use ($user, $data) {
                $key = UserKey::create([
                    'user_id' => $user->id,
                    'version' => 1,
                    'public_key' => $data['public_key'],
                ]);

                KeyBackup::create(['user_id' => $user->id] + $this->backupFields($data));

                return $key;
            });
        } catch (UniqueConstraintViolationException) {
            // Two setup requests at once: the other one won.
            throw new MessagingException('Chat is already turned on.', 409, 'KEYS_EXIST');
        }
    }

    /**
     * POST /messaging/keys/backup/unlock: return the browser-encrypted private key when
     * `pin_check` matches. Wrong attempts are counted; after `pin.max_attempts` the backup
     * is locked for `pin.lock_minutes`, doubling with each lock up to `pin.lock_max_minutes`.
     *
     * @return array{encrypted_private_key: string, version: int, public_key: string}
     */
    public function unlock(User $user, string $pinCheck): array
    {
        // The counters must be saved even when the PIN is wrong, so the transaction
        // returns the outcome and the refusal is thrown after it has committed.
        $outcome = DB::transaction(function () use ($user, $pinCheck) {
            $backup = KeyBackup::query()->whereKey($user->id)->lockForUpdate()->first();

            if (! $backup) {
                return ['status' => 'missing'];
            }

            if ($backup->isLocked()) {
                return ['status' => 'locked', 'backup' => $backup];
            }

            if (hash_equals($backup->pin_check, $this->pinCheckHash($pinCheck))) {
                $backup->forceFill(['failed_attempts' => 0, 'lock_count' => 0, 'locked_until' => null])->save();

                return ['status' => 'ok', 'backup' => $backup];
            }

            $pin = config('messaging.pin');
            $backup->failed_attempts++;

            if ($backup->failed_attempts >= $pin['max_attempts']) {
                $backup->lock_count++;
                $minutes = min($pin['lock_minutes'] * 2 ** ($backup->lock_count - 1), $pin['lock_max_minutes']);
                $backup->locked_until = now()->addMinutes($minutes);
                $backup->failed_attempts = 0;
            }

            $backup->save();

            return ['status' => $backup->isLocked() ? 'locked' : 'wrong', 'backup' => $backup];
        });

        $backup = $outcome['backup'] ?? null;

        return match ($outcome['status']) {
            'ok' => [
                'encrypted_private_key' => $this->open($backup->encrypted_private_key),
                'version' => $user->currentKey()->value('version'),
                'public_key' => $user->currentKey()->value('public_key'),
            ],
            'missing' => throw new MessagingException("Chat isn't turned on yet.", 404, 'CHAT_NOT_ENABLED'),
            'locked' => throw new MessagingException(
                'Too many wrong PINs. Try again later, or reset your keys.',
                423,
                'BACKUP_LOCKED',
                ['locked_until' => $backup->locked_until->toIso8601String()],
            ),
            'wrong' => throw new MessagingException('Wrong PIN.', 422, 'WRONG_PIN', [
                'attempts_left' => config('messaging.pin.max_attempts') - $backup->failed_attempts,
            ]),
        };
    }

    /**
     * POST /messaging/keys/reset (lost PIN): a new key pair (version + 1) and a new backup.
     * The user can no longer read their past messages. Each of their conversations gets a
     * "security key changed" system message, and its key must be renewed (rotateConversationKey).
     */
    public function reset(User $user, array $data): UserKey
    {
        if (! Hash::check($data['password'], $user->password)) {
            throw new MessagingException('The password is incorrect.', 422, 'WRONG_PASSWORD');
        }

        try {
            return DB::transaction(function () use ($user, $data) {
                $backup = KeyBackup::query()->whereKey($user->id)->lockForUpdate()->first();

                if (! $backup) {
                    throw new MessagingException("Chat isn't turned on yet.", 404, 'CHAT_NOT_ENABLED');
                }

                $version = (int) $user->messagingKeys()->max('version') + 1;

                $key = UserKey::create([
                    'user_id' => $user->id,
                    'version' => $version,
                    'public_key' => $data['public_key'],
                ]);

                $backup->forceFill($this->backupFields($data) + [
                    'failed_attempts' => 0,
                    'lock_count' => 0,
                    'locked_until' => null,
                ])->save();

                $user->conversations()->pluck('conversations.id')->each(fn (int $conversationId) => Message::create([
                    'conversation_id' => $conversationId,
                    'sender_id' => null,
                    'type' => MessageType::SYSTEM,
                    'body' => 'Security key changed',
                    'metadata' => ['event' => 'key_changed', 'user_id' => $user->id, 'key_version' => $version],
                ]));

                return $key;
            });
        } catch (UniqueConstraintViolationException) {
            throw new MessagingException('Your keys were just changed. Reload and try again.', 409, 'KEYS_CHANGED');
        }
    }

    /**
     * POST /conversations/{id}/keys: a new conversation key version, locked for both users,
     * allowed only when one of them has a newer key pair than their current conversation key.
     *
     * @param  list<array{user_id: int, wrapped_key: string, user_key_version: int}>  $keys
     * @return int the new version
     */
    public function rotateConversationKey(Conversation $conversation, array $keys): int
    {
        $participantIds = [$conversation->buyer_id, $conversation->seller_id];
        $byUser = $this->checkKeysFor($participantIds, $keys);
        $currentUserKeys = $this->currentVersions($participantIds);

        $current = (int) $conversation->keys()->max('version');

        if ($current === 0) {
            throw new MessagingException('This chat has no keys yet.', 409, 'NO_CONVERSATION_KEY');
        }

        $latest = $conversation->keys()->where('version', $current)->pluck('user_key_version', 'user_id');
        $outdated = collect($participantIds)->contains(
            fn (int $userId) => (int) ($latest[$userId] ?? 0) < (int) ($currentUserKeys[$userId] ?? 0)
        );

        if (! $outdated) {
            throw new MessagingException('The chat keys are already up to date.', 409, 'KEYS_UP_TO_DATE');
        }

        try {
            DB::transaction(function () use ($conversation, $byUser, $current) {
                foreach ($byUser as $userId => $key) {
                    ConversationKey::create([
                        'conversation_id' => $conversation->id,
                        'user_id' => $userId,
                        'version' => $current + 1,
                        'wrapped_key' => $key['wrapped_key'],
                        'user_key_version' => (int) $key['user_key_version'],
                    ]);
                }
            });
        } catch (UniqueConstraintViolationException) {
            // The other participant renewed the key at the same moment.
            throw new MessagingException('The chat keys were just renewed. Reload and try again.', 409, 'KEYS_CHANGED');
        }

        return $current + 1;
    }

    /**
     * Locked conversation keys sent by the browser must be exactly one per participant, each
     * locked with that user's current key pair (BE-3.3.6, BE-3.5.2).
     *
     * @param  list<int>  $participantIds
     * @param  list<array{user_id: int, wrapped_key: string, user_key_version: int}>  $keys
     * @return \Illuminate\Support\Collection<int, array> the keys by user id
     */
    public function checkKeysFor(array $participantIds, array $keys): \Illuminate\Support\Collection
    {
        $byUser = collect($keys)->keyBy(fn (array $key) => (int) $key['user_id']);

        if ($byUser->keys()->sort()->values()->all() !== collect($participantIds)->sort()->values()->all()) {
            throw new MessagingException('Send one key for each of the two people in the chat.', 422, 'INVALID_KEYS');
        }

        $current = $this->currentVersions($participantIds);

        foreach ($byUser as $userId => $key) {
            if ((int) ($current[$userId] ?? 0) !== (int) $key['user_key_version']) {
                throw new MessagingException(
                    "A key doesn't match the person's current key. Reload and try again.",
                    422,
                    'KEY_VERSION_MISMATCH',
                );
            }
        }

        return $byUser;
    }

    /** @return \Illuminate\Support\Collection<int, int> user id => current key version */
    private function currentVersions(array $userIds): \Illuminate\Support\Collection
    {
        return UserKey::query()
            ->whereIn('user_id', $userIds)
            ->selectRaw('user_id, max(version) as version')
            ->groupBy('user_id')
            ->pluck('version', 'user_id');
    }

    /** The stored backup columns for setup and reset. */
    private function backupFields(array $data): array
    {
        return [
            'encrypted_private_key' => $this->seal($data['encrypted_private_key']),
            'kdf_salt' => $data['kdf_salt'],
            'kdf_params' => $data['kdf_params'],
            'pin_check' => $this->pinCheckHash($data['pin_check']),
        ];
    }

    private function seal(string $browserEncrypted): string
    {
        return $this->encrypter()->encryptString($browserEncrypted);
    }

    private function open(string $sealed): string
    {
        return $this->encrypter()->decryptString($sealed);
    }

    private function pinCheckHash(string $pinCheck): string
    {
        return hash_hmac('sha256', $pinCheck, $this->subKey('pin-check'));
    }

    private function encrypter(): Encrypter
    {
        return new Encrypter($this->subKey('backup-seal'), 'aes-256-gcm');
    }

    /** Separate 32-byte keys for each purpose, derived from MESSAGING_BACKUP_KEY. */
    private function subKey(string $purpose): string
    {
        return hash_hmac('sha256', 'agriconnect-messaging:'.$purpose, $this->masterKey(), true);
    }

    /** MESSAGING_BACKUP_KEY: 32 bytes, base64, with or without the "base64:" prefix. */
    private function masterKey(): string
    {
        $value = (string) config('messaging.backup_key');
        $raw = base64_decode(preg_replace('/^base64:/', '', trim($value)), true);

        if ($raw === false || strlen($raw) !== 32) {
            throw new RuntimeException('MESSAGING_BACKUP_KEY is missing or not a 32-byte base64 key. See .env.example.');
        }

        return $raw;
    }
}
