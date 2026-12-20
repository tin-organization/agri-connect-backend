<?php

namespace App\Providers;

use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\ServiceProvider;

class BroadcastServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Channel authorisation for the frontend's Echo/Pusher client: POST /api/broadcasting/auth
        // with the same JWT as the rest of the API (BE-4.2, plan §3.7).
        Broadcast::routes(['prefix' => 'api', 'middleware' => ['user.jwt']]);

        require base_path('routes/channels.php');
    }
}
