<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Short names stored in polymorphic columns (e.g. media.medially_type = 'user').
        // Not enforced, so rows holding full class names still resolve.
        Relation::morphMap([
            'user' => User::class,
        ]);
    }
}
