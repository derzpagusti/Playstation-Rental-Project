<?php
/**
 * @file list.php
 * @description Admin Device List API Endpoint
 *
 * Endpoint untuk admin mengambil daftar semua perangkat PlayStation (PS3/PS4).
 * Menggabungkan data dari get_devices() + serial_number dari tabel device.
 *
 * FLOW:
 * 1. Validasi HTTP method = GET
 * 2. Admin authorization (require_login + DB role cross-check)
 * 3. Run maintenance: expire_unpaid_bookings() + mark_overdue()
 * 4. Ambil base device data via get_devices() (dari app/functions/devices.php)
 * 5. Query serial_number untuk semua device (device_id -> serial_number mapping)
 * 6. Merge serial_number ke base device array
 * 7. Return JSON response
 *
 * SECURITY FEATURES:
 * - require_login(['admin', 'owner']) via admin_device_authorize()
 * - Cross-check role dengan database (prevent session tampering)
 * - GET only (read-only operation)
 * - Cache-Control: private, no-store (dari _common.php header)
 *
 * REQUEST:
 * GET /api/admin/devices/list.php
 *
 * SUCCESS RESPONSE (200):
 * {
 *   "success": true,
 *   "data": [
 *     {
 *       "device_id": 1,
 *       "device_name": "PS3 - Unit 001",
 *       "category": "PS3",
 *       "serial_number": "NVPS-PS3-001",
 *       "price_per_day": 150000,
 *       "status": "Available"
 *     },
 *     ...
 *   ]
 * }
 *
 * ERROR RESPONSES:
 * - 405: METHOD_NOT_ALLOWED
 * - 401: UNAUTHORIZED
 * - 403: FORBIDDEN
 * - 500: SERVER_ERROR
 *
 * MAINTENANCE OPERATIONS (di awal):
 * - expire_unpaid_bookings(): batalkan booking yang expired (Pending + payment_expired)
 * - mark_overdue(): tandai rental overdue (Rented + return_date < now)
 *   Ini memastikan device status konsisten sebelum list ditampilkan.
 *
 * DEVICE DATA SOURCE:
 * - get_devices(): base device info (device_id, device_name, category, price_per_day, status)
 * - SELECT device_id, serial_number FROM device: mapping serial_number
 * - Merge: base device + serial_number = complete device data
 *
 * @author NovaPS Team
 * @version 1.0.0
 */

declare(strict_types=1);

/**
 * LOAD COMMON HELPERS
 * ===================
 * Memuat:
 * - bootstrap.php (database, helpers)
 * - _common.php functions: admin_device_authorize, admin_device_require_csrf, dll
 */
require_once __DIR__ . '/_common.php';

/**
 * VALIDASI HTTP METHOD
 * ====================
 * Hanya GET allowed untuk read operation.
 */
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    json_error('METHOD_NOT_ALLOWED', 'Gunakan GET', 405);
}

/**
 * AUTENTIKASI & AUTHORIZATION
 * ===========================
 * admin_device_authorize() melakukan:
 * 1. require_login(['admin', 'owner']) - validasi session & role
 * 2. Cross-check role dengan database (prevent session tampering)
 * 3. Return $auth array
 */
admin_device_authorize($pdo);

try {
    /**
     * MAINTENANCE OPERATIONS
     * ======================
     * Jalankan sebelum ambil data untuk memastikan status device up-to-date.
     *
     * expire_unpaid_bookings($pdo):
     * - Cari booking Pending dengan payment_expires_at < NOW()
     * - Update: booking.fulfillment_status='Cancelled', payment.payment_status='Expired'
     * - Device jadi Available kembali
     *
     * mark_overdue($pdo):
     * - Cari rental Rented dengan return_date < NOW()
     * - Update: rental_status='Overdue'
     * - Device status tidak berubah (masih rented), tapi flagged overdue
     */
    expire_unpaid_bookings($pdo);
    mark_overdue($pdo);

    /**
     * LOAD DEVICE FUNCTIONS
     * =====================
     * get_devices() dari app/functions/devices.php:
     * Return array device: device_id, device_name, category, price_per_day, status
     * (TANPA serial_number)
     */
    require_once __DIR__ . '/../../../../app/functions/devices.php';

    $base = get_devices($pdo);

    /**
     * QUERY SERIAL NUMBER UNTUK SEMUA DEVICE
     * ======================================
     * Ambil mapping device_id -> serial_number dari tabel device.
     * PDO::FETCH_ASSOC return array of ['device_id' => int, 'serial_number' => string]
     */
    $rows = $pdo->query('SELECT device_id, serial_number FROM device')->fetchAll(PDO::FETCH_ASSOC);

    /**
     * BUILD MAPPING ARRAY
     * =================
     * $serials[device_id] = serial_number
     * Cast device_id ke int untuk consistent key.
     */
    $serials = [];

    foreach ($rows as $row) {
        $serials[(int) $row['device_id']] = $row['serial_number'];
    }

    /**
     * MERGE SERIAL NUMBER KE BASE DEVICE DATA
     * =======================================
     * Loop through $base (by reference &$device) dan tambahkan serial_number.
     * Jika device_id tidak ada di $serials -> empty string.
     */
    foreach ($base as &$device) {
        $device['serial_number'] = $serials[$device['device_id']] ?? '';
    }

    /**
     * UNSET REFERENCE
     * ===============
     * Best practice: unset reference setelah loop by-reference.
     * Mencegah accidental modification di kode berikutnya.
     */
    unset($device);

    /**
     * SUCCESS RESPONSE
     * ================
     */
    json_response(['success' => true, 'data' => $base]);

} catch (Throwable $e) {
    error_log('Admin devices list: ' . $e->getMessage());
    json_error('SERVER_ERROR', 'Gagal mengambil perangkat', 500);
}