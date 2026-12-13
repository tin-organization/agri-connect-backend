<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One user's own state in a conversation (backend plan §3.3, §3.12).
 *
 * last_read_message_id: unread count and the other user's read ticks.
 * cleared_up_to_message_id + deleted_at: "delete chat" for this user (decision E4).
 * deleted_at is not Laravel's soft delete: don't add SoftDeletes to this model.
 */
class ConversationParticipant extends Model
{
    protected $fillable = [
        'conversation_id',
        'user_id',
    ];

    protected $casts = [
        'conversation_id' => 'integer',
        'user_id' => 'integer',
        'last_read_message_id' => 'integer',
        'cleared_up_to_message_id' => 'integer',
        'pinned_at' => 'datetime',
        'muted_at' => 'datetime',
        'archived_at' => 'datetime',
        'deleted_at' => 'datetime',
    ];

    public function conversation()
    {
        return $this->belongsTo(Conversation::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
