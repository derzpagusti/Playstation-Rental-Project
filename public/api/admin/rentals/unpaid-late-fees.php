<?php
/**
 * @file unpaid-late-fees.php
 * @description Admin API - List Unpaid Late Fees
 *
 * Endpoint untuk admin mengambil daftar rental yang sudah dikembalikan
 * tetapi belum membayar denda keterlambatan (late fee).
 *
 * METHOD: GET
 * AUTH: Admin/Owner session
 *
 * RESPONSE SUCCESS (200):
 * {
 *   "success": true,
 *   "data": [
 *     {
 *       "rental_id": 123,
 *       "booking_code": "BK-20240115-001",
 *       "full_name": "John Doe",
 *       "device_name": "PS5 Disc Edition",
 *       "late_fee": 50000.00,
 *       "late_fee_status": "Unpaid"
 *     },
 *     ...
 *   ]
 * }
 *
 * QUERY LOGIC:
 * FROM v_rental view (pre-joined rental + booking + device + payment)
 * JOIN booking (booking_code)
 * JOIN users (full_name customer)
 * JOIN device (device_name)
 *
 * WHERE conditions:
 * - rental_status = 'Returned' (sudah dikembalikan)
 * - returned_at IS NOT NULL (waktu kembali valid)
 * - returned_at >= end_time + INTERVAL '1 hour' (telat minimal 1 jam)
 *   (1 jam grace period sebelum denda)
 * - late_fee_paid_at IS NULL (belum bayar denda)
 *
 * ORDER BY returned_at DESC (terbaru dulu)
 *
 * PER-ROW PROCESSING:
 * - calculate_late_fee(end_time, returned_at) untuk hitung fee
 * - Skip jika lateFee <= 0 (double check, seharusnya tidak terjadi karena WHERE)
 *
 * ERROR CODES:
 * - 401 UNAUTHORIZED
 * - 403 FORBIDDEN (role)
 * - 405 METHOD_NOT_ALLOWED
 * - 500 SERVER_ERROR
 *
 * @author NovaPS Team
 * @version 1.0.0
 */

declare(strict_types=1);

/**
 * BOOTSTRAP
 * =========
 * Memuat:
 * - bootstrap.php: Database ($pdo), helpers (require_login, json_response, json_error)
 * - calculate_late_fee() function (dari app/functions/rentals.php via bootstrap)
 * - Session start
 */
require_once __DIR__ . '/../../../../app/includes/bootstrap.php';

/**
 * VALIDASI HTTP METHOD
 * ====================
 * Hanya GET allowed untuk data retrieval.
 */
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    json_error('METHOD_NOT_ALLOWED', 'Gunakan GET', 405);
}

/**
 * AUTENTIKASI & AUTHORIZATION
 * ===========================
 * require_login(['admin', 'owner']):
 * 1. Validasi session aktif
 * 2. Cek role dalam session (admin/owner)
 * 3. Cross-check role dengan database (prevent session tampering)
 * 4. Return $auth array (tidak digunakan tapi validasi tetap jalan)
 */
require_login(['admin', 'owner']);

/**
 * HTTP RESPONSE HEADERS
 * =====================
 * Cache-Control: private, no-store
 * Mencegah caching data finansial sensitif.
 */
header('Cache-Control: private, no-store');

/**
 * MAIN TRY-CATCH BLOCK
 * ====================
 * Query database & per-row processing dalam try-catch.
 */
try {

    /**
     * QUERY: FETCH RETURNED RENTALS WITH UNPAID LATE FEES
     * ===================================================
     * Menggunakan v_rental view (sudah join rental + booking + device + payment)
     * Join tambahan:
     * - booking: ambil booking_code
     * - users: ambil full_name customer
     * - device: ambil device_name
     *
     * WHERE conditions:
     * 1. r.rental_status = 'Returned' -> status sudah dikembalikan
     * 2. r.returned_at IS NOT NULL -> waktu kembali tercatat
     * 3. r.returned_at >= r.end_time + INTERVAL '1 hour' ->
     *    Telat minimal 1 jam (grace period 1 jam sebelum denda)
     *    end_time = start_time + duration_hours * INTERVAL '1 hour'
     * 4. r.late_fee_paid_at IS NULL -> belum bayar denda
     *
     * ORDER BY r.returned_at DESC -> terbaru dulu
     */
    $stmt = $pdo->query(
        "SELECT
            r.rental_id,
            b.booking_code,
            u.full_name,
            d.device_name,
            r.end_time,
            r.returned_at
         FROM v_rental r
         JOIN booking b ON b.booking_id = r.booking_id
         JOIN users u ON u.user_id = b.customer_id
         JOIN device d ON d.device_id = r.device_id
         WHERE r.rental_status = 'Returned'
           AND r.returned_at IS NOT NULL
           AND r.returned_at >= r.end_time + INTERVAL '1 hour'
           AND r.late_fee_paid_at IS NULL
         ORDER BY r.returned_at DESC"
    );

    /**
     * RESULT ARRAY
     * ============
     */
    $result = [];

    /**
     * PER-ROW PROCESSING
     * ==================
     * fetchAll(PDO::FETCH_ASSOC) return array of associative arrays.
     * Loop setiap row untuk hitung late fee.
     */
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {

        /**
         * HITUNG LATE FEE PER ROW
         * =======================
         * calculate_late_fee(end_time, returned_at) dari functions/rentals.php
         *
         * Logika:
         * - Jika returned_at <= end_time: return 0
         * - Jika returned_at > end_time:
         *   - jam_telat = ceil((returned_at - end_time) / 3600)
         *   - minimal 1 jam
         *   - fee = (price_per_day / 24) * jam_telat
         *   (price_per_day diambil dari rental row via v_rental)
         */
        $lateFee = calculate_late_fee(
            $row['end_time'],
            $row['returned_at']
        );

        /**
         * DOUBLE CHECK: SKIP IF NO FEE
         * ============================
         * Seharusnya tidak terjadi karena WHERE clause sudah filter
         * returned_at >= end_time + 1 hour, tapi safety check.
         */
        if ($lateFee <= 0) {
            continue;
        }

        /**
         * BUILD RESULT ROW
         * ================
         */
        $result[] = [
            'rental_id' => (int) $row['rental_id'],
            'booking_code' => $row['booking_code'],
            'full_name' => $row['full_name'],
            'device_name' => $row['device_name'],
            'late_fee' => $lateFee,
            'late_fee_status' => 'Unpaid'
        ];
    }

    /**
     * SUCCESS RESPONSE
     * ================
     */
    json_response([
        'success' => true,
        'data' => $result
    ]);

} catch (Throwable $e) {

    /**
     * ERROR HANDLING
     * ==============
     * Log error detail untuk debugging (tidak expose ke client).
     * Return generic SERVER_ERROR.
     */
    error_log('Unpaid Late Fees Error: ' . $e->getMessage());
    json_error('SERVER_ERROR', 'Gagal mengambil daftar denda', 500);
}