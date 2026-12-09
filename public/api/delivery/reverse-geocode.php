<?php
declare(strict_types=1);

require_once __DIR__ . '/../../../app/includes/bootstrap.php';
require_once __DIR__ . '/../../../app/functions/delivery.php';

header('Cache-Control: private, no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error(
        'METHOD_NOT_ALLOWED',
        'Gunakan method POST',
        405
    );
}

require_login(['customer']);

$input = read_json_body();

$latitude = $input['delivery_latitude'] ?? null;
$longitude = $input['delivery_longitude'] ?? null;

if (!delivery_coordinates_valid(
    $latitude,
    $longitude
)) {
    json_error(
        'VALIDATION_ERROR',
        'Koordinat pengiriman tidak valid',
        422
    );
}

/* Protect Geoapify API quota. */

$now = time();

$requests = array_filter(
    (array) (
        $_SESSION['reverse_geocode_requests'] ?? []
    ),
    static fn($timestamp) =>
        is_int($timestamp) &&
        $timestamp > $now - 60
);

if (count($requests) >= 12) {
    header('Retry-After: 60');

    json_error(
        'RATE_LIMIT_EXCEEDED',
        'Too many address lookup requests.',
        429
    );
}

$requests[] = $now;

$_SESSION['reverse_geocode_requests'] =
    array_values($requests);

session_write_close();

try {
    $address = reverse_geocode_delivery(
        (float) $latitude,
        (float) $longitude
    );

    json_response([
        'success' => true,
        'data' => [
            'address' => $address,
            'delivery_latitude' => (float) $latitude,
            'delivery_longitude' => (float) $longitude
        ]
    ]);

} catch (Throwable $e) {
    error_log(
        'Reverse Geocoding Error: ' .
        $e->getMessage()
    );

    json_error(
        'REVERSE_GEOCODE_UNAVAILABLE',
        'Unable to detect the address. Please enter it manually.',
        503
    );
}