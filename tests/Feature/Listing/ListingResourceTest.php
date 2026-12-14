<?php

namespace Tests\Feature\Listing;

use App\Models\Equipment;
use App\Models\Produce;
use App\Models\User;
use App\Models\UserKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

/** Listing responses: `seller`, `is_owner`, `contact` (BE-2.1, plan §2). */
class ListingResourceTest extends TestCase
{
    use RefreshDatabase;

    private const SELLER_KEYS = ['id', 'name', 'avatar_url', 'district', 'member_since'];

    /** A seller who has turned on chat (a messaging key), unless $chat is false (MQ2). */
    private function seller(array $attributes = [], bool $chat = true): User
    {
        $user = User::factory()->completeProfile()->create($attributes);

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

    public function test_a_guest_sees_the_seller_and_contact_block_but_never_the_phone(): void
    {
        $seller = $this->seller(['show_phone_on_listings' => true]);
        $produce = $this->produceBy($seller);

        $response = $this->getJson("/api/produces/{$produce->id}")
            ->assertOk()
            ->assertJsonPath('data.seller.id', $seller->id)
            ->assertJsonPath('data.is_owner', false)
            ->assertJsonPath('data.contact', ['can_chat' => true, 'phone_available' => true])
            ->assertJsonMissingPath('data.user');

        $this->assertSame(self::SELLER_KEYS, array_keys($response->json('data.seller')));
        $this->assertStringNotContainsString(substr($seller->phone, 4), $response->getContent());
    }

    public function test_phone_available_needs_the_privacy_switch_and_a_phone(): void
    {
        $hidden = $this->produceBy($this->seller(['show_phone_on_listings' => false]));
        $noPhone = $this->produceBy(User::factory()->create(['show_phone_on_listings' => true]));

        $this->getJson("/api/produces/{$hidden->id}")->assertJsonPath('data.contact.phone_available', false);
        $this->getJson("/api/produces/{$noPhone->id}")->assertJsonPath('data.contact.phone_available', false);
    }

    public function test_the_owner_gets_is_owner_and_cant_chat_with_themselves(): void
    {
        $seller = $this->seller();
        $produce = $this->produceBy($seller);

        $this->actingAsJwt($seller)->getJson("/api/produces/{$produce->id}")
            ->assertOk()
            ->assertJsonPath('data.is_owner', true)
            ->assertJsonPath('data.contact.can_chat', false);
    }

    public function test_another_logged_in_user_is_not_the_owner(): void
    {
        $produce = $this->produceBy($this->seller());

        $this->actingAsJwt(User::factory()->create())->getJson("/api/produces/{$produce->id}")
            ->assertOk()
            ->assertJsonPath('data.is_owner', false)
            ->assertJsonPath('data.contact.can_chat', true);
    }

    public function test_can_chat_is_false_until_the_seller_turns_on_chat(): void
    {
        $seller = $this->seller(['show_phone_on_listings' => true], chat: false);
        $produce = $this->produceBy($seller);
        $equipment = $this->equipmentBy($seller);
        $viewer = User::factory()->create();

        $this->getJson("/api/produces/{$produce->id}")
            ->assertJsonPath('data.contact', ['can_chat' => false, 'phone_available' => true]);
        $this->actingAsJwt($viewer)->getJson("/api/equipment/{$equipment->id}")
            ->assertJsonPath('data.contact.can_chat', false);
        $this->actingAsJwt($viewer)->getJson('/api/produces')
            ->assertJsonPath('data.0.contact.can_chat', false);

        UserKey::create(['user_id' => $seller->id, 'version' => 1, 'public_key' => 'cHVibGlj']);

        $this->actingAsJwt($viewer)->getJson("/api/produces/{$produce->id}")
            ->assertJsonPath('data.contact.can_chat', true);
        $this->actingAsJwt($viewer)->getJson('/api/equipment')
            ->assertJsonPath('data.0.contact.can_chat', true);
    }

    public function test_a_bad_token_on_a_public_route_is_treated_as_a_guest_not_401(): void
    {
        $produce = $this->produceBy($this->seller());

        $this->withHeaders(['Authorization' => 'Bearer not-a-real-token', 'Accept' => 'application/json'])
            ->getJson("/api/produces/{$produce->id}")
            ->assertOk()
            ->assertJsonPath('data.is_owner', false);
    }

    public function test_a_token_from_before_a_password_reset_counts_as_a_guest(): void
    {
        $seller = $this->seller();
        $produce = $this->produceBy($seller);
        $token = JWTAuth::fromUser($seller);

        $seller->forceFill(['password_changed_at' => now()->addMinute()])->save();

        $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
            ->getJson("/api/produces/{$produce->id}")
            ->assertOk()
            ->assertJsonPath('data.is_owner', false)
            ->assertJsonPath('data.contact.can_chat', true);
    }

    public function test_lists_and_my_listings_carry_the_same_fields(): void
    {
        $seller = $this->seller();
        $this->produceBy($seller);
        $this->equipmentBy($seller);

        foreach (['/api/produces', '/api/equipment'] as $url) {
            $this->getJson($url)
                ->assertOk()
                ->assertJsonStructure(['success', 'data' => [['seller' => self::SELLER_KEYS, 'is_owner', 'contact' => ['can_chat', 'phone_available']]], 'pagination'])
                ->assertJsonPath('data.0.is_owner', false)
                ->assertJsonMissingPath('data.0.user');
        }

        foreach (['/api/produces', '/api/equipment', '/api/my-produces', '/api/my-equipment'] as $url) {
            $this->actingAsJwt($seller)->getJson($url)
                ->assertOk()
                ->assertJsonPath('data.0.is_owner', true)
                ->assertJsonPath('data.0.contact.can_chat', false);
        }
    }

    public function test_equipment_details_have_the_same_blocks(): void
    {
        $seller = $this->seller(['show_phone_on_listings' => true]);
        $equipment = $this->equipmentBy($seller);

        $this->getJson("/api/equipment/{$equipment->id}")
            ->assertOk()
            ->assertJsonPath('data.seller.id', $seller->id)
            ->assertJsonPath('data.is_owner', false)
            ->assertJsonPath('data.contact', ['can_chat' => true, 'phone_available' => true]);

        $this->actingAsJwt($seller)->getJson("/api/equipment/{$equipment->id}")
            ->assertJsonPath('data.is_owner', true);
    }
}
