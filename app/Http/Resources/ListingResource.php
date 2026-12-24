<?php

namespace App\Http\Resources;

use App\Models\User;
use App\Models\UserBlock;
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
        $viewer = $request->user();
        $isOwner = $viewer !== null && $this->user_id === $viewer->id;
        $seller = $this->relationLoaded('user') ? $this->user : null;

        // Blocked either way or suspended (BE-5.3, decisions BL1/MOD4): listings stay visible, contact is off.
        $unavailable = $seller !== null && (
            $seller->isSuspended()
            || ($viewer !== null && $this->isBlockedWithViewer($request, $viewer, $seller->id))
        );

        return array_merge(Arr::except(parent::toArray($request), ['user']), [
            'seller' => new UserPublicResource($this->whenLoaded('user')),
            'is_owner' => $isOwner,
            'contact' => [
                // Not your own listing, not blocked/suspended, and the seller has turned on chat (MQ2, BE-3.6.3).
                // Guests get the normal flags too; the frontend sends them to login (R7).
                'can_chat' => ! $isOwner && $seller !== null && ! $unavailable && $seller->hasChatEnabled(),
                'phone_available' => $seller !== null && ! $unavailable && $seller->phoneAvailableOnListings(),
            ],
        ]);
    }

    /**
     * Is the viewer blocked with this seller (either direction)? One batched query per request,
     * cached in the request attributes, so a listing list costs one query, not one per listing.
     */
    private function isBlockedWithViewer(Request $request, User $viewer, int $sellerId): bool
    {
        if ($viewer->id === $sellerId) {
            return false;
        }

        $blocked = $request->attributes->get('moderation.blocked_pairs');

        if ($blocked === null) {
            $pairs = UserBlock::query()
                ->where('blocker_id', $viewer->id)
                ->orWhere('blocked_id', $viewer->id)
                ->get(['blocker_id', 'blocked_id']);

            $blocked = [];
            foreach ($pairs as $pair) {
                $otherId = $pair->blocker_id === $viewer->id ? $pair->blocked_id : $pair->blocker_id;
                $blocked[$otherId] = true;
            }

            $request->attributes->set('moderation.blocked_pairs', $blocked);
        }

        return isset($blocked[$sellerId]);
    }
}
