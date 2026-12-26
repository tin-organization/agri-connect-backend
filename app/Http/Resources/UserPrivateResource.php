<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The authenticated user's own profile. Only return this to the user it describes.
 *
 * The full NID is never returned, not even to its owner: only `nid_masked`
 * ("•••••••••1234") and `has_nid` (BE-1.2).
 */
class UserPrivateResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            'phone_verified' => $this->phone_verified_at !== null,
            'nid_masked' => $this->nidMasked(),
            'has_nid' => $this->hasNid(),
            'division' => $this->division,
            'district' => $this->district,
            'upazila' => $this->upazila,
            'address_line' => $this->address_line,
            'avatar_url' => $this->avatar?->file_url,
            'show_phone_on_listings' => (bool) $this->show_phone_on_listings,
            'profile_complete' => $this->isProfileComplete(),
            'missing_fields' => $this->missingProfileFields(),
            // Admin panel access (BE-9.1, decision AD1): own payload only; `role` stays hidden.
            'is_admin' => $this->isAdmin(),
            'created_at' => $this->created_at,
        ];
    }
}
