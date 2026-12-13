<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A conversation's secret key, locked for one participant with their public key
 * (decision E1). user_key_version is the UserKey version that can unlock it.
 */
class ConversationKey extends Model
{
    protected $fillable = [
        'conversation_id',
        'user_id',
        'version',
        'wrapped_key',
        'user_key_version',
    ];

    protected $casts = [
        'conversation_id' => 'integer',
        'user_id' => 'integer',
        'version' => 'integer',
        'user_key_version' => 'integer',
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
