<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Online status (decision E7, BE-3.6.1): records `users.last_active_at` for logged-in requests,
 * at most once per `messaging.last_active_every_seconds`.
 *
 * In the `api` group, it works after the route has run. It only counts the user that `user.jwt` /
 * `user.jwt.optional` checked and stored with `markChecked()`. Not `auth()->user()`: the `api` rate
 * limiter makes the guard read any valid token first, even one from before a password reset.
 *
 * The write is a plain query: no `UserObserver`, no `updated_at` change.
 */
class UpdateLastActive
{
    private const ATTRIBUTE = 'jwt_checked_user';

    /** Called by the JWT middlewares once a token has passed every check. */
    public static function markChecked(Request $request, User $user): void
    {
        $request->attributes->set(self::ATTRIBUTE, $user);
    }

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $user = $request->attributes->get(self::ATTRIBUTE);

        if ($user instanceof User) {
            $this->touch($user);
        }

        return $response;
    }

    private function touch(User $user): void
    {
        $now = now();
        $threshold = $now->copy()->subSeconds(config('messaging.last_active_every_seconds'));

        if ($user->last_active_at !== null && $user->last_active_at->gt($threshold)) {
            return;
        }

        // The condition is repeated in the query so parallel requests write it once.
        DB::table($user->getTable())
            ->where($user->getKeyName(), $user->getKey())
            ->where(fn ($query) => $query->whereNull('last_active_at')->orWhere('last_active_at', '<=', $threshold))
            ->update(['last_active_at' => $now]);

        $user->last_active_at = $now;
        $user->syncOriginalAttribute('last_active_at');
    }
}
