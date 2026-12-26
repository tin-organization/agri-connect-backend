<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One produce row for GET /api/admin/produces (BE-9.4, backend plan §3.15, decision AD4).
 * The owner is the public user shape (never email/phone); no seller phone in the row.
 * Load `user.avatar` with the listing to avoid per-row queries.
 */
class AdminProduceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'description' => $this->description,
            'category' => $this->category,
            'price' => $this->price,
            'unit' => $this->unit,
            'available_units_left' => (int) $this->available_units_left,
            'location' => $this->location,
            'harvest_date' => $this->harvest_date?->toDateString(),
            'image_urls' => $this->image_urls ?? [],
            'created_at' => $this->created_at?->toIso8601String(),
            'owner' => $this->user ? new UserPublicResource($this->user) : null,
        ];
    }
}
