<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The public half of a user's messaging key pair (decision E1). The private half never
 * reaches the server unencrypted (see KeyBackup). A new version after a key reset.
 */
class UserKey extends Model
{
    protected $fillable = [
        'user_id',
        'version',
        'public_key',
    ];

    protected $casts = [
        'user_id' => 'integer',
        'version' => 'integer',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
