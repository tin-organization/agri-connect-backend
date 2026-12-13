<?php

namespace App\Http\Controllers\Concerns;

use App\Http\Resources\ListingResource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * "Similar listings" under a details page (BE-2.2, plan §2): same category, never the
 * listing itself, sellers in the same district first (the listing's seller's
 * `users.district`; listings only have a free-text location), then newest.
 * The limit is in config/marketplace.php -> similar.limit.
 */
trait FindsSimilarListings
{
    /** $query is the base query for the market (e.g. only available produce). */
    protected function similarListings(Builder $query, Model $listing): Collection
    {
        $table = $query->getModel()->getTable();
        $district = $listing->user?->district;

        $query->with(ListingResource::WITH)
            ->where("{$table}.category", $listing->category)
            ->whereKeyNot($listing->getKey());

        if (filled($district)) {
            $query->orderByRaw(
                "case when exists (select 1 from users where users.id = {$table}.user_id and users.district = ?) then 0 else 1 end",
                [$district],
            );
        }

        return $query->orderByDesc("{$table}.created_at")
            ->orderByDesc("{$table}.id")
            ->limit(config('marketplace.similar.limit'))
            ->get();
    }
}
