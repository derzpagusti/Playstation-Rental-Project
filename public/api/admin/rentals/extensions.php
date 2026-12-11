<?php
/**
 * @file extensions.php
 * @description Admin API - List Rental Extension Requests (Awaiting Verification)
 *
 * Endpoint untuk admin mengambil daftar pengajuan perpanjangan rental (extend)
 * yang menunggu verifikasi pembayaran (status = 'AwaitingVerification').
 *
 * Customer mengajukan extend -> upload bukti bayar -> status AwaitingVerification
 * Admin review di halaman ini -> approve/reject via extension-decision.php
 *
 * METHOD: GET
 * AUTH: Admin/Owner session
 *
 * RESPONSE (200):
 * {
 *   "success": true,
 *   "data": [
 *     {
 *       "extension_id": 10,
 *       "rental_id": 123,
 *       "booking_code": "BKG-001",
 *       "customer_name": "John Doe",
 *       "phone": "08123456789",
 *       "device_name": "PS5 - Unit 001",
 *       "category": "PS5",
 *       "rental_status": "Rented",
 *       "extension_status": "AwaitingVerification",
 *       "current_days": 3,
 *       "extra_days": 2,
 *       "total_days": 5,
 *       "additional_cost": 300000.00,
 *       "current_end_time": "2024-01-18T10:00:00+07:00",
 *       "proposed_end_time": "2024-01-20T10:00:00+07:00",
 *       "created_at": "2024-01-17T15:30:00+07:00",
 *       "payment_proof_uploaded": true
 *     }
 *   ],
 *   "meta": {
 *     "returned": 1,
 *     "limit": 100
 *   }
 * }
 *
 * BUSINESS LOGIC:
 * - Filter: e.status = 'AwaitingVerification' AND e.payment_proof_url IS NOT NULL
 *   - Hanya yang sudah upload bukti bayar
 *   - Exclude: Pending (belum bayar), Approved, Rejected, Cancelled
 * - JOIN: rental_extension -> v_rental -> booking -> users -> device
 * - ORDER BY created_at ASC (paling lama menunggu dulu)
 * - LIMIT 100 (prevent overload)
 *
 * CALCULATIONS:
 * - current_days: duration_hours / 24 (intdiv)
 * - extra_days: dari rental_extension.extra_days
 * - total_days: current_days + extra_days
 * - additional_cost: price_per_day * extra_days
 * - proposed_end_time: current_end_time + extra_days
 *
 * DATE FORMAT:
 * - DATE_ATOM (ISO 8601): 2024-01-15T10:00:00+07:00
 * - Parse DB timestamp -> DateTimeImmutable -> format
 *
 * SECURITY:
 * - require_login(['admin', 'owner'])
 * - Cross-check role dengan database (prevent session tampering)
 * - Cache-Control: private, no-store
 *
 * ERROR CODES:
 * - 401 UNAUTHORIZED
 * - 403 FORBIDDEN (role/DB cross-check failed)
 * - 405 METHOD_NOT_ALLOWED
 * - 500 SERVER_ERROR
 *
 * @author NovaPS Team
 * @version 1.0.0
 */

declare(strict_types=1);

/**
 * BOOTSTRAP & CONFIGURATION
 * =========================
 * Memuat:
 * - Database connection ($pdo)
 * - Helper functions: require_login(), json_response(), json_error()
 * - Session start
 */
require_once __DIR__ . '/../../../../app/includes/bootstrap.php';

/**
 * HTTP RESPONSE HEADERS
 * =====================
 * Cache-Control: private, no-store
 * Mencegah caching data extension request sensitif.
 */
header('Cache-Control: private, no-store');

/**
 * VALIDASI HTTP METHOD
 * ====================
 * Hanya GET allowed untuk read operation.
 */
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    json_error('METHOD_NOT_ALLOWED', 'Gunakan method GET', 405);
}

/**
 * AUTENTIKASI & AUTHORIZATION
 * ===========================
 * require_login(['admin', 'owner']):
 * 1. Validasi session aktif
 * 2. Cek role dalam session
 * 3. Return $auth array
 *
 * TAMBAHAN: CROSS-CHECK ROLE DENGAN DATABASE
 * ==========================================
 * Query: SELECT 1 FROM users WHERE user_id = :id AND role = :role
 *
 * Alasan:
 * - Session bisa di-tamper (role diubah di client/browser)
 * - Cross-check memastikan role di DB masih admin/owner
 * - Jika mismatch -> 403 FORBIDDEN
 */
$auth = require_login(['admin', 'owner']);

// memastikan akun admin masih aktif di database
$check = $pdo->prepare(
    "SELECT 1
     FROM users
     WHERE user_id = :id
        AND role = :role"
);

$check->execute([
    'id' => (int) $auth['user_id'],
    'role' => $auth['role']
]);

if (!$check->fetchColumn()) {
    json_error('FORBIDDEN', 'Akses admin ditolak', 403);
}

/**
 * MAIN TRY-CATCH BLOCK
 * ====================
 * Handle database query + data transformation + error handling.
 */
