<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Notifiable;



class Produce extends Model
{
    use HasFactory;
    use Notifiable;
    protected $table = 'produce'; // 👈 This fixes it

    protected $fillable = [
        'title',
        'image_urls',
        'description',
        'category',
        'price',
        'unit',
        'available_units_left',
        'location',
        'harvest_date',
        'expiry_date',
        'user_id',
    ];

    protected $casts = [
        'image_urls' => 'array',
        'price' => 'decimal:2',
        'available_units_left' => 'integer',
        'harvest_date' => 'date',
        'user_id' => 'integer',
    ];

    /**
     * Get the user that owns the produce.
     */
    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Scope a query to only include available produce.
     */
    public function scopeAvailable($query)
    {
        return $query->where('available_units_left', '>', 0);
    }

    /**
     * Scope a query to filter by category.
     */
    public function scopeByCategory($query, $category)
    {
        return $query->where('category', $category);
    }

    /**
     * Scope a query to filter by location.
     */
    public function scopeByLocation($query, $location)
    {
        return $query->where('location', 'like', '%' . $location . '%');
    }

    /**
     * Get the first image URL or return a default.
     */
    public function getFirstImageUrlAttribute()
    {
        return is_array($this->image_urls) && count($this->image_urls) > 0 
            ? $this->image_urls[0] 
            : null;
    }

    /**
     * Check if produce is available.
     */
    public function isAvailable()
    {
        return $this->available_units_left > 0;
    }

    /**
     * Decrease available units.
     */
    public function decreaseUnits($quantity)
    {
        if ($this->available_units_left >= $quantity) {
            $this->available_units_left -= $quantity;
            $this->save();
            return true;
        }
        return false;
    }
}