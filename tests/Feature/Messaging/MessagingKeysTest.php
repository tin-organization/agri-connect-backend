<?php

namespace Tests\Feature\Messaging;

use App\Models\Conversation;
use App\Models\ConversationKey;
use App\Models\ConversationParticipant;
use App\Models\KeyBackup;
use App\Models\Message;
use App\Models\User;
use App\Models\UserKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * BE-3.3: messaging keys, the recovery-PIN backup and conversation key renewal (plan §3.11).
 */
class MessagingKeysTest extends TestCase
{
    use RefreshDatabase;

    private const PIN_CHECK = 'cGluLWNoZWNrLWZvci10ZXN0cy0wMTIzNDU2Nzg5YWI=';

    private const WRONG_PIN_CHECK = 'd3JvbmctcGluLWNoZWNrLTAxMjM0NTY3ODlhYmNkZWY=';

    private function keyData(string $publicKey = 'cHVibGljLWtleS0x', string $pinCheck = self::PIN_CHECK): array
    {
        return [
            'public_key' => $publicKey,
            'encrypted_private_key' => base64_encode('browser-encrypted-private-key'),
            'kdf_salt' => base64_encode('sixteen-byte-slt'),
            'kdf_params' => ['algorithm' => 'PBKDF2', 'hash' => 'SHA-256', 'iterations' => 600000],
            'pin_check' => $pinCheck,
        ];
    }

    private function withKeys(?User $user = null): User
    {
        $user ??= User::factory()->create();
        $this->actingAsJwt($user)->postJson('/api/messaging/keys', $this->keyData())->assertCreated();

        return $user;
    }

    private function conversationWithKeys(User $a, User $b): Conversation
    {
        $conversation = Conversation::create([
            'buyer_id' => $a->id, 'seller_id' => $b->id, 'pair_key' => Conversation::pairKey($a->id, $b->id),
        ]);

        foreach ([$a, $b] as $user) {
            ConversationParticipant::create(['conversation_id' => $conversation->id, 'user_id' => $user->id]);
            ConversationKey::create([
                'conversation_id' => $conversation->id, 'user_id' => $user->id, 'version' => 1,
                'wrapped_key' => 'd3JhcHBlZA==', 'user_key_version' => 1,
            ]);
        }

        return $conversation;
    }

    private function unlock(User $user, string $pinCheck)
    {
        return $this->actingAsJwt($user)->postJson('/api/messaging/keys/backup/unlock', ['pin_check' => $pinCheck]);
    }

    public function test_guests_are_rejected(): void
    {
        $this->postJson('/api/messaging/keys', $this->keyData())->assertUnauthorized();
        $this->getJson('/api/users/1/public-key')->assertUnauthorized();
    }

    public function test_setup_stores_the_public_key_and_a_sealed_backup(): void
    {
        $user = User::factory()->create();

        $this->actingAsJwt($user)->getJson('/api/messaging/keys/me')
            ->assertOk()->assertJsonPath('data.has_keys', false)->assertJsonPath('data.has_backup', false);

        $this->actingAsJwt($user)->postJson('/api/messaging/keys', $this->keyData())
            ->assertCreated()->assertJsonPath('data.version', 1);

        $backup = KeyBackup::find($user->id);
        $this->assertNotSame(base64_encode('browser-encrypted-private-key'), $backup->encrypted_private_key);
        $this->assertNotSame(self::PIN_CHECK, $backup->pin_check);

        $this->actingAsJwt($user)->getJson('/api/messaging/keys/me')
            ->assertOk()
            ->assertJsonPath('data.has_keys', true)
            ->assertJsonPath('data.version', 1)
            ->assertJsonPath('data.public_key', 'cHVibGljLWtleS0x')
            ->assertJsonPath('data.has_backup', true)
            ->assertJsonPath('data.locked_until', null);

        $this->actingAsJwt($user)->getJson('/api/messaging/keys/backup')
            ->assertOk()
            ->assertJsonPath('data.kdf_salt', base64_encode('sixteen-byte-slt'))
            ->assertJsonPath('data.kdf_params.iterations', 600000)
            ->assertJsonMissingPath('data.encrypted_private_key')
            ->assertJsonMissingPath('data.pin_check');
    }

