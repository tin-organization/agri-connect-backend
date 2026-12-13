<?php

namespace Tests\Feature\Listing;

use App\Models\Equipment;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/** POST /equipment/{id}/images (BE-2.4.4). The cases are in ListingImagesTestCase. */
class EquipmentImagesTest extends ListingImagesTestCase
{
    protected function market(): string
    {
        return 'equipment';
    }

    protected function makeListing(User $owner): Model
    {
        return Equipment::create([
            'title' => 'Tractor', 'image_urls' => [self::A, self::B], 'description' => 'A working tractor',
            'category' => 'tractor', 'type' => 'for rent', 'condition' => 'used', 'price' => 50000,
            'location' => 'Gazipur', 'manufacturing_date' => now()->subYears(3), 'user_id' => $owner->id,
        ]);
    }
}
