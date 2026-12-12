<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The authenticated user's own profile. Only return this to the user it describes.
 *
 * Note: `nid` is still returned in plain text to its owner because the current
 * profile page edits it directly. Phase 1 (BE-1.2 / BE-1.6) replaces it with
 * `nid_masked` once the NID is encrypted and can no longer be changed.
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
            'nid' => $this->nid,
            'location' => $this->location,
            'avatar_url' => $this->profile_picture_url,
            'created_at' => $this->created_at,
        ];
    }
}
