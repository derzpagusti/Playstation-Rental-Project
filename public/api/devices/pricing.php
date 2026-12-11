<?php
/**
 * @file pricing.php
 * @description Public API - Device Pricing (Harga Sewa Device)
 *
 * Endpoint untuk mengambil informasi harga sewa per hari untuk
 * satu device tertentu. Digunakan untuk validasi harga di client-side
 * sebelum checkout (expected_price_per_day).
 *
 * METHOD: GET
 * AUTH: None (public)
 * CONTENT-TYPE: application/json
 *
 * QUERY PARAMS:
 * - device_id: integer > 0 (wajib)
 *
 * RESPONSE (200):
 * {
 *   "success": true,
 *   "data": {
 *     "device_id": 12,
 *     "device_name": "PS5 Disc Edition",
 *     "category": "PS5",
 *     "price_per_day": 50000.00,
 *     "status": "Available"
 *   }
 * }
 *
 * BUSINESS LOGIC:
 *
 * 1. NO AUTH REQUIRED:
 *    - Public endpoint
 *
 * 2. INPUT VALIDATION:
 *    - device_id: integer > 0 (filter_var FILTER_VALIDATE_INT)
 *    - Jika invalid/missing -> 422 VALIDATION_ERROR
 *
 * 3. DATA SOURCE:
 *    - get_device_pricing($pdo, $deviceId) dari app/functions/devices.php
 *    - Return: device_id, device_name, category, price_per_day, status
 *    - Hanya device yang aktif (bukan soft delete)
 *    - Return null jika tidak ditemukan -> 404 NOT_FOUND
 *
 * 4. USE CASE:
 *    - Client-side price validation sebelum submit booking
 *    - Customer cek harga device tertentu
 *    - Prevent price manipulation (server-side validation di create.php)
 *
 * ERROR CODES:
 * - 405 METHOD_NOT_ALLOWED
 * - 422 VALIDATION_ERROR (device_id invalid)
 * - 404 NOT_FOUND (device not found)
 * - 500 INTERNAL_SERVER_ERROR (PDO error)
 *
 * @author NovaPS Team
 * @version 1.0.0
 */

declare(strict_types=1);

/**
 * BOOTSTRAP & FUNCTIONS
 * =====================
 * Memuat:
 * - bootstrap.php: Database ($pdo), helpers (json_response, json_error)
 * - functions/devices.php: get_device_pricing()
 */
require __DIR__ . '/../../../app/includes/bootstrap.php';
require_once __DIR__ . '/../../../app/functions/devices.php';

/**
 * VALIDASI HTTP METHOD
 * ====================
 * Hanya GET allowed untuk device pricing.
 */
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    json_error('METHOD_NOT_ALLOWED', 'Method HTTP tidak diizinkan. Gunakan method GET', 405);
}

/**
 * VALIDASI INPUT DEVICE_ID
 * ========================
 * Query parameter 'device_id' wajib ada dan berupa integer > 0.
 * filter_var dengan FILTER_VALIDATE_INT + min_range=1.
 *
 * Return:
 * - int device_id jika valid
 * - false jika invalid/missing
 */
$deviceId = filter_var(
    $_GET['device_id'] ?? null,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);

if ($deviceId === false) {
    json_error('VALIDATION_ERROR', 'Parameter device_id tidak valid. Harus berupa angka lebih dari 0', 422);
}

/**
 * GET DEVICE PRICING & RESPONSE
 * =============================
 */
try {

    /**
     * GET DEVICE PRICING
     * ==================
     * get_device_pricing() dari app/functions/devices.php:
     *
     * QUERY:
     * SELECT device_id, device_name, category, price_per_day, status
     * FROM device
     * WHERE device_id = :device_id
     *   AND deleted_at IS NULL  -- hanya device aktif (soft delete)
     *
     * RETURN:
     * - Array dengan keys: device_id, device_name, category, price_per_day, status
     * - null jika device tidak ditemukan atau sudah deleted
     *
     * USE CASE:
     * - Frontend ambil harga aktual untuk validasi expected_price_per_day di create.php
     * - Mencegah price tampering (client kirim harga lama, server validate dengan DB)
     */
    $device = get_device_pricing($pdo, $deviceId);

    /**
     * VALIDASI: DEVICE DITEMUKAN
     * ==========================
     * Jika null -> device tidak exist atau sudah dihapus.
     */
    if ($device === null) {
        json_error('NOT_FOUND', 'Device tidak ditemukan', 404);
    }

    /**
     * SUCCESS RESPONSE
     * ================
     * Status 200 OK.
     * Return device pricing info.
     */
    json_response([
        'success' => true,
        'data' => $device,
    ]);

} catch (PDOException $e) {

    /**
     * ERROR HANDLING
     * ==============
     * Log error detail untuk debugging.
     * Return generic SERVER_ERROR ke client.
     */
    error_log('Device Pricing API Error: ' . $e->getMessage());
    json_error('INTERNAL_SERVER_ERROR', 'Terjadi kesalahan internal pada server', 500);
}