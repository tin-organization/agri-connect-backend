<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Consultation extends Model
{
    use HasFactory;

     protected $fillable = [
        'crop_type',
        'issue_type',
        'problem_description',
        'title',
        'recommendation',
    ];
}
