<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One equipment row for GET /api/admin/equipment (BE-9.4, backend plan §3.15, decision AD4).
 * The owner is the public user shape (never email/phone); no seller phone in the row.
 * Load `user.avatar` with the listing to avoid per-row queries.
 */
class AdminEquipmentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'description' => $this->description,
            'category' => $this->category,
            'type' => $this->type,
            'condition' => $this->condition,
            'price' => $this->price,
            'location' => $this->location,
            'manufacturing_date' => $this->manufacturing_date?->toDateString(),
            'image_urls' => $this->image_urls ?? [],
            'created_at' => $this->created_at?->toIso8601String(),
            'owner' => $this->user ? new UserPublicResource($this->user) : null,
        ];
    }
}
