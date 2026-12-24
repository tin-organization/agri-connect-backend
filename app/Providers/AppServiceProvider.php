<?php

namespace App\Providers;

use App\Models\Blog;
use App\Models\Equipment;
use App\Models\Message;
use App\Models\Produce;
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
        // 'produce' / 'equipment' match App\Support\ListingTypes (listing cards in messages);
        // 'message' owns message attachments in `media` (BE-3.1.8); 'blog' for reports (BE-5.4).
        Relation::morphMap([
            'user' => User::class,
            'produce' => Produce::class,
            'equipment' => Equipment::class,
            'message' => Message::class,
            'blog' => Blog::class,
        ]);
    }
}
