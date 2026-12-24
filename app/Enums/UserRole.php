<?php

namespace App\Enums;

/**
 * User roles (BE-5.1, backend plan §3.10, decision MOD3): `admin` may use the moderation APIs.
 * Not mass assignable on User; set in the database (Supabase for now).
 */
enum UserRole: string
{
    use HasValues;

    case USER = 'user';
    case ADMIN = 'admin';
}
