<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Notifiable;

class Equipment extends Model
{
    use HasFactory, Notifiable;

    protected $table = 'equipment';

    protected $fillable = [
        'title',
        'image_urls',      
        'category',        // Tractor, Harvester, etc.
        'type',            // For rent, for sale
        'condition',       // New, Like New, Used, For Parts
        'description',
        'price',
        'location',
        'manufacturing_date',
        'user_id',
    ];

    protected $casts = [
        'image_urls' => 'array',   
        'price' => 'decimal:2',
        'manufacturing_date' => 'date',
        'user_id' => 'integer',
    ];

    /**
     * Get the user that owns the equipment.
     */
    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Scope a query to filter by category.
     */
    public function scopeByCategory($query, $category)
    {
        return $query->where('category', $category);
    }

    /**
     * Scope a query to filter by type (for rent or sale).
     */
    public function scopeByType($query, $type)
    {
        return $query->where('type', $type);
    }

    /**
     * Scope a query to filter by condition.
     */
    public function scopeByCondition($query, $condition)
    {
        return $query->where('condition', $condition);
    }

    /**
     * Scope a query to filter by location.
     */
    public function scopeByLocation($query, $location)
    {
        return $query->where('location', 'like', '%' . $location . '%');
    }

    /**
     * Get the first image URL or return null.
     */
    public function getFirstImageUrlAttribute()
    {
        return is_array($this->image_urls) && count($this->image_urls) > 0
            ? $this->image_urls[0]
            : null;
    }
}
