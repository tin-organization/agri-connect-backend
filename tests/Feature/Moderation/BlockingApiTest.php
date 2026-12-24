<?php

namespace Tests\Feature\Moderation;

use App\Models\Conversation;
use App\Models\User;
use App\Models\UserBlock;
use App\Models\UserKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * BE-5.2: blocking table and APIs (backend plan §3.10, decision BL1).
 * How blocking stops messaging/contact comes in BE-5.3.
 */
class BlockingApiTest extends TestCase
{
    use RefreshDatabase;

    private int $nid = 5000000000;

    private function chatUser(array $attributes = []): User
    {
        $user = User::factory()->completeProfile((string) $this->nid++)->create($attributes);
        UserKey::create(['user_id' => $user->id, 'version' => 1, 'public_key' => 'cHVibGlj']);

        return $user;
    }

    private function startChat(User $from, User $to): Conversation
    {
        $response = $this->actingAsJwt($from)->postJson('/api/conversations', [
            'seller_id' => $to->id,
            'keys' => [
                ['user_id' => $from->id, 'wrapped_key' => 'a2V5LWE=', 'user_key_version' => 1],
                ['user_id' => $to->id, 'wrapped_key' => 'a2V5LWI=', 'user_key_version' => 1],
            ],
            'ciphertext' => 'Y2lwaGVy',
            'iv' => 'aXZpdml2aXZpdml2',
            'key_version' => 1,
        ])->assertCreated();

        return Conversation::findOrFail($response->json('data.conversation.id'));
    }

    public function test_guests_cannot_use_the_block_endpoints(): void
    {
        $user = User::factory()->create();

        $this->getJson('/api/blocks')->assertUnauthorized();
        $this->getJson("/api/users/{$user->id}/block")->assertUnauthorized();
        $this->postJson("/api/users/{$user->id}/block")->assertUnauthorized();
        $this->deleteJson("/api/users/{$user->id}/block")->assertUnauthorized();
    }

    public function test_blocking_is_idempotent_and_records_one_row(): void
    {
        $me = User::factory()->create();
        $other = User::factory()->create();

        $this->actingAsJwt($me)->postJson("/api/users/{$other->id}/block")
            ->assertOk()
            ->assertExactJson(['success' => true, 'data' => ['blocked_by_me' => true]]);

        $this->actingAsJwt($me)->postJson("/api/users/{$other->id}/block")
            ->assertOk()
            ->assertJsonPath('data.blocked_by_me', true);

        $this->assertSame(1, UserBlock::where('blocker_id', $me->id)->where('blocked_id', $other->id)->count());
        $this->assertTrue($me->fresh()->hasBlocked($other));
        $this->assertTrue($other->fresh()->isBlockedBy($me));
        $this->assertFalse($other->fresh()->hasBlocked($me));
        $this->assertFalse($me->fresh()->isBlockedBy($other));
        $this->assertSame([$other->id], $me->fresh()->blockedUserIds());
    }

    public function test_a_user_cannot_block_themselves_and_unknown_users_are_404(): void
    {
        $me = User::factory()->create();

        $this->actingAsJwt($me)->postJson("/api/users/{$me->id}/block")
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'CANNOT_BLOCK_SELF');

        $this->actingAsJwt($me)->postJson('/api/users/999999/block')
            ->assertNotFound()
            ->assertJsonPath('code', 'USER_NOT_FOUND');

        $this->actingAsJwt($me)->deleteJson('/api/users/999999/block')
            ->assertNotFound();

