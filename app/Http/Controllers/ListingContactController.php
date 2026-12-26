<?php

namespace App\Http\Controllers;

use App\Models\ContactReveal;
use App\Support\ListingTypes;
use Illuminate\Http\JsonResponse;

/**
 * Phone reveal (BE-2.3, plan §3.2, decision R7): the only endpoint that returns a seller's
 * phone number. Logged in, complete profile and rate limited (`contact-reveal`); see routes/listings.php.
 */
class ListingContactController extends Controller
{
    public function show(string $type, int $id): JsonResponse
    {
        $listing = ListingTypes::find($type, $id);

        if (! $listing) {
            return $this->error('Listing not found', 404);
        }

        if ($listing->user_id === auth()->id()) {
            return $this->error('This is your own listing', 422);
        }

        $seller = $listing->user;

        // Blocked either way or suspended (BE-5.3): same answer as a hidden phone (decision BL1/MOD4).
        if (! $seller || ! $seller->isContactableBy(auth()->user()) || ! $seller->phoneAvailableOnListings()) {
            return $this->error("The seller doesn't show a phone number. Send them a message instead.", 404, [
                'phone_available' => false,
            ]);
        }

        // BE-9.5 (backend plan §3.15, decision AD5): one row per successful reveal only; no
        // phone number is stored, and repeated successful reveals each add a row.
        ContactReveal::create([
            'viewer_id' => auth()->id(),
            'seller_id' => $seller->id,
            'listing_type' => $type,
            'listing_id' => $listing->id,
        ]);

        return response()->json([
            'success' => true,
            'phone_available' => true,
            'phone' => $seller->phone,
        ]);
    }

    private function error(string $message, int $status, array $extra = []): JsonResponse
    {
        return response()->json(array_merge([
            'success' => false,
            'error' => $message,
            'message' => $message,
        ], $extra), $status);
    }
}
