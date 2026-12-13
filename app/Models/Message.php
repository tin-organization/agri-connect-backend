<?php

namespace App\Models;

use App\Enums\MessageType;
use Illuminate\Database\Eloquent\Model;

/**
 * A message in a conversation (backend plan §3.3).
 *
 * The content is end-to-end encrypted (decision E1): `ciphertext` + `iv`, encrypted with the
 * conversation key `key_version`. The server can't read it. Only system messages use `body`.
 * The listing card in `metadata` / `listing_type` / `listing_id` is not encrypted (E3).
 * Attachments are `media` rows owned by the message (E10), in id order.
 */
class Message extends Model
{
    protected $fillable = [
        'conversation_id',
        'sender_id',
        'type',
        'ciphertext',
        'iv',
        'key_version',
        'body',
        'metadata',
        'listing_type',
        'listing_id',
        'reply_to_message_id',
    ];

    protected $casts = [
        'conversation_id' => 'integer',
        'sender_id' => 'integer',
        'type' => MessageType::class,
        'key_version' => 'integer',
        'metadata' => 'array',
        'listing_id' => 'integer',
        'reply_to_message_id' => 'integer',
        'edited_at' => 'datetime',
        'deleted_for_everyone_at' => 'datetime',
    ];

    public function isDeletedForEveryone(): bool
    {
        return $this->deleted_for_everyone_at !== null;
    }

    public function conversation()
    {
        return $this->belongsTo(Conversation::class);
    }

    public function sender()
    {
        return $this->belongsTo(User::class, 'sender_id');
    }

    public function replyTo()
    {
        return $this->belongsTo(Message::class, 'reply_to_message_id');
    }

    /** The encrypted files, in the order of the attachments inside the encrypted content. */
    public function attachments()
    {
        return $this->morphMany(Media::class, 'medially')->orderBy('id');
    }

    /** The listing of the attached card (morph map names 'produce' / 'equipment'), if it still exists. */
    public function listing()
    {
        return $this->morphTo('listing');
    }

    /** Users who chose "delete for me" on this message (decision E6). */
    public function hiddenFor()
    {
        return $this->belongsToMany(User::class, 'message_hidden')->withPivot('created_at');
    }
}