        $this->assertSame(0, UserBlock::count());
    }

    public function test_unblocking_is_idempotent_and_leaves_other_blocks_alone(): void
    {
        $me = User::factory()->create();
        $first = User::factory()->create();
        $second = User::factory()->create();

        $this->actingAsJwt($me)->postJson("/api/users/{$first->id}/block")->assertOk();
        $this->actingAsJwt($me)->postJson("/api/users/{$second->id}/block")->assertOk();

        $this->actingAsJwt($me)->deleteJson("/api/users/{$first->id}/block")
            ->assertOk()
            ->assertExactJson(['success' => true, 'data' => ['blocked_by_me' => false]]);

        $this->actingAsJwt($me)->deleteJson("/api/users/{$first->id}/block")
            ->assertOk()
            ->assertJsonPath('data.blocked_by_me', false);

        $this->assertFalse($me->fresh()->hasBlocked($first));
        $this->assertTrue($me->fresh()->hasBlocked($second));
        $this->assertDatabaseMissing('user_blocks', ['blocker_id' => $me->id, 'blocked_id' => $first->id]);
        $this->assertDatabaseHas('user_blocks', ['blocker_id' => $me->id, 'blocked_id' => $second->id]);

        // Deleting a block I don't have also removes nothing someone else made.
        $this->actingAsJwt($second)->postJson("/api/users/{$me->id}/block")->assertOk();
        $this->actingAsJwt($first)->deleteJson("/api/users/{$me->id}/block")->assertOk();
        $this->assertTrue($second->fresh()->hasBlocked($me));
    }

    public function test_block_status_is_only_visible_to_the_blocker(): void
    {
        $blocker = User::factory()->create();
        $blocked = User::factory()->create();

        $this->actingAsJwt($blocker)->getJson("/api/users/{$blocked->id}/block")
            ->assertOk()
            ->assertExactJson(['success' => true, 'data' => ['blocked_by_me' => false]]);

        $this->actingAsJwt($blocker)->postJson("/api/users/{$blocked->id}/block")->assertOk();

        $this->actingAsJwt($blocker)->getJson("/api/users/{$blocked->id}/block")
            ->assertOk()
            ->assertJsonPath('data.blocked_by_me', true);

        // The blocked person is not told about it, and can still block back without an error.
        $this->actingAsJwt($blocked)->getJson("/api/users/{$blocker->id}/block")
            ->assertOk()
            ->assertJsonPath('data.blocked_by_me', false);
        $this->actingAsJwt($blocked)->postJson("/api/users/{$blocker->id}/block")
            ->assertOk()
            ->assertJsonPath('data.blocked_by_me', true);

        // Unknown user is 404; self simply has no block.
        $this->actingAsJwt($blocker)->getJson('/api/users/999999/block')->assertNotFound();
        $this->actingAsJwt($blocker)->getJson("/api/users/{$blocker->id}/block")
            ->assertOk()
            ->assertJsonPath('data.blocked_by_me', false);
    }

    public function test_the_blocked_list_shows_only_my_blocks_newest_first_with_pagination(): void
    {
        $me = User::factory()->create();
        $first = User::factory()->create(['name' => 'First', 'district' => 'Dhaka']);
        $second = User::factory()->create(['name' => 'Second', 'district' => 'Gazipur']);
        $stranger = User::factory()->create(['name' => 'Stranger']);

        $this->actingAsJwt($me)->getJson('/api/blocks')->assertOk()
            ->assertJsonPath('data', [])
            ->assertJsonPath('pagination.total', 0);

        $this->travel(1)->minutes();
        $this->actingAsJwt($me)->postJson("/api/users/{$first->id}/block")->assertOk();
        $this->travel(1)->minutes();
        $this->actingAsJwt($me)->postJson("/api/users/{$second->id}/block")->assertOk();

        // Someone else's blocks (in either direction) don't appear in my list.
        $this->actingAsJwt($stranger)->postJson("/api/users/{$me->id}/block")->assertOk();

        $response = $this->actingAsJwt($me)->getJson('/api/blocks')->assertOk();
        $response->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $second->id)
            ->assertJsonPath('data.0.name', 'Second')
            ->assertJsonPath('data.0.district', 'Gazipur')
            ->assertJsonPath('data.0.avatar_url', null)
            ->assertJsonPath('pagination.current_page', 1)
            ->assertJsonPath('pagination.per_page', 20)
            ->assertJsonPath('pagination.total', 2)
            ->assertJsonPath('pagination.last_page', 1);

        $this->assertNotNull($response->json('data.0.blocked_at'));
        $this->assertSame(
            ['id', 'name', 'avatar_url', 'district', 'member_since', 'blocked_at'],
            array_keys($response->json('data.0')),
        );

        $this->actingAsJwt($me)->getJson('/api/blocks?per_page=1&page=2')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $first->id)
            ->assertJsonPath('pagination.current_page', 2)
            ->assertJsonPath('pagination.per_page', 1)
            ->assertJsonPath('pagination.last_page', 2);

        // per_page is capped by config/moderation.php.
        $this->actingAsJwt($me)->getJson('/api/blocks?per_page=500')->assertOk()
            ->assertJsonPath('pagination.per_page', 50);

        $this->actingAsJwt($me)->getJson('/api/blocks')->assertOk()
            ->assertJsonMissingPath('data.0.email');
    }

    public function test_conversations_carry_blocked_by_me_only_for_the_blocker(): void
    {
        $blocker = $this->chatUser(['name' => 'Blocker']);
        $blocked = $this->chatUser(['name' => 'Blocked']);
        $conversation = $this->startChat($blocked, $blocker);

        $this->actingAsJwt($blocker)->postJson("/api/users/{$blocked->id}/block")->assertOk();

        $this->actingAsJwt($blocker)->getJson('/api/conversations')->assertOk()
            ->assertJsonPath('data.0.id', $conversation->id)
            ->assertJsonPath('data.0.other_user.blocked_by_me', true);

        $this->actingAsJwt($blocked)->getJson('/api/conversations')->assertOk()
            ->assertJsonPath('data.0.other_user.blocked_by_me', false);

        $this->actingAsJwt($blocker)->getJson("/api/conversations/{$conversation->id}")->assertOk()
            ->assertJsonPath('data.other_user.blocked_by_me', true);

        $this->actingAsJwt($blocker)->getJson("/api/conversations/with/{$blocked->id}")->assertOk()
            ->assertJsonPath('data.other_user.blocked_by_me', true);

        $this->actingAsJwt($blocker)->getJson("/api/conversations/{$conversation->id}/messages")->assertOk()
            ->assertJsonPath('conversation.other_user.blocked_by_me', true);

        // The blocked person still sees the chat and is never told.
        $this->actingAsJwt($blocked)->getJson("/api/conversations/{$conversation->id}/messages")->assertOk()
            ->assertJsonPath('conversation.other_user.blocked_by_me', false);

        // Unblocking clears the flag.
        $this->actingAsJwt($blocker)->deleteJson("/api/users/{$blocked->id}/block")->assertOk();
        $this->actingAsJwt($blocker)->getJson('/api/conversations')->assertOk()
            ->assertJsonPath('data.0.other_user.blocked_by_me', false);
    }
}
