<?php
declare(strict_types=1);

/** Limits of Leyte province, with a small margin. All registry schools are inside. */
const LEYTE_LATITUDE_MIN = 10.10;
const LEYTE_LATITUDE_MAX = 11.65;
const LEYTE_LONGITUDE_MIN = 124.20;
const LEYTE_LONGITUDE_MAX = 125.25;

function coordinatesInsideLeyte(float $latitude, float $longitude): bool
{
    return $latitude >= LEYTE_LATITUDE_MIN && $latitude <= LEYTE_LATITUDE_MAX
        && $longitude >= LEYTE_LONGITUDE_MIN && $longitude <= LEYTE_LONGITUDE_MAX;
}

/**
 * Explain why a school location cannot be saved, or return null when it is fine.
 * Both values blank is allowed: it means the location is not known yet.
 */
function schoolCoordinateProblem(?float $latitude, ?float $longitude): ?string
{
    if ($latitude === null && $longitude === null) {
        return null;
    }
    if ($latitude === null || $longitude === null) {
        return 'Enter both latitude and longitude, or leave both blank.';
    }
    if (abs($latitude) > 90 && abs($longitude) <= 90) {
        return 'Latitude and longitude are swapped. Latitude should be about 10 to 11 and longitude about 124 to 125.';
    }
    // "11, 124" or "11.2, 124.5" lost its decimals and can be kilometres away from the school.
    $hasDecimals = static fn(float $value, int $places): bool => abs($value - round($value, $places)) > 1e-9;
    if (!$hasDecimals($latitude, 0) || !$hasDecimals($longitude, 0)
        || (!$hasDecimals($latitude, 2) && !$hasDecimals($longitude, 2))) {
        return 'The coordinates are incomplete. Enter them with at least 4 decimals, for example 11.1573 and 124.9908.';
    }
    if (!coordinatesInsideLeyte($latitude, $longitude)) {
        return 'The location is outside Leyte. Check the coordinates or pin the school on the map.';
    }
    return null;
}
