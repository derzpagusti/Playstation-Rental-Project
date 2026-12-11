<?php
/**
 * @file reverse-geocode.php
 * @description Public API - Reverse Geocode (Koordinat ke Alamat)
 *
 * Endpoint untuk mengubah koordinat (latitude/longitude) menjadi
 * alamat readable menggunakan Geoapify API.
 * Digunakan oleh frontend saat customer pilih lokasi di peta.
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
 *     "address": "Jl. Sudirman No. 123, Jakarta Pusat, DKI Jakarta",
 *     "delivery_latitude": -6.12345,
 *     "delivery_longitude": 106.12345
 *   }
 * }
 *
 * BUSINESS LOGIC:
 *
 * 1. AUTHENTICATION:
 *    - require_login(['customer']) -> validasi session customer
 *    - Hanya customer login yang bisa akses
 *
 * 2. INPUT VALIDATION:
 *    - delivery_latitude & delivery_longitude wajib
 *    - delivery_coordinates_valid() dari app/functions/delivery.php
 *    - Validasi: tipe numerik, range lat(-90,90) lon(-180,180), bukan 0,0
 *
 * 3. RATE LIMITING (PER SESSION):
 *    - Max 12 request per menit per session
 *    - Tracking di $_SESSION['reverse_geocode_requests'] (array timestamp)
 *    - Filter timestamp > now - 60 detik
 *    - Jika >= 12 -> 429 RATE_LIMIT_EXCEEDED dengan header Retry-After: 60
 *    - Alasan: Protect Geoapify API quota (free tier limited)
 *
 * 4. SESSION HANDLING:
 *    - Update $_SESSION['reverse_geocode_requests'] (write session)
 *    - session_write_close() SEBELUM call external API (Geoapify)
 *    - Prevent session locking selama external HTTP request
 *    - Meningkatkan concurrency
 *
 * 5. REVERSE GEOCODING:
 *    - reverse_geocode_delivery(lat, lon) dari app/functions/delivery.php
 *    - Call Geoapify API: https://api.geoapify.com/v1/geocode/reverse
 *    - Params: lat, lon, apiKey (env GEOAPIFY_API_KEY), format=json
 *    - Return formatted address string
 *    - Fallback: jika gagal, throw exception -> 503
 *
 * 6. ERROR HANDLING:
 *    - External API timeout/fail -> 503 REVERSE_GEOCODE_UNAVAILABLE
 *    - Koordinat invalid -> 422 VALIDATION_ERROR
 *    - Rate limit exceeded -> 429 RATE_LIMIT_EXCEEDED
 *
 * ERROR CODES:
 * - 405 METHOD_NOT_ALLOWED
 * - 401 UNAUTHORIZED (no session)
 * - 422 VALIDATION_ERROR (invalid coordinates)
 * - 429 RATE_LIMIT_EXCEEDED (max 12/min per session)
 * - 503 REVERSE_GEOCODE_UNAVAILABLE (external API error)
 *
 * CACHING:
 * - header('Cache-Control: private, no-store')
 * - Result bersifat real-time, tidak di-cache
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
 * - functions/delivery.php: delivery_coordinates_valid(), reverse_geocode_delivery()
 */
require_once __DIR__ . '/../../../app/includes/bootstrap.php';
require_once __DIR__ . '/../../../app/functions/delivery.php';

/**
 * CACHE CONTROL HEADER
 * ====================
 * Private, no-store: hasil geocoding real-time, jangan cache.
 * Alamat bisa beda tergantung precision koordinat, harus fresh.
 */
header('Cache-Control: private, no-store');

/**
 * VALIDASI HTTP METHOD
 * ====================
 * Hanya POST allowed untuk reverse geocode.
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
 * 4. Return $auth array dengan user_id
 *
 * Hanya customer login yang bisa akses reverse geocode.
 * Mencegah abuse/quota drain dari bot atau user tidak login.
 */
require_login(['customer']);

/**
 * READ JSON INPUT & VALIDASI
 * ==========================
 */
$input = read_json_body();

$latitude = $input['delivery_latitude'] ?? null;
$longitude = $input['delivery_longitude'] ?? null;

