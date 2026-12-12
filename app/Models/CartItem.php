<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CartItem extends Model
{
    protected $fillable = [
        'user_id',
        'produce_id',
        'quantity'
    ];

    public function produce()
    {
        return $this->belongsTo(Produce::class);
    }
}