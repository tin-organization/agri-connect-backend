<?php

namespace Tests\Feature\Listing;

use App\Models\Produce;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/** POST /produces/{id}/images (BE-2.4). The cases are in ListingImagesTestCase. */
class ProduceImagesTest extends ListingImagesTestCase
{
    protected function market(): string
    {
        return 'produces';
    }

    protected function makeListing(User $owner): Model
    {
        return Produce::create([
            'title' => 'Rice', 'image_urls' => [self::A, self::B], 'description' => 'Fresh rice',
            'category' => 'grains', 'price' => 50, 'unit' => 'kg', 'available_units_left' => 10,
            'location' => 'Gazipur', 'harvest_date' => now()->subDay(), 'user_id' => $owner->id,
        ]);
    }
}
