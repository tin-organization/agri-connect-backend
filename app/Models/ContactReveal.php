<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One successful phone reveal (BE-9.1, backend plan §3.15, decision AD5): `viewer_id` saw
 * `seller_id`'s phone for a listing (`listing_type`, `listing_id`). No phone number is stored.
 * Only `created_at` is kept; repeated reveals each add a row.
 */
class ContactReveal extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'viewer_id',
        'seller_id',
        'listing_type',
        'listing_id',
    ];

    protected $casts = [
        'viewer_id' => 'integer',
        'seller_id' => 'integer',
        'listing_id' => 'integer',
        'created_at' => 'datetime',
    ];

    public function viewer()
    {
        return $this->belongsTo(User::class, 'viewer_id');
    }

    public function seller()
    {
        return $this->belongsTo(User::class, 'seller_id');
    }
}
