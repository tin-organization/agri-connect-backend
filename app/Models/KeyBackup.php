<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A user's private messaging key, protected by their recovery PIN (decisions E2, MQ1).
 *
 * encrypted_private_key is encrypted in the browser with a key made from the PIN, then
 * again by the server with MESSAGING_BACKUP_KEY (BE-3.3). pin_check is a hash used to
 * count wrong unlock attempts. Never return either field outside the unlock endpoint.
 */
class KeyBackup extends Model
{
    protected $primaryKey = 'user_id';

    public $incrementing = false;

    protected $fillable = [
        'user_id',
        'encrypted_private_key',
        'kdf_salt',
        'kdf_params',
        'pin_check',
    ];

    protected $hidden = [
        'encrypted_private_key',
        'pin_check',
    ];

    protected $casts = [
        'user_id' => 'integer',
        'kdf_params' => 'array',
        'failed_attempts' => 'integer',
        'lock_count' => 'integer',
        'locked_until' => 'datetime',
    ];

    public function isLocked(): bool
    {
        return $this->locked_until !== null && $this->locked_until->isFuture();
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
