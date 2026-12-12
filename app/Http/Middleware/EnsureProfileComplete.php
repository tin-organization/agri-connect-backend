<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `profile.complete` (backend plan §1.3, BE-1.4): actions with real-world consequences
 * (listing produce or equipment, later contacting sellers and buying/renting) need a complete profile.
 *
 * Use after `user.jwt`. When the profile is incomplete:
 *   403 { success: false, error, message, code: "PROFILE_INCOMPLETE", missing: [...] }
 * The frontend uses `code` to send the user to /profile/complete (FE-1.2.4).
 */
class EnsureProfileComplete
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = auth()->user();

        if (! $user) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $missing = $user->missingProfileFields();

        if ($missing !== []) {
            $message = 'Please complete your profile first';

            return response()->json([
                'success' => false,
                'error' => $message,
                'message' => $message,
                'code' => 'PROFILE_INCOMPLETE',
                'missing' => $missing,
            ], 403);
        }

        return $next($request);
    }
}