    public function test_setup_twice_is_a_conflict(): void
    {
        $user = $this->withKeys();

        $this->actingAsJwt($user)->postJson('/api/messaging/keys', $this->keyData())
            ->assertStatus(409)->assertJsonPath('code', 'KEYS_EXIST');
        $this->assertSame(1, UserKey::count());
    }

    public function test_setup_validates_the_key_material(): void
    {
        $user = User::factory()->create();

        $this->actingAsJwt($user)->postJson('/api/messaging/keys', ['public_key' => 'not base64!'] + $this->keyData())
            ->assertStatus(422)->assertJsonValidationErrors('public_key');

        $weak = $this->keyData();
        $weak['kdf_params']['iterations'] = 1000;
        $this->actingAsJwt($user)->postJson('/api/messaging/keys', $weak)
            ->assertStatus(422)->assertJsonValidationErrors('kdf_params.iterations');

        $extra = $this->keyData();
        $extra['kdf_params']['other'] = 'x';
        $this->actingAsJwt($user)->postJson('/api/messaging/keys', $extra)
            ->assertStatus(422)->assertJsonValidationErrors('kdf_params');

        $this->assertSame(0, UserKey::count());
    }

    public function test_unlock_with_the_right_pin_check_returns_the_browser_encrypted_key(): void
    {
        $user = $this->withKeys();

        $this->unlock($user, self::PIN_CHECK)
            ->assertOk()
            ->assertJsonPath('data.encrypted_private_key', base64_encode('browser-encrypted-private-key'))
            ->assertJsonPath('data.version', 1)
            ->assertJsonPath('data.public_key', 'cHVibGljLWtleS0x');
    }

    public function test_wrong_pins_lock_the_backup_with_doubling_up_to_24_hours(): void
    {
        $user = $this->withKeys();

        foreach ([4, 3, 2, 1] as $left) {
            $this->unlock($user, self::WRONG_PIN_CHECK)
                ->assertStatus(422)->assertJsonPath('code', 'WRONG_PIN')->assertJsonPath('attempts_left', $left);
        }

        $this->unlock($user, self::WRONG_PIN_CHECK)->assertStatus(423)->assertJsonPath('code', 'BACKUP_LOCKED');
        $this->assertEqualsWithDelta(60, now()->diffInMinutes(KeyBackup::find($user->id)->locked_until), 1);

        // While locked, even the right PIN is refused.
        $this->unlock($user, self::PIN_CHECK)->assertStatus(423);
        $this->assertNotNull($this->actingAsJwt($user)->getJson('/api/messaging/keys/me')->json('data.locked_until'));

        // Locks 2–6: 2 h, 4 h, 8 h, 16 h, then capped at 24 h.
        foreach ([120, 240, 480, 960, 1440, 1440] as $minutes) {
            $this->travel(25)->hours();
            foreach (range(1, 5) as $attempt) {
                $this->unlock($user, self::WRONG_PIN_CHECK);
            }
            $this->assertEqualsWithDelta($minutes, now()->diffInMinutes(KeyBackup::find($user->id)->locked_until), 1);
        }

        // After the lock, the right PIN works and resets the counters.
        $this->travel(25)->hours();
        $this->unlock($user, self::PIN_CHECK)->assertOk();
        $backup = KeyBackup::find($user->id);
        $this->assertSame([0, 0, null], [$backup->failed_attempts, $backup->lock_count, $backup->locked_until]);
    }

    public function test_unlock_without_keys_is_not_found(): void
    {
        $this->unlock(User::factory()->create(), self::PIN_CHECK)
            ->assertNotFound()->assertJsonPath('code', 'CHAT_NOT_ENABLED');
    }

