<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A conversation as seen by the current user (plan §3.5, BE-3.5.12).
 * Prepare it with InboxService::prepare() (participants, the other user with avatar, the user's
 * keys, `unread_count`, `latest_card`, `lastVisibleMessage`). The thread's folded `conversation`
 * (BE-6.2, SP1/SP3) uses InboxService::prepareForThread() instead: participants, the other user
 * with avatar and the keys only, so `last_message`, `latest_card` and `unread_count` stay
 * null / null / 0 there.
 *
 * `keys` are only the current user's locked conversation keys, one per version.
 * `other_user.online` is a boolean; the exact last-active time is never returned.
 */
class ConversationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $me = $request->user()->id;
        $other = $this->buyer_id === $me ? $this->seller : $this->buyer;
        $mine = $this->participants->firstWhere('user_id', $me);
        $theirs = $this->participants->firstWhere('user_id', $other?->id);
        $keys = $this->relationLoaded('keys') ? $this->keys : collect();

        return [
            'id' => $this->id,
            'role' => $this->buyer_id === $me ? 'buying' : 'selling',
            // Not in UserPublicResource (avoids N+1 on feeds); only for the chat's other person.
            'other_user' => $other ? array_merge((new UserPublicResource($other))->resolve($request), [
                'online' => $other->isOnline(),
                'blocked_by_me' => (bool) ($other->blocked_by_me ?? false),
            ]) : null,
            'last_message' => $this->relationLoaded('lastVisibleMessage') && $this->lastVisibleMessage
                ? new MessageResource($this->lastVisibleMessage)
                : null,
            'last_message_at' => $this->last_message_at?->toIso8601String(),
            'unread_count' => (int) ($this->unread_count ?? 0),
            // E22 (BE-3.9): { message_id, listing_type, listing_id } of the newest card I can see, or null.
            'latest_card' => $this->latest_card ?? null,
            'pinned' => $mine?->pinned_at !== null,
            'muted' => $mine?->muted_at !== null,
            'archived' => $mine?->archived_at !== null,
            'deleted' => $mine?->deleted_at !== null,
            'last_read_message_id' => $mine?->last_read_message_id,
            'cleared_up_to_message_id' => $mine?->cleared_up_to_message_id,
            // Read ticks (E7): my messages up to this id have been read by the other user.
            'other_last_read_message_id' => $theirs?->last_read_message_id,
            'key_version' => $keys->max('version'),
            'keys' => $keys->map(fn ($key) => [
                'version' => $key->version,
                'wrapped_key' => $key->wrapped_key,
                'user_key_version' => $key->user_key_version,
            ])->values(),
        ];
    }
}
