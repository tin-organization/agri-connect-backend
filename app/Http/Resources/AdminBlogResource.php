<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One blog row for GET /api/admin/blog (BE-9.4, backend plan §3.15, decision AD4).
 * The owner is the public user shape (never email/phone). Load `user.avatar` with the post.
 */
class AdminBlogResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'description' => $this->description,
            'category' => $this->category,
            'image_url' => $this->image_url,
            'blogger_name' => $this->blogger_name,
            'created_at' => $this->created_at?->toIso8601String(),
            'owner' => $this->user ? new UserPublicResource($this->user) : null,
        ];
    }
}