    public function test_reset_needs_the_password_and_starts_a_new_key_version(): void
    {
        [$user, $other] = User::factory()->count(2)->create(['password' => bcrypt('secret-pass')]);
        $this->withKeys($user);
        $this->withKeys($other);
        $conversation = $this->conversationWithKeys($user, $other);

        $reset = $this->keyData('cHVibGljLWtleS0y', self::WRONG_PIN_CHECK);

        $this->actingAsJwt($user)->postJson('/api/messaging/keys/reset', $reset + ['password' => 'wrong'])
            ->assertStatus(422)->assertJsonPath('code', 'WRONG_PASSWORD');
        $this->assertSame(1, $user->messagingKeys()->count());

        $this->actingAsJwt($user)->postJson('/api/messaging/keys/reset', $reset + ['password' => 'secret-pass'])
            ->assertOk()->assertJsonPath('data.version', 2);

        $this->assertSame('cHVibGljLWtleS0y', $user->fresh()->currentKey->public_key);
        $this->unlock($user, self::PIN_CHECK)->assertStatus(422);
        $this->unlock($user, self::WRONG_PIN_CHECK)->assertOk()->assertJsonPath('data.version', 2);

        $system = Message::where('conversation_id', $conversation->id)->sole();
        $this->assertSame('system', $system->type->value);
        $this->assertNull($system->sender_id);
        $this->assertSame(['event' => 'key_changed', 'user_id' => $user->id, 'key_version' => 2], $system->metadata);
    }

    public function test_reset_without_keys_is_not_found(): void
    {
        $user = User::factory()->create(['password' => bcrypt('secret-pass')]);

        $this->actingAsJwt($user)->postJson('/api/messaging/keys/reset', $this->keyData() + ['password' => 'secret-pass'])
            ->assertNotFound()->assertJsonPath('code', 'CHAT_NOT_ENABLED');
    }

    public function test_public_key_of_another_user(): void
    {
        $viewer = User::factory()->create();
        $withKeys = $this->withKeys();
        $without = User::factory()->create();

        $this->actingAsJwt($viewer)->getJson("/api/users/{$withKeys->id}/public-key")
            ->assertOk()
            ->assertExactJson(['success' => true, 'data' => [
                'user_id' => $withKeys->id, 'version' => 1, 'public_key' => 'cHVibGljLWtleS0x',
            ]]);

        $this->actingAsJwt($viewer)->getJson("/api/users/{$without->id}/public-key")
            ->assertNotFound()->assertJsonPath('code', 'CHAT_NOT_ENABLED');
        $this->actingAsJwt($viewer)->getJson('/api/users/999999/public-key')
            ->assertNotFound()->assertJsonPath('code', 'USER_NOT_FOUND');
    }

    public function test_conversation_key_is_renewed_only_after_a_reset(): void
    {
        [$a, $b, $stranger] = User::factory()->count(3)->create(['password' => bcrypt('secret-pass')]);
        $this->withKeys($a);
        $this->withKeys($b);
        $conversation = $this->conversationWithKeys($a, $b);

        $keys = fn (int $aVersion) => ['keys' => [
            ['user_id' => $a->id, 'wrapped_key' => 'bmV3LWE=', 'user_key_version' => $aVersion],
            ['user_id' => $b->id, 'wrapped_key' => 'bmV3LWI=', 'user_key_version' => 1],
        ]];
        $url = "/api/conversations/{$conversation->id}/keys";

        $this->actingAsJwt($stranger)->postJson($url, $keys(1))->assertForbidden();
        $this->actingAsJwt($a)->postJson($url, $keys(1))->assertStatus(409)->assertJsonPath('code', 'KEYS_UP_TO_DATE');

        $this->actingAsJwt($a)->postJson('/api/messaging/keys/reset', $this->keyData('cHVibGljLWtleS0y') + ['password' => 'secret-pass'])
            ->assertOk();

        $this->actingAsJwt($b)->postJson($url, $keys(1))->assertStatus(422)->assertJsonPath('code', 'KEY_VERSION_MISMATCH');
        $this->actingAsJwt($b)->postJson($url, ['keys' => [$keys(2)['keys'][0], $keys(2)['keys'][0]]])->assertStatus(422);

        $this->actingAsJwt($b)->postJson($url, $keys(2))->assertCreated()->assertJsonPath('data.version', 2);
        $this->assertSame(4, ConversationKey::count());

        $this->actingAsJwt($a)->postJson($url, $keys(2))->assertStatus(409)->assertJsonPath('code', 'KEYS_UP_TO_DATE');
        $this->actingAsJwt($a)->postJson('/api/conversations/999999/keys', $keys(2))->assertNotFound();
    }
}
