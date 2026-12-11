<?php
/**
 * @file quote.php
 * @description Public API - Delivery Quote (Estimasi Biaya Kirim)
 *
 * Endpoint untuk menghitung estimasi biaya pengiriman berdasarkan
 * koordinat tujuan (latitude/longitude).
 *
 * METHOD: POST
 * AUTH: Customer session (require_login)
 * CONTENT-TYPE: application/json
 *
 * REQUEST BODY:
 * {
 *   "delivery_latitude": -6.12345,
 *   "delivery_longitude": 106.12345
 * }
 *
 * RESPONSE (200):
 * {
 *   "success": true,
 *   "data": {
 *     "shipping_cost": 15000,
 *     "distance_meters": 5000,
 *     "duration_seconds": 900
 *   }
 * }
 *
 * BUSINESS LOGIC:
 *
 * 1. AUTHENTICATION:
 *    - require_login(['customer']) -> validasi session customer
 *    - Hanya customer login yang bisa cek ongkir
 *
 * 2. INPUT VALIDATION:
 *    - delivery_latitude & delivery_longitude wajib
 *    - delivery_coordinates_valid() dari app/functions/delivery.php
 *    - Validasi: tipe numerik, range lat(-90,90) lon(-180,180), bukan 0,0
 *
 * 3. SESSION HANDLING:
 *    - session_write_close() sebelum call external API (OSRM/Geoapify)
 *    - Prevent session locking selama external HTTP request
 *    - Meningkatkan concurrency (request lain tidak blocked)
 *
 * 4. DELIVERY QUOTE CALCULATION:
 *    - get_delivery_quote(lat, lon) dari app/functions/delivery.php
 *    - Menggunakan OSRM (OpenStreetMap Routing) untuk jarak & durasi
 *    - Hitung biaya: base + per_km * distance_km + per_min * duration_min
 *    - Config via env: DELIVERY_BASE_COST, DELIVERY_COST_PER_KM, DELIVERY_COST_PER_MIN
 *    - Max distance: env DELIVERY_MAX_KM (default 20km)
 *
 * 5. ERROR HANDLING:
 *    - External API timeout/fail -> 503 DELIVERY_QUOTE_UNAVAILABLE
 *    - Koordinat invalid -> 422 VALIDATION_ERROR
 *    - Distance > max -> handled in get_delivery_quote()
 *
 * ERROR CODES:
 * - 405 METHOD_NOT_ALLOWED
 * - 401 UNAUTHORIZED (no session)
 * - 422 VALIDATION_ERROR (invalid coordinates)
 * - 503 DELIVERY_QUOTE_UNAVAILABLE (external API error)
 *
 * CACHING:
 * - header('Cache-Control: private, no-store')
 * - Quote bersifat real-time, tidak di-cache
 *
 * @author NovaPS Team
 * @version 1.0.0
 */

declare(strict_types=1);

/**
 * BOOTSTRAP & FUNCTIONS
 * =====================
 * Memuat:
 * - bootstrap.php: Database ($pdo), helpers (require_login, read_json_body, json_response, json_error)
 * - functions/delivery.php: delivery_coordinates_valid(), get_delivery_quote()
 */
require_once __DIR__ . '/../../../app/includes/bootstrap.php';
require_once __DIR__ . '/../../../app/functions/delivery.php';

/**
 * CACHE CONTROL HEADER
 * ====================
 * Private, no-store: estimasi ongkir real-time, jangan cache.
 * Harga pengiriman bisa berubah (traffic, config), harus fresh setiap request.
 */
header('Cache-Control: private, no-store');

/**
 * VALIDASI HTTP METHOD
 * ====================
 * Hanya POST allowed untuk delivery quote.
 */
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error(
        'METHOD_NOT_ALLOWED',
        'Gunakan method POST',
        405
    );
}

