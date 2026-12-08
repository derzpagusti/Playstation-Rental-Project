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

$latitude =
    $input['delivery_latitude'] ?? null;

$longitude =
    $input['delivery_longitude'] ?? null;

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

session_write_close();

try {
    $quote = get_delivery_quote(
        (float) $latitude,
        (float) $longitude
    );

    json_response([
        'success' => true,
        'data' => $quote
    ]);

} catch (Throwable $e) {
    error_log(
        'Delivery Quote Error: ' .
        $e->getMessage()
    );

    json_error(
        'DELIVERY_QUOTE_UNAVAILABLE',
        'Unable to calculate delivery cost.',
        503
    );
}