try {
    /* =========================================
       1. FETCH EXTENSION REQUESTS
       ========================================= */
    /**
     * MAIN SELECT QUERY
     * =================
     * Dari table rental_extension (e) join ke related tables.
     *
     * FILTER:
     * - e.status = 'AwaitingVerification': menunggu admin verifikasi bukti bayar
     * - e.payment_proof_url IS NOT NULL: sudah upload bukti (sudah bayar)
     *
     * EXCLUDED STATUSES:
     * - 'Pending': customer belum upload bukti bayar
     * - 'Approved': sudah di-approve admin
     * - 'Rejected': ditolak admin
     * - 'Cancelled': dibatalkan customer/admin
     *
     * JOINS:
     * - v_rental r: rental info (duration, price, end_time, status)
     * - booking b: booking_code
     * - users u: customer name, phone
     * - device d: device_name, category
     *
     * FIELDS:
     * - extension_id, rental_id, extra_days, status, created_at (dari rental_extension)
     * - duration_hours, price_per_day, end_time, rental_status (dari v_rental)
     * - booking_code, full_name, phone, device_name, category
     *
     * ORDER BY: created_at ASC (FIFO - paling lama menunggu dulu)
     * LIMIT: 100 (hard limit prevent memory overload)
     */
    $stmt = $pdo->prepare(
        "SELECT
            e.extension_id,
            e.rental_id,
            e.extra_days,
            e.status,
            e.created_at,
            r.duration_hours,
            r.price_per_day,
            r.end_time,
            r.rental_status,
            b.booking_code,
            u.full_name,
            u.phone,
            d.device_name,
            d.category
         FROM rental_extension e
         JOIN v_rental r
           ON r.rental_id = e.rental_id
         JOIN booking b
           ON b.booking_id = r.booking_id
         JOIN users u
           ON u.user_id = b.customer_id
         JOIN device d
           ON d.device_id = r.device_id
         WHERE e.status = 'AwaitingVerification'
           AND e.payment_proof_url IS NOT NULL
         ORDER BY e.created_at ASC
         LIMIT 100"
    );

    $stmt->execute();

    /**
     * BUILD RESPONSE DATA
     * ===================
     * Loop rows -> calculate derived fields -> build structured array.
     */
    $data = [];

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        /**
         * EXTRACT & CAST FIELDS
         * =====================
         */
        $extraDays = (int) $row['extra_days'];
        $currentDays = intdiv((int) $row['duration_hours'], 24);

        /**
         * PARSE END TIME
         * ==============
         * DB timestamp -> DateTimeImmutable untuk manipulasi & format.
         */
        $end = new DateTimeImmutable($row['end_time']);

        /**
         * BUILD EXTENSION OBJECT
         * ======================
         */
        $data[] = [
            'extension_id' => (int) $row['extension_id'],
            'rental_id' => (int) $row['rental_id'],
            'booking_code' => $row['booking_code'],
            'customer_name' => $row['full_name'],
            'phone' => $row['phone'],
            'device_name' => $row['device_name'],
            'category' => $row['category'],
            'rental_status' => $row['rental_status'],
            'extension_status' => $row['status'],
            /**
             * DERIVED FIELDS
             * ==============
             * current_days: durasi rental asli dalam hari (duration_hours / 24)
             * extra_days: tambahan hari yang diminta
             * total_days: total hari setelah extend
             */
            'current_days' => $currentDays,
            'extra_days' => $extraDays,
            'total_days' => $currentDays + $extraDays,
            /**
             * ADDITIONAL COST
             * ===============
             * price_per_day * extra_days
             * Float multiplication untuk precision.
             */
            'additional_cost' => (float) $row['price_per_day'] * $extraDays,
            /**
             * TIMESTAMPS (ISO 8601 / DATE_ATOM)
             * =================================
             * current_end_time: end_time rental saat ini
             * proposed_end_time: current_end_time + extra_days
             * created_at: kapan pengajuan dibuat
             */
            'current_end_time' => $end->format(DATE_ATOM),
            'proposed_end_time' => $end->modify("+{$extraDays} days")->format(DATE_ATOM),
            'created_at' => (new DateTimeImmutable($row['created_at']))->format(DATE_ATOM),
            /**
             * PAYMENT PROOF FLAG
             * ==================
             * Selalu true karena filter WHERE payment_proof_url IS NOT NULL
             */
            'payment_proof_uploaded' => true
        ];
    }

    /* =========================================
       2. JSON RESPONSE
       ========================================= */
    json_response([
        'success' => true,
        'data' => $data,
        'meta' => [
            'returned' => count($data),
            'limit' => 100
        ]
    ]);

} catch (Throwable $e) {

    /**
     * ERROR HANDLING
     * ==============
     * Log error detail untuk debugging.
     * Return generic 500 SERVER_ERROR.
     */
    error_log('Admin Extension List Error: ' . $e->getMessage());
    json_error('SERVER_ERROR', 'Gagal mengambil pengajuan Extend', 500);
}