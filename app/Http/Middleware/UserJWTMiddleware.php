<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Symfony\Component\HttpFoundation\Response;

class UserJWTMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        try {
            $user = JWTAuth::parseToken()->authenticate();
            // Optionally verify the user belongs to 'users' table (it's default anyway)
            if (!$user) {
                return response()->json(['error' => 'User not found'], 404);
            }

            // Decision Q8: a password reset ends every login made before it.
            if ($user->password_changed_at
                && JWTAuth::getPayload()->get('iat') < $user->password_changed_at->getTimestamp()) {
                return response()->json([
                    'error' => 'Unauthorized',
                    'message' => 'Your password was changed. Please log in again.',
                ], 401);
            }
        } catch (\Exception $e) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        return $next($request);
    }
}
