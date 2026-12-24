<?php

namespace Tests\Feature\Moderation;

use App\Models\Conversation;
use App\Models\Equipment;
use App\Models\Message;
use App\Models\Produce;
use App\Models\User;
use App\Models\UserKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * BE-5.3: blocking and suspension enforcement in chats, phone reveal and listing contact
 * (backend plan §3.10, decisions BL1/MOD4).
 */
class BlockingEnforcementTest extends TestCase
{
    use RefreshDatabase;

    /** The one generic refusal for blocked/suspended chats: never says which or who blocked whom. */
    private const UNAVAILABLE = [
        'success' => false,
        'error' => "You can't message this user right now.",
        'message' => "You can't message this user right now.",
        'code' => 'USER_UNAVAILABLE',
    ];

    /** The same answer as a seller who doesn't show a phone number. */
    private const HIDDEN_PHONE = [
        'success' => false,
        'error' => "The seller doesn't show a phone number. Send them a message instead.",
        'message' => "The seller doesn't show a phone number. Send them a message instead.",
        'phone_available' => false,
    ];

    private int $nid = 6000000000;

    private function user(array $attributes = [], bool $chat = true, bool $showPhone = true): User
    {
        $user = User::factory()->completeProfile((string) $this->nid++)->create(array_merge([
            'show_phone_on_listings' => $showPhone,
        ], $attributes));

        if ($chat) {
            UserKey::create(['user_id' => $user->id, 'version' => 1, 'public_key' => 'cHVibGlj']);
        }

        return $user;
    }

    private function produceBy(User $user): Produce
    {
        return Produce::create([
            'title' => 'Rice', 'image_urls' => ['https://example.com/a.jpg'], 'description' => 'Fresh rice',
            'category' => 'grains', 'price' => 50, 'unit' => 'kg', 'available_units_left' => 10,
            'location' => 'Gazipur', 'harvest_date' => now()->subDay(), 'user_id' => $user->id,
        ]);
    }

    private function equipmentBy(User $user): Equipment
    {
        return Equipment::create([
            'title' => 'Tractor', 'image_urls' => ['https://example.com/t.jpg'], 'category' => 'tractor',
            'type' => 'for rent', 'condition' => 'used', 'description' => 'Works well', 'price' => 2000,
            'location' => 'Gazipur', 'manufacturing_date' => now()->subYears(3), 'user_id' => $user->id,
        ]);
    }

    private function chatPayload(User $from, User $to): array
    {
        return [
            'seller_id' => $to->id,
            'keys' => [
                ['user_id' => $from->id, 'wrapped_key' => 'a2V5LWE=', 'user_key_version' => 1],
                ['user_id' => $to->id, 'wrapped_key' => 'a2V5LWI=', 'user_key_version' => 1],
            ],
            'ciphertext' => 'Y2lwaGVy',
            'iv' => 'aXZpdml2aXZpdml2',
            'key_version' => 1,
        ];
    }

    private function messagePayload(): array
    {
        return ['ciphertext' => 'bXNn', 'iv' => 'aXZpdml2aXZpdml2', 'key_version' => 1];
    }

    private function startChat(User $from, User $to): Conversation
    {
        $id = $this->actingAsJwt($from)->postJson('/api/conversations', $this->chatPayload($from, $to))
            ->assertCreated()
            ->json('data.conversation.id');

        return Conversation::findOrFail($id);
    }

    private function block(User $blocker, User $target): void
    {
        $this->actingAsJwt($blocker)->postJson("/api/users/{$target->id}/block")->assertOk();
    }

    public function test_starting_a_chat_is_refused_in_both_directions_when_blocked(): void
    {
        $buyer = $this->user();
        $seller = $this->user();
        $this->block($buyer, $seller);

        // The blocker can't start a chat with the person they blocked.
        $this->actingAsJwt($buyer)->postJson('/api/conversations', $this->chatPayload($buyer, $seller))
            ->assertForbidden()
            ->assertExactJson(self::UNAVAILABLE);
        $this->assertSame(0, Conversation::count());

        // The blocked person gets the same generic refusal (not told they were blocked).
        $buyer2 = $this->user();
        $seller2 = $this->user();
        $this->block($seller2, $buyer2);

        $this->actingAsJwt($buyer2)->postJson('/api/conversations', $this->chatPayload($buyer2, $seller2))
            ->assertForbidden()
            ->assertExactJson(self::UNAVAILABLE);

        $this->actingAsJwt($seller2)->postJson('/api/conversations', $this->chatPayload($seller2, $buyer2))
            ->assertForbidden()
            ->assertExactJson(self::UNAVAILABLE);

        $this->assertSame(0, Conversation::count());
    }

    public function test_sending_in_an_existing_chat_is_refused_in_both_directions_but_history_stays_readable(): void
    {
        $buyer = $this->user();
        $seller = $this->user();
        $conversation = $this->startChat($buyer, $seller);

        $this->block($buyer, $seller);

        $this->actingAsJwt($buyer)->postJson("/api/conversations/{$conversation->id}/messages", $this->messagePayload())
            ->assertForbidden()
            ->assertExactJson(self::UNAVAILABLE);
        $this->actingAsJwt($seller)->postJson("/api/conversations/{$conversation->id}/messages", $this->messagePayload())
            ->assertForbidden()
            ->assertExactJson(self::UNAVAILABLE);

        $this->assertSame(1, Message::where('conversation_id', $conversation->id)->count());

        foreach ([$buyer, $seller] as $participant) {
            $this->actingAsJwt($participant)->getJson("/api/conversations/{$conversation->id}/messages")
                ->assertOk()
                ->assertJsonCount(1, 'data');
            $this->actingAsJwt($participant)->getJson("/api/conversations/{$conversation->id}")
                ->assertOk();
        }
    }

