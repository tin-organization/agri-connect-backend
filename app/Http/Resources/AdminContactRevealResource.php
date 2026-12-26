<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One contact-reveal row for GET /api/admin/contact-reveals (BE-9.5.2, backend plan §3.15,
 * decision AD5). Users are the public shape only; no phone number is stored or returned.
 * Load `viewer.avatar` and `seller.avatar` with the rows to avoid per-row queries.
 */
class AdminContactRevealResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'viewer' => $this->viewer ? new UserPublicResource($this->viewer) : null,
            'seller' => $this->seller ? new UserPublicResource($this->seller) : null,
            'listing_type' => $this->listing_type,
            'listing_id' => (int) $this->listing_id,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
