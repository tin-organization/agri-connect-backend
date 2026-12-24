<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One user (blocker_id) blocked another (blocked_id) (BE-5.2, backend plan §3.10, decision BL1).
 * Only `created_at` is kept. Blocking is one-directional as a row, but enforcement (BE-5.3)
 * checks both directions.
 */
class UserBlock extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'blocker_id',
        'blocked_id',
    ];

    protected $casts = [
        'blocker_id' => 'integer',
        'blocked_id' => 'integer',
        'created_at' => 'datetime',
    ];

    public function blocker()
    {
        return $this->belongsTo(User::class, 'blocker_id');
    }

    public function blocked()
    {
        return $this->belongsTo(User::class, 'blocked_id');
    }
}
