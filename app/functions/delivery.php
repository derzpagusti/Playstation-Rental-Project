<?php
declare(strict_types=1);

/* ========================================
   Delivery Configuration
   ======================================== */

function shipping_enabled(): bool
{
    return filter_var(
        env('SHIPPING_ENABLED', false),
        FILTER_VALIDATE_BOOLEAN
    );
}

function delivery_coordinates_valid(
    mixed $latitude,
    mixed $longitude
): bool {
    return
        (is_int($latitude) || is_float($latitude)) &&
        (is_int($longitude) || is_float($longitude)) &&
        is_finite((float) $latitude) &&
        is_finite((float) $longitude) &&
        $latitude >= -90 &&
        $latitude <= 90 &&
        $longitude >= -180 &&
        $longitude <= 180;
}

function delivery_config(): array
{
    $latitude = filter_var(
        env('STORE_LATITUDE', ''),
        FILTER_VALIDATE_FLOAT
    );

    $longitude = filter_var(
        env('STORE_LONGITUDE', ''),
        FILTER_VALIDATE_FLOAT
    );

    $rate = filter_var(
        env('SHIPPING_RATE_PER_KM', 5000),
        FILTER_VALIDATE_INT,
        [
            'options' => [
                'min_range' => 1
            ]
        ]
    );

    $averageSpeed = filter_var(
        env('DELIVERY_AVERAGE_SPEED_KMH', 20),
        FILTER_VALIDATE_FLOAT
    );

    $distanceFactor = filter_var(
        env('DELIVERY_DISTANCE_FACTOR', 1.3),
        FILTER_VALIDATE_FLOAT
    );

    $roundingStep = filter_var(
    env('SHIPPING_ROUNDING_STEP', 500),
    FILTER_VALIDATE_INT,
        [
            'options' => [
                'min_range' => 1,
                'max_range' => 10000
            ]
        ]
    );

    $preparationMinutes = filter_var(
        env('DELIVERY_PREPARATION_MINUTES', 15),
        FILTER_VALIDATE_INT,
        [
            'options' => [
                'min_range' => 0,
                'max_range' => 1440
            ]
        ]
    );

    if (
        !delivery_coordinates_valid(
            $latitude,
            $longitude
        ) ||
        $rate === false ||
        $averageSpeed === false ||
        !is_finite($averageSpeed) ||
        $averageSpeed < 1 ||
        $averageSpeed > 150 ||
        $distanceFactor === false ||
        !is_finite($distanceFactor) ||
        $distanceFactor < 1.0 ||
        $distanceFactor > 3.0 ||
        $roundingStep === false ||
        $preparationMinutes === false
    ) {
        throw new RuntimeException(
            'Delivery configuration is incomplete or invalid'
        );
    }

    return [
        'store_latitude' => (float) $latitude,
        'store_longitude' => (float) $longitude,
        'rate_per_km' => $rate,
        'average_speed_kmh' => $averageSpeed,
        'distance_factor' => $distanceFactor,
        'rounding_step' => $roundingStep,
        'preparation_minutes' => $preparationMinutes
    ];
}


/* ========================================
   Haversine Distance Calculation
   ======================================== */

function haversine_distance_meters(
    float $lat1,
    float $lon1,
    float $lat2,
    float $lon2
): float {
    if (
        !delivery_coordinates_valid($lat1, $lon1) ||
        !delivery_coordinates_valid($lat2, $lon2)
    ) {
        throw new InvalidArgumentException(
            'Invalid delivery coordinates'
        );
    }

    $earthRadius = 6371000.0;

    $deltaLat = deg2rad(
        $lat2 - $lat1
    );

    $deltaLon = deg2rad(
        $lon2 - $lon1
    );

    $a =
        sin($deltaLat / 2) ** 2 +
        cos(deg2rad($lat1)) *
        cos(deg2rad($lat2)) *
        sin($deltaLon / 2) ** 2;

    $a = min(
        1.0,
        max(0.0, $a)
    );

    $c = 2 * asin(
        sqrt($a)
    );

    return $earthRadius * $c;
}


/* ========================================
   Shipping Cost Calculation
   ======================================== */
function calculate_shipping_cost(
    float $distanceMeters,
    int $ratePerKm,
    int $roundingStep = 500
): int {
    if (
        !is_finite($distanceMeters) ||
        $distanceMeters < 0 ||
        $ratePerKm < 1 ||
        $roundingStep < 1
    ) {
        throw new InvalidArgumentException(
            'Invalid shipping calculation parameters'
        );
    }

    // Calculate proportional shipping cost.
    $rawCost =
        ($distanceMeters / 1000) * $ratePerKm;

    // Round up to the configured monetary increment.
    $cost =
        ceil($rawCost / $roundingStep) *
        $roundingStep;

    if (
        !is_finite($cost) ||
        $cost > 2147483647
    ) {
        throw new RuntimeException(
            'Shipping cost exceeds supported value'
        );
    }

    return (int) $cost;
}

/* ========================================
   Estimated Travel Duration
   ======================================== */

