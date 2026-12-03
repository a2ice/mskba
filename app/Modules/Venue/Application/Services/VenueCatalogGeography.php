<?php

namespace App\Modules\Venue\Application\Services;

/** Radius search is an alternative to structured place filters, not an extra intersection. */
final class VenueCatalogGeography
{
    public const PLACE_KEYS = ['city_id', 'district_id', 'metro_station_ids'];

    public static function hasRadius(array $filters): bool
    {
        return isset($filters['latitude'], $filters['longitude'], $filters['radius_km']);
    }

    /** Normalize only the validated catalogue criteria; other facets stay intact. */
    public static function normalize(array $filters): array
    {
        if (self::hasRadius($filters)) {
            foreach (self::PLACE_KEYS as $key) {
                unset($filters[$key]);
            }

            return $filters;
        }

        $ids = array_values(array_unique(array_map('intval', $filters['metro_station_ids'] ?? [])));
        sort($ids, SORT_NUMERIC);
        if ($ids === []) {
            unset($filters['metro_station_ids']);
        } else {
            $filters['metro_station_ids'] = $ids;
        }

        return $filters;
    }
}
