<?php
/**
 * @file list.php
 * @description Public API - Device List (Daftar Semua Device)
 *
 * Endpoint untuk mengambil daftar semua device (tanpa filter ketersediaan).
 * Digunakan untuk admin dashboard atau referensi harga.
 *
 * METHOD: GET
 * AUTH: None (public)
 * CONTENT-TYPE: application/json
 *
 * RESPONSE (200):
 * {
 *   "success": true,
 *   "data": [
 *     {
 *       "device_id": 1,
 *       "device_name": "PS5 Disc Edition",
 *       "category": "PS5",
 *       "price_per_day": 50000,
 *       "status": "Available",
 *       "image_url": "https://...",
 *       "description": "PlayStation 5 dengan drive disc..."
 *     }
 *   ]
 * }
 *
 * BUSINESS LOGIC:
 *
 * 1. NO AUTH REQUIRED:
 *    - Public endpoint
 *
 * 2. DATA SOURCE:
 *    - get_devices($pdo) dari app/functions/devices.php
 *    - Return semua device dari tabel device (termasuk Maintenance, dll)
 *    - Beda dengan available.php yang filter status + rental overlap
 *
 * 3. USE CASES:
 *    - Admin dashboard device management
 *    - Customer referensi harga (tanpa cek ketersediaan)
 *    - Dropdown selection di form admin
 *
 * ERROR CODES:
 * - 405 METHOD_NOT_ALLOWED
 * - 500 SERVER_ERROR (PDO error)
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
 * - functions/devices.php: get_devices()
 */
require __DIR__ . '/../../../app/includes/bootstrap.php';
require_once __DIR__ . '/../../../app/functions/devices.php';

/**
 * VALIDASI HTTP METHOD
 * ====================
 * Hanya GET allowed untuk device list.
 */
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    json_error('METHOD_NOT_ALLOWED', 'Gunakan method GET', 405);
}

/**
 * GET ALL DEVICES & RESPONSE
 * ==========================
 */
try {

    /**
     * GET ALL DEVICES
     * ===============
     * get_devices() dari app/functions/devices.php:
     *
     * QUERY:
     * SELECT device_id, device_name, category, price_per_day, status, image_url, description
     * FROM device
     * ORDER BY category, device_name
     *
     * Return: array of device objects (semua device, tidak filter ketersediaan).
     * Termasuk device dengan status 'Maintenance', 'Available', 'Rented', dll.
     *
     * BEDA DENGAN available.php:
     * - list.php: SEMUA device (untuk admin/reference)
     * - available.php: Hanya device yang bisa disewa (status Available + no rental overlap)
     */
    $devices = get_devices($pdo);

    /**
     * SUCCESS RESPONSE
     * ================
     * Status 200 OK.
     * Return array devices.
     */
    json_response([
        'success' => true,
        'data' => $devices,
    ]);

} catch (PDOException $e) {

    /**
     * ERROR HANDLING
     * ==============
     * Log error detail untuk debugging.
     * Return generic SERVER_ERROR ke client.
     */
    error_log('Device List API Error: ' . $e->getMessage());
    json_error('SERVER_ERROR', 'Terjadi kesalahan internal pada server', 500);
}