    public function test_a_suspended_user_cannot_be_messaged_and_existing_chat_history_stays_readable(): void
    {
        $buyer = $this->user();
        $seller = $this->user();
        $conversation = $this->startChat($buyer, $seller);

        $seller->forceFill(['suspended_at' => now()])->save();

        $this->actingAsJwt($buyer)->postJson("/api/conversations/{$conversation->id}/messages", $this->messagePayload())
            ->assertForbidden()
            ->assertExactJson(self::UNAVAILABLE);

        // A new chat with a suspended seller gets the same generic refusal.
        $otherBuyer = $this->user();
        $this->actingAsJwt($otherBuyer)->postJson('/api/conversations', $this->chatPayload($otherBuyer, $seller->fresh()))
            ->assertForbidden()
            ->assertExactJson(self::UNAVAILABLE);

        $this->assertSame(1, Message::where('conversation_id', $conversation->id)->count());
        $this->actingAsJwt($buyer)->getJson("/api/conversations/{$conversation->id}/messages")
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_blocked_users_listings_stay_visible_but_uninteractable_in_both_directions(): void
    {
        $seller = $this->user();
        $otherSeller = $this->user();
        $blocker = $this->user();
        $blockedBySeller = $this->user();
        $stranger = $this->user();

        $produce = $this->produceBy($seller);
        $equipment = $this->equipmentBy($seller);
        $otherProduce = $this->produceBy($otherSeller);

        $this->block($blocker, $seller);
        $this->block($seller, $blockedBySeller);

        // Still in the feed, and only the blocked seller's contact is off.
        $feed = $this->actingAsJwt($blocker)->getJson('/api/produces')->assertOk();
        $rows = collect($feed->json('data'))->keyBy('id');
        $this->assertSame(['can_chat' => false, 'phone_available' => false], $rows[$produce->id]['contact']);
        $this->assertSame(['can_chat' => true, 'phone_available' => true], $rows[$otherProduce->id]['contact']);

        foreach ([$blocker, $blockedBySeller] as $viewer) {
            foreach ([['produce', $produce->id, 'produces'], ['equipment', $equipment->id, 'equipment']] as [$type, $id, $market]) {
                $this->actingAsJwt($viewer)->getJson("/api/{$market}/{$id}")
                    ->assertOk()
                    ->assertJsonPath('data.is_owner', false)
                    ->assertJsonPath('data.contact', ['can_chat' => false, 'phone_available' => false]);

                $this->actingAsJwt($viewer)->getJson("/api/listings/{$type}/{$id}/contact")
                    ->assertNotFound()
                    ->assertExactJson(self::HIDDEN_PHONE);
            }
        }

        // An unaffected logged-in user and a guest still get normal contact.
        $this->actingAsJwt($stranger)->getJson("/api/produces/{$produce->id}")
            ->assertOk()
            ->assertJsonPath('data.contact', ['can_chat' => true, 'phone_available' => true]);
        $this->actingAsJwt($stranger)->getJson("/api/listings/produce/{$produce->id}/contact")
            ->assertOk()
            ->assertJsonPath('phone', $seller->phone);

        $this->flushHeaders();
        $this->getJson("/api/produces/{$produce->id}")
            ->assertOk()
            ->assertJsonPath('data.contact', ['can_chat' => true, 'phone_available' => true]);
    }

    public function test_a_suspended_sellers_listings_stay_visible_but_uninteractable(): void
    {
        $seller = $this->user();
        $buyer = $this->user();
        $produce = $this->produceBy($seller);
        $equipment = $this->equipmentBy($seller);

        $seller->forceFill(['suspended_at' => now()])->save();

        // Guests still see the listings, with contact off.
        $feed = $this->getJson('/api/produces')->assertOk();
        $row = collect($feed->json('data'))->firstWhere('id', $produce->id);
        $this->assertNotNull($row);
        $this->assertSame(['can_chat' => false, 'phone_available' => false], $row['contact']);
        $this->getJson("/api/produces/{$produce->id}")
            ->assertOk()
            ->assertJsonPath('data.contact', ['can_chat' => false, 'phone_available' => false]);

        foreach ([['produce', $produce->id, 'produces'], ['equipment', $equipment->id, 'equipment']] as [$type, $id, $market]) {
            $this->flushHeaders();
            $this->actingAsJwt($buyer)->getJson("/api/{$market}/{$id}")
                ->assertOk()
                ->assertJsonPath('data.contact', ['can_chat' => false, 'phone_available' => false]);

            $this->actingAsJwt($buyer)->getJson("/api/listings/{$type}/{$id}/contact")
                ->assertNotFound()
                ->assertExactJson(self::HIDDEN_PHONE);
        }
    }
}
