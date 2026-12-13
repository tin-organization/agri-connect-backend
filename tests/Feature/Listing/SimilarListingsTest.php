<?php

namespace Tests\Feature\Listing;

use App\Models\Equipment;
use App\Models\Produce;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** GET /produces/{id}/similar and /equipment/{id}/similar (BE-2.2, plan §2). */
class SimilarListingsTest extends TestCase
{
    use RefreshDatabase;

    private function sellerIn(?string $district): User
    {
        return User::factory()->create(['district' => $district]);
    }

    private function produce(User $user, array $attributes = []): Produce
    {
        return $this->dated(Produce::query(), array_merge([
            'title' => 'Rice', 'image_urls' => ['https://example.com/a.jpg'], 'description' => 'Fresh',
            'category' => 'grains', 'price' => 50, 'unit' => 'kg', 'available_units_left' => 10,
            'location' => 'Somewhere', 'harvest_date' => now()->subDay(), 'user_id' => $user->id,
        ], $attributes));
    }

    private function equipment(User $user, array $attributes = []): Equipment
    {
        return $this->dated(Equipment::query(), array_merge([
            'title' => 'Tractor', 'image_urls' => ['https://example.com/t.jpg'], 'category' => 'tractor',
            'type' => 'for rent', 'condition' => 'used', 'price' => 2000,
            'location' => 'Somewhere', 'manufacturing_date' => now()->subYears(3), 'user_id' => $user->id,
        ], $attributes));
    }

    /** Creates the listing; `created_at` isn't fillable, so it's set separately. */
    private function dated($query, array $attributes)
    {
        $listing = $query->create(\Illuminate\Support\Arr::except($attributes, ['created_at']));
        if (isset($attributes['created_at'])) {
            $listing->forceFill(['created_at' => $attributes['created_at']])->save();
        }

        return $listing;
    }

    private function ids(string $url): array
    {
        return array_column($this->getJson($url)->assertOk()->json('data'), 'id');
    }

    public function test_same_category_only_without_the_listing_itself_or_sold_out_produce(): void
    {
        $seller = $this->sellerIn('Gazipur');
        $listing = $this->produce($seller);
        $match = $this->produce($seller);
        $this->produce($seller, ['category' => 'fruits']);
        $this->produce($seller, ['available_units_left' => 0]);

        $this->assertSame([$match->id], $this->ids("/api/produces/{$listing->id}/similar"));
    }

    public function test_sellers_in_the_same_district_come_first_then_newest(): void
    {
        $listing = $this->produce($this->sellerIn('Gazipur'));

        $farOld = $this->produce($this->sellerIn('Khulna'), ['created_at' => now()->subDays(3)]);
        $farNew = $this->produce($this->sellerIn('Khulna'), ['created_at' => now()->subDay()]);
        $nearOld = $this->produce($this->sellerIn('Gazipur'), ['created_at' => now()->subDays(5)]);
        $nearNew = $this->produce($this->sellerIn('Gazipur'), ['created_at' => now()->subDays(2)]);
        $noDistrict = $this->produce($this->sellerIn(null), ['created_at' => now()]);

        $this->assertSame(
            [$nearNew->id, $nearOld->id, $noDistrict->id, $farNew->id, $farOld->id],
            $this->ids("/api/produces/{$listing->id}/similar"),
        );
    }

    public function test_a_seller_without_a_district_gets_newest_first(): void
    {
        $listing = $this->produce($this->sellerIn(null));
        $old = $this->produce($this->sellerIn('Gazipur'), ['created_at' => now()->subDays(2)]);
        $new = $this->produce($this->sellerIn('Khulna'), ['created_at' => now()->subDay()]);

        $this->assertSame([$new->id, $old->id], $this->ids("/api/produces/{$listing->id}/similar"));
    }

    public function test_at_most_the_configured_number_are_returned(): void
    {
        $seller = $this->sellerIn('Gazipur');
        $listing = $this->produce($seller);
        foreach (range(1, config('marketplace.similar.limit') + 2) as $i) {
            $this->produce($seller);
        }

        $this->assertCount(config('marketplace.similar.limit'), $this->ids("/api/produces/{$listing->id}/similar"));
    }

    public function test_items_use_the_listing_shape_and_know_the_viewer(): void
    {
        $seller = $this->sellerIn('Gazipur');
        $listing = $this->produce($this->sellerIn('Gazipur'));
        $this->produce($seller);

        $this->getJson("/api/produces/{$listing->id}/similar")
            ->assertOk()
            ->assertJsonStructure(['success', 'data' => [['id', 'title', 'seller' => ['id', 'name', 'avatar_url', 'district', 'member_since'], 'is_owner', 'contact']]])
            ->assertJsonPath('data.0.is_owner', false)
            ->assertJsonMissingPath('data.0.user');

        $this->actingAsJwt($seller)->getJson("/api/produces/{$listing->id}/similar")
            ->assertJsonPath('data.0.is_owner', true);
    }

    public function test_equipment_works_the_same_way(): void
    {
        $listing = $this->equipment($this->sellerIn('Gazipur'));
        $far = $this->equipment($this->sellerIn('Khulna'), ['created_at' => now()]);
        $near = $this->equipment($this->sellerIn('Gazipur'), ['created_at' => now()->subDays(3)]);
        $this->equipment($this->sellerIn('Gazipur'), ['category' => 'harvester']);

        $this->assertSame([$near->id, $far->id], $this->ids("/api/equipment/{$listing->id}/similar"));
    }

    public function test_an_unknown_listing_is_404(): void
    {
        $this->getJson('/api/produces/999/similar')->assertNotFound();
        $this->getJson('/api/equipment/999/similar')->assertNotFound();
    }
}
