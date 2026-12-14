<?php

namespace App\Support;

use App\Models\Equipment;
use App\Models\Produce;
use Illuminate\Database\Eloquent\Model;

/**
 * The listing types used in URLs and messages (`produce`, `equipment`) and their models.
 * Shared by the phone reveal (BE-2.3) and listing cards in messages (BE-3).
 * Keep in step with the morph map in AppServiceProvider (same names).
 */
class ListingTypes
{
    public const MODELS = [
        'produce' => Produce::class,
        'equipment' => Equipment::class,
    ];

    /** @return list<string> */
    public static function names(): array
    {
        return array_keys(self::MODELS);
    }

    /** The listing, or null when the type is unknown or the id doesn't exist. */
    public static function find(string $type, int|string $id): ?Model
    {
        $model = self::MODELS[$type] ?? null;

        return $model ? $model::query()->find($id) : null;
    }
}
