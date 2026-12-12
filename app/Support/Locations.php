<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

/**
 * Bangladesh divisions → districts → upazilas (backend plan §1.5, BE-1.5).
 *
 * Data: resources/data/bd-locations.json (see bd-locations.NOTICE.md). Each level has
 * `name` (English, the value stored on users), `bn_name` and `code` (BBS geocode).
 * Cached (file cache) and re-read automatically when the JSON file changes.
 */
class Locations
{
    public const FILE = 'data/bd-locations.json';

    /** In-request memo, so validation doesn't hit the cache for every field. */
    private static ?array $tree = null;

    /** The full tree, as served by GET /api/locations. */
    public static function tree(): array
    {
        if (self::$tree !== null) {
            return self::$tree;
        }

        $path = resource_path(self::FILE);

        return self::$tree = Cache::rememberForever(
            'bd-locations:'.filemtime($path),
            fn () => json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR),
        );
    }

    public static function hasDivision(?string $division): bool
    {
        return self::findDivision($division) !== null;
    }

    /** True when $district is a district of $division. */
    public static function hasDistrict(?string $division, ?string $district): bool
    {
        return self::findDistrict($division, $district) !== null;
    }

    /** True when $upazila is an upazila of $district in $division. */
    public static function hasUpazila(?string $division, ?string $district, ?string $upazila): bool
    {
        $found = self::findDistrict($division, $district);

        return $found !== null && $upazila !== null
            && in_array($upazila, array_column($found['upazilas'], 'name'), true);
    }

    private static function findDivision(?string $division): ?array
    {
        foreach (self::tree() as $item) {
            if ($item['name'] === $division) {
                return $item;
            }
        }

        return null;
    }

    private static function findDistrict(?string $division, ?string $district): ?array
    {
        foreach (self::findDivision($division)['districts'] ?? [] as $item) {
            if ($item['name'] === $district) {
                return $item;
            }
        }

        return null;
    }
}
