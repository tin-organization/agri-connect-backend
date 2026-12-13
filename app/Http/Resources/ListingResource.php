<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Arr;

/**
 * Shared shape of produce and equipment listings (plan §2, BE-2.1):
 * the listing's own fields, plus
 * - `seller`: the owner as `UserPublicResource` (load `user.avatar` with the listing),
 * - `is_owner`: whether the current user owns it (false for guests; public routes need
 *   `user.jwt.optional` so a logged-in viewer is known),
 * - `contact`: `{ can_chat, phone_available }`. Never the phone number itself; that comes
 *   only from the phone reveal endpoint (BE-2.3).
 */
abstract class ListingResource extends JsonResource
{
    /** Load these with every listing (`with(ListingResource::WITH)` / `load(...)`): one query each, not one per listing. */
    public const WITH = ['user.avatar', 'user.currentKey'];

    public function toArray(Request $request): array
    {
        $isOwner = $request->user() !== null && $this->user_id === $request->user()->id;
        $seller = $this->relationLoaded('user') ? $this->user : null;

        return array_merge(Arr::except(parent::toArray($request), ['user']), [
            'seller' => new UserPublicResource($this->whenLoaded('user')),
            'is_owner' => $isOwner,
            'contact' => [
                // Not your own listing, and the seller has turned on chat (MQ2, BE-3.6.3).
                // Guests get true too; the frontend sends them to login (R7).
                'can_chat' => ! $isOwner && ($seller?->hasChatEnabled() ?? false),
                'phone_available' => $seller?->phoneAvailableOnListings() ?? false,
            ],
        ]);
    }
}
