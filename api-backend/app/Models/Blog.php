<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Blog extends Model
{
    use HasFactory;
    protected $fillable = [
        'title',
        'description',
        'category',
        'image_url',
        'public_id',
        'user_id',
        'blogger_name'
    ];
    public function user()
    {
        return $this->belongsTo(User::class);
    }

}
