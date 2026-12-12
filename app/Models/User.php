<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use PHPOpenSourceSaver\JWTAuth\Contracts\JWTSubject;

class User extends Authenticatable implements JWTSubject
{
    use Notifiable;


    protected $fillable = [
        'name',
        'email',
        'password',
        'nid',
        'location',
    ];

    /**
     * Never serialised automatically. Return users through
     * UserPublicResource (others) or UserPrivateResource (self) instead.
     */
    protected $hidden = [
        'password',
        'remember_token',
        'jwt_token',
        'email',
        'phone',
        'nid',
        'location',
    ];

    protected $casts = [
        'email_verified_at' => 'datetime',
    ];

    // Required by JWT
    public function getJWTIdentifier()
    {
        return $this->getKey();
    }

    public function getJWTCustomClaims()
    {
        return [];
    }

    public function consultations()
    {
        return $this->hasMany(Consultation::class);
    }
}
