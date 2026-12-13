<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * The path to your application's "home" route.
     *
     * Typically, users are redirected here after authentication.
     *
     * @var string
     */
    public const HOME = '/dashboard';

    /**
     * Define your route model bindings, pattern filters, and other route configuration.
     */
    public function boot(): void
    {
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        // Password reset (BE-1.8): 5 an hour per email, 20 an hour per IP.
        foreach (['forgot-password', 'reset-password'] as $name) {
            RateLimiter::for($name, function (Request $request) {
                $tooMany = fn () => response()->json([
                    'success' => false,
                    'error' => 'Too many attempts. Please try again later.',
                    'message' => 'Too many attempts. Please try again later.',
                ], 429);

                return [
                    Limit::perHour(5)->by('email:'.strtolower((string) $request->input('email')))->response($tooMany),
                    Limit::perHour(20)->by('ip:'.$request->ip())->response($tooMany),
                ];
            });
        }

        // Phone reveal (BE-2.3): per user, limit in config/marketplace.php.
        RateLimiter::for('contact-reveal', function (Request $request) {
            $message = 'You have looked up too many phone numbers. Please try again later.';

            return Limit::perHour(config('marketplace.contact_reveal.per_hour'))
                ->by('user:'.$request->user()?->id)
                ->response(fn () => response()->json([
                    'success' => false,
                    'error' => $message,
                    'message' => $message,
                ], 429));
        });

        $this->routes(function () {
            Route::middleware('api')
                ->prefix('api')
                ->group(base_path('routes/api.php'));

            Route::middleware('web')
                ->group(base_path('routes/web.php'));
        });
    }
}