/**
 * AUTENTIKASI CUSTOMER
 * ====================
 * require_login(['customer']):
 * 1. Validasi session aktif
 * 2. Cek role = 'customer'
 * 3. Cross-check role dengan database (prevent session tampering)
 * 4. Return $auth array dengan user_id (tidak digunakan di endpoint ini tapi wajib untuk auth)
 *
 * Hanya customer login yang bisa cek ongkir.
 * Mencegah scraping/abuse dari bot atau user tidak login.
 */
require_login(['customer']);

/**
 * READ JSON INPUT & VALIDASI
 * ==========================
 */
$input = read_json_body();

$latitude =
    $input['delivery_latitude'] ?? null;

$longitude =
    $input['delivery_longitude'] ?? null;

/**
 * VALIDASI KOORDINAT
 * ==================
 * delivery_coordinates_valid() dari app/functions/delivery.php:
 * - Cek tipe numerik (int/float)
 * - Latitude range: -90 to 90
 * - Longitude range: -180 to 180
 * - Bukan (0, 0) (koordinat default invalid)
 * - Optional: within service area radius (config DELIVERY_MAX_KM)
 *
 * Return true jika valid, false jika tidak.
 */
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

/**
 * SESSION HANDLING OPTIMIZATION (KRITIS UNTUK CONCURRENCY)
 * =======================================================
 * session_write_close() SEBELUM call external API (OSRM/Geoapify).
 *
 * ALASAN:
 * - PHP default: session file lock selama request aktif
 * - External HTTP request (OSRM routing) bisa butuh 500ms-3s
 * - Selama itu, request LAIN dari user YANG SAMA akan BLOCKED
 *   menunggu session lock release
 * - session_write_close() release lock SEBELUM HTTP request
 * - Request lain bisa jalan paralel (concurrency meningkat)
 *
 * CATATAN: Setelah session_write_close(), TIDAK BOLEH write ke $_SESSION.
 * Endpoint ini read-only setelah auth, jadi safe.
 */
session_write_close();

/**
 * GET DELIVERY QUOTE & RESPONSE
 * =============================
 */
try {

    /**
     * GET DELIVERY QUOTE
     * ==================
     * get_delivery_quote() dari app/functions/delivery.php:
     *
     * ALUR:
     * 1. Haversine distance dari warehouse ke koordinat tujuan
     * 2. Call OSRM API (http://router.project-osrm.org) untuk routing:
     *    - GET /route/v1/driving/{lng1},{lat1};{lng2},{lat2}
     *    - Return: distance (meters), duration (seconds)
     * 3. Fallback ke Haversine jika OSRM gagal
     * 4. Cek max distance (DELIVERY_MAX_KM env, default 20km)
     * 5. Hitung biaya:
     *    shipping_cost = base_cost + (distance_km * cost_per_km) + (duration_min * cost_per_min)
     *    - base_cost: DELIVERY_BASE_COST (default 10000)
     *    - cost_per_km: DELIVERY_COST_PER_KM (default 2500)
     *    - cost_per_min: DELIVERY_COST_PER_MIN (default 500)
     * 6. Return array: ['shipping_cost', 'distance_meters', 'duration_seconds']
     *
     * THROWS:
     * - Exception jika external API gagal (timeout, network, invalid response)
     * - Exception jika distance > max allowed
     */
    $quote = get_delivery_quote(
        (float) $latitude,
        (float) $longitude
    );

    /**
     * SUCCESS RESPONSE
     * ================
     * Status 200 OK.
     * Return quote data: shipping_cost, distance_meters, duration_seconds.
     */
    json_response([
        'success' => true,
        'data' => $quote
    ]);

} catch (Throwable $e) {

    /**
     * ERROR HANDLING
     * ==============
     * Log error detail untuk debugging (include trace).
     * Return 503 DELIVERY_QUOTE_UNAVAILABLE ke client.
     *
     * Common causes:
     * - OSRM API timeout/unreachable
     * - Network error
     * - Invalid response format
     * - Distance exceeds DELIVERY_MAX_KM
     */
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