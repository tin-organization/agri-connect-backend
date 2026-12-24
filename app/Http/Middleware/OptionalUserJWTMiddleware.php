<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Symfony\Component\HttpFoundation\Response;

/**
 * For public routes that answer differently to a logged-in user (e.g. `is_owner` on listings).
 * Never rejects a request: a missing, invalid, expired, pre-password-reset or suspended token is
 * treated as a guest. A valid token logs the user in for this request, the same way
 * `user.jwt` does, so `auth()->id()` / `$request->user()` work.
 */
class OptionalUserJWTMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->bearerToken()) {
            return $next($request);
        }

        try {
            $user = JWTAuth::parseToken()->authenticate();
            $stale = $user && (
                $user->passwordChangedSince((int) JWTAuth::getPayload()->get('iat'))
                || $user->isSuspended()
            );
        } catch (\Exception $e) {
            $user = null;
            $stale = false;
        }

        if ($user && ! $stale) {
            auth()->setUser($user);
            // Online status (BE-3.6.1): browsing logged in counts as active.
            UpdateLastActive::markChecked($request, $user);
        } else {
            // The JWT guard reads the token again on the first auth() call (from the header,
            // or the server variables as a fallback); with both gone the request stays a guest.
            $request->headers->remove('Authorization');
            $request->server->remove('HTTP_AUTHORIZATION');
            $request->server->remove('REDIRECT_HTTP_AUTHORIZATION');
            // The facade and the guard each hold their own parsed copy of the token.
            JWTAuth::unsetToken();
            app('tymon.jwt')->unsetToken();
            auth()->forgetGuards();
        }

        return $next($request);
    }
}
