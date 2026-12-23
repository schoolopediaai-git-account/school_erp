<?php

namespace App\Services\StaffLocation;

use App\Models\School;

/**
 * Distance from the school's point on the map (Settings -> School details),
 * for staff attendance by location (staff-location-attendance-contract.md 3).
 */
class SchoolGeo
{
    /** Mean radius of the earth in metres, as the haversine formula uses it. */
    private const EARTH_RADIUS_M = 6371000;

    /** Whether the school has its point saved. */
    public static function hasPoint(School $school): bool
    {
        return $school->latitude !== null && $school->longitude !== null;
    }

    /**
     * Metres from the school's point to (lat, lng), rounded; null when the
     * school has no point saved.
     */
    public static function distanceM(School $school, float $lat, float $lng): ?int
    {
        if (! self::hasPoint($school)) {
            return null;
        }

        return self::between((float) $school->latitude, (float) $school->longitude, $lat, $lng);
    }

    /** Haversine distance between two points, in whole metres. */
    public static function between(float $lat1, float $lng1, float $lat2, float $lng2): int
    {
        $phi1 = deg2rad($lat1);
        $phi2 = deg2rad($lat2);
        $dPhi = deg2rad($lat2 - $lat1);
        $dLambda = deg2rad($lng2 - $lng1);

        $a = sin($dPhi / 2) ** 2 + cos($phi1) * cos($phi2) * sin($dLambda / 2) ** 2;

        return (int) round(2 * self::EARTH_RADIUS_M * atan2(sqrt($a), sqrt(1 - $a)));
    }
}
