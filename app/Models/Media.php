<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A file stored on Cloudinary (table `media`, created by cloudinary-laravel).
 *
 * `medially_type` / `medially_id` say who owns the file (e.g. a user, for an avatar).
 * `public_id` is Cloudinary's id, needed to delete the file.
 */
class Media extends Model
{
    protected $table = 'media';

    protected $fillable = [
        'medially_type',
        'medially_id',
        'file_url',
        'file_name',
        'file_type',
        'size',
        'public_id',
    ];

    protected $casts = [
        'size' => 'integer',
    ];

    public function medially()
    {
        return $this->morphTo();
    }
}
