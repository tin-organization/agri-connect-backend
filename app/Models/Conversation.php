<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A chat between two users (one per pair, decision Q4). Backend plan §3.3.
 *
 * buyer_id sent the first message; seller_id is the other user. Roles in later
 * messages come from the listing cards, not from these columns.
 * Create through Conversation::pairKey() so the unique `pair_key` is always set.
 */
class Conversation extends Model
{
    protected $fillable = [
        'buyer_id',
        'seller_id',
        'pair_key',
    ];

    protected $casts = [
        'buyer_id' => 'integer',
        'seller_id' => 'integer',
        'last_message_id' => 'integer',
        'last_message_at' => 'datetime',
    ];

    /** The unique key of a pair of users, the same in either order: "<smaller id>:<larger id>". */
    public static function pairKey(int $a, int $b): string
    {
        return min($a, $b) . ':' . max($a, $b);
    }

    /** The conversation between two users, in either order. */
    public function scopeBetween(Builder $query, User|int $a, User|int $b): Builder
    {
        $a = $a instanceof User ? $a->id : $a;
        $b = $b instanceof User ? $b->id : $b;

        return $query->where('pair_key', self::pairKey($a, $b));
    }

    /** Conversations the user takes part in. */
    public function scopeForUser(Builder $query, User|int $user): Builder
    {
        $id = $user instanceof User ? $user->id : $user;

        return $query->where(fn (Builder $q) => $q->where('buyer_id', $id)->orWhere('seller_id', $id));
    }

    public function hasParticipant(User|int $user): bool
    {
        $id = $user instanceof User ? $user->id : $user;

        return $this->buyer_id === $id || $this->seller_id === $id;
    }

    /** The id of the other user in the conversation. */
    public function otherParticipantId(User|int $user): int
    {
        $id = $user instanceof User ? $user->id : $user;

        return $this->buyer_id === $id ? $this->seller_id : $this->buyer_id;
    }

    public function buyer()
    {
        return $this->belongsTo(User::class, 'buyer_id');
    }

    public function seller()
    {
        return $this->belongsTo(User::class, 'seller_id');
    }

    public function participants()
    {
        return $this->hasMany(ConversationParticipant::class);
    }

    public function messages()
    {
        return $this->hasMany(Message::class);
    }

    public function lastMessage()
    {
        return $this->belongsTo(Message::class, 'last_message_id');
    }

    public function keys()
    {
        return $this->hasMany(ConversationKey::class);
    }
}