/**
 * VALIDASI KOORDINAT
 * ==================
 * delivery_coordinates_valid() dari app/functions/delivery.php:
 * - Cek tipe numerik (int/float)
 * - Latitude range: -90 to 90
 * - Longitude range: -180 to 180
 * - Bukan (0, 0) (koordinat default invalid)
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
 * RATE LIMITING (PROTECT GEOAPIFY API QUOTA)
 * ==========================================
 * Max 12 request per menit per session.
 *
 * IMPLEMENTASI:
 * - Store timestamps di $_SESSION['reverse_geocode_requests'] (array of int)
 * - Filter: hanya timestamp > now - 60 detik (last 1 minute)
 * - Jika count >= 12 -> rate limited
 *
 * ALASAN:
 * - Geoapify free tier: 3000 request/day
 * - Rate limit per session mencegah abuse dari single user
 * - 12/min = 720/hour = 17,280/day per session (teoritis, tapi practical limit)
 * - Shared quota across all users
 */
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
    /**
     * RATE LIMIT EXCEEDED RESPONSE
     * ============================
     * Header Retry-After: 60 (seconds) - standar HTTP untuk rate limit
     * Body: 429 RATE_LIMIT_EXCEEDED
     */
    header('Retry-After: 60');

    json_error(
        'RATE_LIMIT_EXCEEDED',
        'Too many address lookup requests.',
        429
    );
}

/**
 * RECORD CURRENT REQUEST TIMESTAMP
 * ================================
 * Tambah current timestamp ke array.
 * array_values() untuk re-index numeric keys (cleanup holes dari filter).
 */
$requests[] = $now;

$_SESSION['reverse_geocode_requests'] =
    array_values($requests);

/**
 * SESSION HANDLING OPTIMIZATION (KRITIS UNTUK CONCURRENCY)
 * =======================================================
 * session_write_close() SEBELUM call external API (Geoapify).
 *
 * ALASAN:
 * - PHP default: session file lock selama request aktif
 * - External HTTP request (Geoapify) bisa butuh 200ms-2s
 * - Selama itu, request LAIN dari user YANG SAMA akan BLOCKED
 *   menunggu session lock release
 * - session_write_close() release lock SEBELUM HTTP request
 * - Request lain bisa jalan paralel (concurrency meningkat)
 *
 * CATATAN:
 * - Session sudah di-update (rate limit tracking) SEBELUM close
 * - Setelah session_write_close(), TIDAK BOLEH write ke $_SESSION
 * - Endpoint ini read-only setelah ini, jadi safe
 */
session_write_close();

/**
 * REVERSE GEOCODING & RESPONSE
 * ============================
 */
try {

    /**
     * REVERSE GEOCODE
     * ===============
     * reverse_geocode_delivery() dari app/functions/delivery.php:
     *
     * ALUR:
     * 1. Call Geoapify API:
     *    GET https://api.geoapify.com/v1/geocode/reverse
     *    ?lat={lat}&lon={lon}&apiKey={GEOAPIFY_API_KEY}&format=json
     * 2. Parse response JSON
     * 3. Extract formatted address dari features[0].properties.formatted
     * 4. Return address string
     *
     * THROWS:
     * - Exception jika API gagal (timeout, network, invalid response, quota exceeded)
     * - Exception jika API key tidak konfigurasi
     */
    $address = reverse_geocode_delivery(
        (float) $latitude,
        (float) $longitude
    );

    /**
     * SUCCESS RESPONSE
     * ================
     * Status 200 OK.
     * Return address + koordinat original untuk konfirmasi frontend.
     */
    json_response([
        'success' => true,
        'data' => [
            'address' => $address,
            'delivery_latitude' => (float) $latitude,
            'delivery_longitude' => (float) $longitude
        ]
    ]);

} catch (Throwable $e) {

    /**
     * ERROR HANDLING
     * ==============
     * Log error detail untuk debugging (include trace).
     * Return 503 REVERSE_GEOCODE_UNAVAILABLE ke client.
     *
     * Common causes:
     * - Geoapify API timeout/unreachable
     * - Network error
     * - Invalid response format
     * - API quota exceeded (daily limit)
     * - API key invalid/missing
     */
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