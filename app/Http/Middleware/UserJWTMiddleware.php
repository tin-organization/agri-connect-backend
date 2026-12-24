<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Http\Request;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Logs in the user from the JWT, or answers 401.
 * Implements AuthenticatesRequests (a marker interface) so Laravel's middleware priority runs it
 * before `throttle:*`: rate limiters keyed by user (e.g. `contact-reveal`) then see the user this
 * middleware checked, not the guard's own lazy reading of the token (BE-2.3).
 */
class UserJWTMiddleware implements AuthenticatesRequests
{
    public function handle(Request $request, Closure $next): Response
    {
        try {
            $user = JWTAuth::parseToken()->authenticate();
            // Optionally verify the user belongs to 'users' table (it's default anyway)
            if (!$user) {
                return response()->json(['error' => 'User not found'], 404);
            }

            // Decision MOD4 (BE-5.1): a suspended account can't use its existing tokens.
            if ($user->isSuspended()) {
                return response()->json([
                    'success' => false,
                    'error' => 'Your account has been suspended.',
                    'message' => 'Your account has been suspended.',
                    'code' => 'ACCOUNT_SUSPENDED',
                ], 403);
            }

            // Decision Q8: a password reset ends every login made before it.
            if ($user->passwordChangedSince((int) JWTAuth::getPayload()->get('iat'))) {
                return response()->json([
                    'error' => 'Unauthorized',
                    'message' => 'Your password was changed. Please log in again.',
                ], 401);
            }
        } catch (\Exception $e) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        auth()->setUser($user);
        // Online status (BE-3.6.1): only a user checked here counts as active.
        UpdateLastActive::markChecked($request, $user);

        return $next($request);
    }
}
