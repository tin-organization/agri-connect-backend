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
            'nid_masked' => $this->nidMasked(),
            'has_nid' => $this->hasNid(),
            'location' => $this->location,
            'avatar_url' => $this->avatar?->file_url,
            'created_at' => $this->created_at,
        ];
    }
}
