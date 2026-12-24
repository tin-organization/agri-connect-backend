<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `admin` (BE-5.1, backend plan §3.10, decision MOD3): the moderation/admin APIs are for admins only.
 * Use after `user.jwt`. Other users get 403 FORBIDDEN.
 */
class EnsureAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = auth()->user();

        if (! $user) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        if (! $user->isAdmin()) {
            $message = 'You do not have permission to do this.';

            return response()->json([
                'success' => false,
                'error' => $message,
                'message' => $message,
                'code' => 'FORBIDDEN',
            ], 403);
        }

        return $next($request);
    }
}
