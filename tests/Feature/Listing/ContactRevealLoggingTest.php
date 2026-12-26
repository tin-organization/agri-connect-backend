<?php

namespace Tests\Feature\Listing;

use App\Models\ContactReveal;
use App\Models\Equipment;
use App\Models\Produce;
use App\Models\User;
use App\Models\UserBlock;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * BE-9.5.1: logging phone reveals (backend plan §3.15, decision AD5).
 * One contact_reveals row per successful GET /listings/{type}/{id}/contact only; error paths
 * (own 422, hidden/no phone/blocked/suspended/unknown 404, incomplete 403, guest 401) insert
 * nothing; no phone number is stored; repeated successful reveals each add a row.
 */
class ContactRevealLoggingTest extends TestCase
{
    use RefreshDatabase;

    private int $nid = 7400000000;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function user(array $attributes = [], bool $complete = true): User
    {
        $factory = $complete
            ? User::factory()->completeProfile((string) $this->nid++)
            : User::factory();

        return $factory->create(array_merge(['show_phone_on_listings' => true], $attributes));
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

    public function test_a_successful_produce_and_equipment_reveal_each_log_a_row_without_the_phone(): void
    {
        Carbon::setTestNow('2026-12-26 12:00:00');
        $seller = $this->user();
        $buyer = $this->user();
        $produce = $this->produceBy($seller);
        $equipment = $this->equipmentBy($seller);

        $this->actingAsJwt($buyer)->getJson("/api/listings/produce/{$produce->id}/contact")
            ->assertOk()
            ->assertJsonPath('phone', $seller->phone);
        $this->actingAsJwt($buyer)->getJson("/api/listings/equipment/{$equipment->id}/contact")
            ->assertOk()
            ->assertJsonPath('phone', $seller->phone);

        $this->assertSame(2, ContactReveal::count());

        $first = ContactReveal::query()->where('listing_type', 'produce')->firstOrFail();
        $this->assertSame($buyer->id, $first->viewer_id);
        $this->assertSame($seller->id, $first->seller_id);
        $this->assertSame('produce', $first->listing_type);
        $this->assertSame($produce->id, $first->listing_id);
        $this->assertSame('2026-12-26 12:00:00', $first->created_at->toDateTimeString());

        $second = ContactReveal::query()->where('listing_type', 'equipment')->firstOrFail();
        $this->assertSame($buyer->id, $second->viewer_id);
        $this->assertSame($seller->id, $second->seller_id);
        $this->assertSame('equipment', $second->listing_type);
        $this->assertSame($equipment->id, $second->listing_id);
        $this->assertSame('2026-12-26 12:00:00', $second->created_at->toDateTimeString());

        // No phone number is stored in the log at all.
        $this->assertSame(
            ['id', 'viewer_id', 'seller_id', 'listing_type', 'listing_id', 'created_at'],
            Schema::getColumnListing('contact_reveals'),
        );
        $this->assertNotContains($seller->phone, array_map('strval', $first->getAttributes()));
        $this->assertNotContains($seller->phone, array_map('strval', $second->getAttributes()));
    }

    public function test_repeated_successful_reveals_each_add_a_row(): void
    {
        $seller = $this->user();
        $buyer = $this->user();
        $produce = $this->produceBy($seller);

        foreach (range(1, 3) as $i) {
            $this->actingAsJwt($buyer)->getJson("/api/listings/produce/{$produce->id}/contact")
                ->assertOk()
                ->assertJsonPath('phone', $seller->phone);
        }

        $this->assertSame(3, ContactReveal::count());
        $this->assertSame(3, ContactReveal::query()
            ->where('viewer_id', $buyer->id)
            ->where('seller_id', $seller->id)
            ->where('listing_type', 'produce')
            ->where('listing_id', $produce->id)
            ->count());
    }

    public function test_error_paths_insert_no_reveal_rows(): void
    {
        $seller = $this->user();
        $buyer = $this->user();
        $produce = $this->produceBy($seller);
        $url = "/api/listings/produce/{$produce->id}/contact";

        // Own listing (422).
        $this->actingAsJwt($seller)->getJson($url)->assertUnprocessable();
        $this->assertSame(0, ContactReveal::count());

        // Hidden phone (404).
        $hidden = $this->user(['show_phone_on_listings' => false]);
        $hiddenProduce = $this->produceBy($hidden);
        $this->actingAsJwt($buyer)->getJson("/api/listings/produce/{$hiddenProduce->id}/contact")->assertNotFound();
        $this->assertSame(0, ContactReveal::count());

        // Seller without a phone (404).
        $noPhone = User::factory()->create(['show_phone_on_listings' => true]);
        $noPhoneProduce = $this->produceBy($noPhone);
        $this->actingAsJwt($buyer)->getJson("/api/listings/produce/{$noPhoneProduce->id}/contact")->assertNotFound();

        // Unknown listing and type (404).
        $this->actingAsJwt($buyer)->getJson('/api/listings/produce/999999/contact')->assertNotFound();
        $this->actingAsJwt($buyer)->getJson('/api/listings/blog/1/contact')->assertNotFound();

        // Incomplete profile (403) and guest (401).
        $incomplete = $this->user([], complete: false);
        $this->actingAsJwt($incomplete)->getJson($url)
            ->assertForbidden()
            ->assertJsonPath('code', 'PROFILE_INCOMPLETE');
        $this->flushHeaders();
        $this->getJson($url)->assertUnauthorized();

        // Blocked in either direction (404).
        $blockedBuyer = $this->user();
        UserBlock::create(['blocker_id' => $seller->id, 'blocked_id' => $blockedBuyer->id]);
        $this->actingAsJwt($blockedBuyer)->getJson($url)->assertNotFound();

        $blockerBuyer = $this->user();
        UserBlock::create(['blocker_id' => $blockerBuyer->id, 'blocked_id' => $seller->id]);
        $this->actingAsJwt($blockerBuyer)->getJson($url)->assertNotFound();

        // Suspended seller (404).
        $suspendedSeller = User::factory()->completeProfile((string) $this->nid++)->suspended()->create([
            'show_phone_on_listings' => true,
        ]);
        $suspendedProduce = $this->produceBy($suspendedSeller);
        $this->actingAsJwt($buyer)->getJson("/api/listings/produce/{$suspendedProduce->id}/contact")->assertNotFound();

        // Suspended viewer: refused by user.jwt before the controller runs.
        $suspendedViewer = $this->user();
        $suspendedViewer->forceFill(['suspended_at' => now()])->save();
        $this->actingAsJwt($suspendedViewer)->getJson($url)
            ->assertForbidden()
            ->assertJsonPath('code', 'ACCOUNT_SUSPENDED');

        $this->assertSame(0, ContactReveal::count());
    }
}
