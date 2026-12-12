<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * Safe sorting and page size for listing endpoints.
 * Limits come from config/marketplace.php -> pagination.
 */
trait PaginatesListings
{
    /** Only sorts by allowed columns and directions; anything else falls back to newest first. */
    protected function applySorting(Builder $query, Request $request): Builder
    {
        $sortable = config('marketplace.pagination.sortable');

        $sortBy = in_array($request->query('sort_by'), $sortable, true)
            ? $request->query('sort_by')
            : 'created_at';

        $sortOrder = strtolower((string) $request->query('sort_order')) === 'asc' ? 'asc' : 'desc';

        return $query->orderBy($sortBy, $sortOrder);
    }

    /** `per_page` from the request, between 1 and the configured maximum. */
    protected function perPage(Request $request): int
    {
        $default = config('marketplace.pagination.default_per_page');
        $max = config('marketplace.pagination.max_per_page');

        return max(1, min((int) $request->query('per_page', $default), $max));
    }
}
