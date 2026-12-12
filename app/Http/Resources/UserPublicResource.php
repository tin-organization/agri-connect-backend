<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The only shape in which a user is shown to *other* users
 * (listing sellers, blog authors, chat participants).
 * Never add email, phone, NID or address fields here.
 */
class UserPublicResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'avatar_url' => $this->profile_picture_url,
            'member_since' => $this->created_at?->toDateString(),
        ];
    }
}