function estimate_delivery_duration(
    float $distanceMeters,
    float $averageSpeedKmh
): int {
    if (
        !is_finite($distanceMeters) ||
        !is_finite($averageSpeedKmh) ||
        $distanceMeters < 0 ||
        $averageSpeedKmh <= 0
    ) {
        throw new InvalidArgumentException(
            'Invalid delivery duration parameters'
        );
    }

    $distanceKm = $distanceMeters / 1000;

    $durationHours =
        $distanceKm / $averageSpeedKmh;

    $durationSeconds = ceil(
        $durationHours * 3600
    );

    if ($durationSeconds > 2147483647) {
        throw new RuntimeException(
            'Delivery duration exceeds supported value'
        );
    }

    return (int) $durationSeconds;
}


/* ========================================
   Delivery Quote
   ======================================== */

function get_delivery_quote(
    float $latitude,
    float $longitude
): array {
    if (!delivery_coordinates_valid(
        $latitude,
        $longitude
    )) {
        throw new InvalidArgumentException(
            'Invalid delivery coordinates'
        );
    }

    $config = delivery_config();

    // Original straight-line distance.
    $straightLineDistance = haversine_distance_meters(
        $config['store_latitude'],
        $config['store_longitude'],
        $latitude,
        $longitude
    );

    // Apply distance correction factor.
    $estimatedDistance =
        $straightLineDistance *
        $config['distance_factor'];

    // Calculate shipping using corrected distance.
    $shippingCost = calculate_shipping_cost(
        $estimatedDistance,
        $config['rate_per_km'],
        $config['rounding_step']
    );

    // Estimate travel duration using corrected distance.
    $durationSeconds = estimate_delivery_duration(
        $estimatedDistance,
        $config['average_speed_kmh']
    );

    $travelMinutes = (int) ceil(
        $durationSeconds / 60
    );

    return [
        'delivery_latitude' => $latitude,
        'delivery_longitude' => $longitude,

        'store_latitude' => $config['store_latitude'],
        'store_longitude' => $config['store_longitude'],

        'distance_method' => 'haversine_corrected',

        'distance_factor' => $config['distance_factor'],

        'straight_line_distance_meters' =>
            (int) round($straightLineDistance),

        'straight_line_distance_km' =>
            round($straightLineDistance / 1000, 3),

        'distance_meters' =>
            (int) round($estimatedDistance),

        'distance_km' =>
            round($estimatedDistance / 1000, 3),

        'duration_seconds' => $durationSeconds,

        'travel_minutes' => $travelMinutes,

        'average_speed_kmh' => $config['average_speed_kmh'],

        'preparation_minutes' => $config['preparation_minutes'],

        'estimated_arrival_minutes' =>
            $travelMinutes + $config['preparation_minutes'],

        'rate_per_km' => $config['rate_per_km'],
        
        'rounding_step' => $config['rounding_step'],

        'shipping_cost' => $shippingCost
    ];
}

/* ========================================
   Geoapify Reverse Geocoding
   ======================================== */

function reverse_geocode_delivery(
    float $latitude,
    float $longitude
): ?string {
    if (!delivery_coordinates_valid(
        $latitude,
        $longitude
    )) {
        throw new InvalidArgumentException(
            'Invalid delivery coordinates'
        );
    }

    $apiKey = trim(
        (string) env('GEOAPIFY_API_KEY', '')
    );

    if ($apiKey === '') {
        throw new RuntimeException(
            'Geoapify API key is not configured'
        );
    }

    if (!function_exists('curl_init')) {
        throw new RuntimeException(
            'PHP cURL extension is required'
        );
    }

    $query = http_build_query([
        'lat' => $latitude,
        'lon' => $longitude,
        'lang' => 'id',
        'limit' => 1,
        'format' => 'json',
        'apiKey' => $apiKey
    ], '', '&', PHP_QUERY_RFC3986);

    $url =
        'https://api.geoapify.com/v1/geocode/reverse?' .
        $query;

    $curl = curl_init($url);

    if ($curl === false) {
        throw new RuntimeException(
            'Unable to initialize geocoding request'
        );
    }

    try {
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,

            CURLOPT_HTTPHEADER => [
                'Accept: application/json'
            ]
        ]);

        $response = curl_exec($curl);

        $statusCode = (int) curl_getinfo(
            $curl,
            CURLINFO_HTTP_CODE
        );

        if ($response === false) {
            throw new RuntimeException(
                'Geocoding connection failed: ' .
                curl_errno($curl)
            );
        }

        if (
            $statusCode < 200 ||
            $statusCode >= 300
        ) {
            throw new RuntimeException(
                'Geoapify HTTP status: ' .
                $statusCode
            );
        }

        $data = json_decode(
            $response,
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        $address =
            $data['results'][0]['formatted']
            ?? null;

        if (!is_string($address)) {
            return null;
        }

        $address = trim($address);

        return $address !== ''
            ? mb_substr($address, 0, 1000)
            : null;

    } finally {
        curl_close($curl);
    }
}
