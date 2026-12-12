<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Consultation extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'crop_type',
        'issue_type',
        'problem_description',
        'image_urls',            // JSON array of Cloudinary URLs
        'title',
        'recommendation',
        'conversation_history',  // JSON array of chat messages
        'status',                // 'active' | 'completed'
    ];

    protected $casts = [
        'image_urls'           => 'array',
        'conversation_history' => 'array',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}