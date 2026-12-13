<?php

namespace Tests\Feature\Listing;

use App\Models\Equipment;
use App\Models\Produce;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** GET /listings/{type}/{id}/contact (BE-2.3, plan §3.2, decision R7). */
class ContactRevealTest extends TestCase
{
    use RefreshDatabase;

    private function seller(bool $showPhone = true): User
    {
        return User::factory()->completeProfile()->create(['show_phone_on_listings' => $showPhone]);
    }

    private function produceBy(User $user): Produce
    {
        return Produce::create([
            'title' => 'Rice', 'image_urls' => ['https://example.com/a.jpg'], 'description' => 'Fresh',
            'category' => 'grains', 'price' => 50, 'unit' => 'kg', 'available_units_left' => 10,
            'location' => 'Gazipur', 'harvest_date' => now()->subDay(), 'user_id' => $user->id,
        ]);
    }

    private function equipmentBy(User $user): Equipment
    {
        return Equipment::create([
            'title' => 'Tractor', 'image_urls' => ['https://example.com/t.jpg'], 'category' => 'tractor',
            'type' => 'for rent', 'condition' => 'used', 'price' => 2000,
            'location' => 'Gazipur', 'manufacturing_date' => now()->subYears(3), 'user_id' => $user->id,
        ]);
    }

    private function buyer(): User
    {
        return User::factory()->completeProfile()->create();
    }

    public function test_a_buyer_gets_the_phone_when_the_seller_shows_it(): void
    {
        $seller = $this->seller();
        $produce = $this->produceBy($seller);
        $equipment = $this->equipmentBy($seller);

        foreach (["/api/listings/produce/{$produce->id}/contact", "/api/listings/equipment/{$equipment->id}/contact"] as $url) {
            $this->actingAsJwt($this->buyer())->getJson($url)
                ->assertOk()
                ->assertExactJson(['success' => true, 'phone_available' => true, 'phone' => $seller->phone]);
        }
    }

    public function test_a_hidden_phone_is_404_with_phone_available_false(): void
    {
        $produce = $this->produceBy($this->seller(showPhone: false));

        $response = $this->actingAsJwt($this->buyer())->getJson("/api/listings/produce/{$produce->id}/contact")
            ->assertNotFound()
            ->assertJsonPath('success', false)
            ->assertJsonPath('phone_available', false)
            ->assertJsonMissingPath('phone');

        $this->assertStringNotContainsString(substr($produce->user->phone, 4), $response->getContent());
    }

    public function test_a_seller_without_a_phone_is_404_too(): void
    {
        $seller = User::factory()->create(['show_phone_on_listings' => true]);
        $produce = $this->produceBy($seller);

        $this->actingAsJwt($this->buyer())->getJson("/api/listings/produce/{$produce->id}/contact")
            ->assertNotFound()
            ->assertJsonPath('phone_available', false);
    }

    public function test_your_own_listing_is_422(): void
    {
        $seller = $this->seller();
        $produce = $this->produceBy($seller);

        $this->actingAsJwt($seller)->getJson("/api/listings/produce/{$produce->id}/contact")
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonMissingPath('phone');
    }

    public function test_guests_get_401_and_incomplete_profiles_get_403(): void
    {
        $produce = $this->produceBy($this->seller());
        $url = "/api/listings/produce/{$produce->id}/contact";

        $this->getJson($url)->assertUnauthorized();

        $this->actingAsJwt(User::factory()->create())->getJson($url)
            ->assertForbidden()
            ->assertJsonPath('code', 'PROFILE_INCOMPLETE')
            ->assertJsonMissingPath('phone');
    }

    public function test_unknown_types_and_listings_are_404(): void
    {
        $buyer = $this->buyer();

        $this->actingAsJwt($buyer)->getJson('/api/listings/produce/999/contact')->assertNotFound();
        $this->actingAsJwt($buyer)->getJson('/api/listings/blog/1/contact')->assertNotFound();
        $this->actingAsJwt($buyer)->getJson('/api/listings/produce/abc/contact')->assertNotFound();
    }

    public function test_reveals_are_limited_per_user_per_hour(): void
    {
        config(['marketplace.contact_reveal.per_hour' => 3]);
        $produce = $this->produceBy($this->seller());
        $url = "/api/listings/produce/{$produce->id}/contact";
        $buyer = $this->buyer();

        foreach (range(1, 3) as $i) {
            $this->actingAsJwt($buyer)->getJson($url)->assertOk();
        }

        $this->actingAsJwt($buyer)->getJson($url)
            ->assertStatus(429)
            ->assertJsonPath('success', false)
            ->assertJsonMissingPath('phone');

        // Another user has their own allowance
        $this->actingAsJwt($this->buyer())->getJson($url)->assertOk();
    }
}
