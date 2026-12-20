<?php

namespace App\Http\Resources;

use App\Enums\MessageType;
use App\Models\Message;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A message as seen by the current user (plan §3.5, BE-3.5.12).
 *
 * Content is end-to-end encrypted (E1): `ciphertext` / `iv` / `key_version`, decrypted in the browser.
 * The server never returns plain message text; only system messages carry `body` and `event`.
 * `card` is the attached listing (not encrypted, E3); `card.available` is false once the listing is gone
 * (load `listing` to know). A message deleted for everyone has `deleted: true` and no content.
 */
class MessageResource extends JsonResource
{
    /**
     * The broadcast shape (BE-4.4): the same fields as the API message, minus `is_mine`.
     * One payload goes to both participants on private-conversation.{id}, so each browser
     * works out "mine" from sender_id. Load `attachments` / set the `listing` relation first.
     *
     * @return array<string, mixed>
     */
    public static function broadcast(Message $message): array
    {
        $request = Request::create('/');
        $request->setUserResolver(fn () => null);

        $data = (new self($message))->resolve($request);
        unset($data['is_mine']);

        return $data;
    }

    public function toArray(Request $request): array
    {
        $isSystem = $this->type === MessageType::SYSTEM;
        $card = ! $isSystem && isset($this->metadata['snapshot']) ? $this->metadata : null;

        return [
            'id' => $this->id,
            'conversation_id' => $this->conversation_id,
            'type' => $this->type->value,
            'sender_id' => $this->sender_id,
            'is_mine' => $this->sender_id !== null && $this->sender_id === $request->user()?->id,
            'ciphertext' => $this->ciphertext,
            'iv' => $this->iv,
            'key_version' => $this->key_version,
            'body' => $isSystem ? $this->body : null,
            'event' => $isSystem ? ($this->metadata['event'] ?? null) : null,
            'event_data' => $isSystem ? $this->metadata : null,
            'card' => $card ? array_merge($card, [
                'available' => $this->relationLoaded('listing') ? $this->listing !== null : null,
            ]) : null,
            'reply_to_message_id' => $this->reply_to_message_id,
            // Always an array (BE-6.3.3): pages only load `attachments` when a message can have files.
            'attachments' => $this->relationLoaded('attachments')
                ? $this->attachments->map(fn ($media) => [
                    'id' => $media->id,
                    'url' => $media->file_url,
                    'size' => $media->size,
                ])->values()->all()
                : [],
            'edited' => $this->edited_at !== null,
            'edited_at' => $this->edited_at?->toIso8601String(),
            'deleted' => $this->deleted_for_everyone_at !== null,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
