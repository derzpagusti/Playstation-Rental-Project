<?php
/**
 * @file active.php
 * @description Admin API - Get Active Rentals (Rented + Overdue)
 *
 * Endpoint untuk admin mengambil daftar rental yang sedang aktif:
 * - Rental status = 'Rented' (sedang disewa)
 * - Rental status = 'Overdue' (lewat waktu kembali)
 *
 * Digunakan untuk monitoring rental operations dashboard.
 *
 * METHOD: GET
 * AUTH: Admin/Owner session
 *
 * RESPONSE (200):
 * {
 *   "success": true,
 *   "data": [
 *     {
 *       "rental_id": 123,
 *       "booking_id": 456,
 *       "device_id": 7,
 *       "booking_code": "BKG-001",
 *       "full_name": "John Doe",
 *       "phone": "08123456789",
 *       "email": "john@example.com",
 *       "device_name": "PS5 - Unit 001",
 *       "category": "PS5",
 *       "rental_status": "Rented",
 *       "duration_days": 3,
 *       "start_time": "2024-01-15T10:00:00+07:00",
 *       "end_time": "2024-01-18T10:00:00+07:00",
 *       "rented_at": "2024-01-15T10:05:00+07:00",
 *       "total_cost": 450000.00,
 *       "late_fee": 0
 *     }
 *   ],
 *   "meta": {
 *     "total": 5,
 *     "server_now": "2024-01-16T10:30:00+07:00"
 *   }
 * }
 *
 * BUSINESS LOGIC:
 * 1. expire_unpaid_bookings($pdo): Auto-expire booking Pending > 1 jam
 * 2. mark_overdue($pdo): Auto-mark rental Overdue jika end_time < NOW()
 * 3. Filter: rental_status IN ('Rented','Overdue') + fulfillment_status='Complete' + payment_status='Paid'
 *    - Hanya rental yang sudah Complete (delivered) dan Paid
 *    - Exclude: Booked, Shipped, Returned, Cancelled
 *
 * LATE FEE CALCULATION:
 * - calculate_late_fee($end_time): hitung denda keterlambatan
 * - Berdasarkan end_time (waktu seharusnya kembali)
 * - Return integer rupiah (0 jika belum lewat)
 *
 * DATE FORMAT:
 * - PostgreSQL to_char dengan format ISO 8601 + timezone offset
 * - 'YYYY-MM-DD"T"HH24:MI:SSTZH:TZM' -> 2024-01-15T10:00:00+07:00
 *
 * SORTING:
 * - ORDER BY end_time ASC (yang paling cepat lewat dulu)
 * - Secondary: rental_id ASC (tie-breaker)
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
 * - Function helpers: expire_unpaid_bookings(), mark_overdue(), calculate_late_fee()
 * - Session start
 */
require_once __DIR__ . '/../../../../app/includes/bootstrap.php';

/**
 * HTTP RESPONSE HEADERS
 * =====================
 * Cache-Control: private, no-store
 * Mencegah caching data rental sensitif.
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
 * Query: SELECT 1 FROM users WHERE user_id = :user_id AND role = :role
 *
 * Alasan:
 * - Session bisa di-tamper (role diubah di client/browser)
 * - Cross-check memastikan role di DB masih admin/owner
 * - Jika mismatch -> 403 FORBIDDEN
 */
$auth = require_login(['admin', 'owner']);

// Memastikan akun admin masih valid di database
$stmt = $pdo->prepare(
    "SELECT 1
     FROM users
     WHERE user_id = :user_id AND role = :role"
);

$stmt->execute([
    'user_id' => (int) $auth['user_id'],
    'role' => $auth['role']
]);

if (!$stmt->fetchColumn()) {
    json_error('FORBIDDEN', 'Akun admin tidak valid', 403);
}

/**
 * MAIN TRY-CATCH BLOCK
 * ====================
 * Handle business logic functions + database query + error handling.
 */
try {
    /* =========================================
       1. AUTO-MAINTENANCE FUNCTIONS
       ========================================= */
    /**
     * EXPIRE UNPAID BOOKINGS
     * ======================
     * Fungsi: expire_unpaid_bookings($pdo)
     * - Auto-update booking status: Pending -> Expired
     * - Kondisi: payment_status='Pending' DAN created_at > 1 jam lalu
     * - Juga update rental status Booked -> Cancelled (via trigger/cascade)
     * - Dipanggil di setiap read endpoint untuk konsistensi state
     */
    expire_unpaid_bookings($pdo);

    /**
     * MARK OVERDUE RENTALS
     * ====================
     * Fungsi: mark_overdue($pdo)
     * - Auto-update rental status: Rented -> Overdue
     * - Kondisi: rental_status='Rented' DAN end_time < NOW()
     * - Dipanggil di setiap read endpoint untuk konsistensi state
     */
    mark_overdue($pdo);

    /* =========================================
       2. FETCH ACTIVE RENTALS
       ========================================= */
    /**
     * MAIN SELECT QUERY
     * =================
     * Dari view v_rental (sudah join booking, payment, users, device)
     * Join eksplisit untuk field tambahan: booking_code, user info, device info
     *
     * FILTER CONDITIONS:
     * - r.rental_status IN ('Rented', 'Overdue')  -- Hanya aktif/overdue
     * - b.fulfillment_status = 'Complete'         -- Sudah delivered
     * - p.payment_status = 'Paid'                 -- Sudah bayar
     *
     * EXCLUDED STATES:
     * - Booked: belum delivered (fulfillment = Confirmed/Shipped)
     * - Shipped: sedang diantar (fulfillment = Shipped)
     * - Returned: sudah selesai
     * - Cancelled: dibatalkan
     * - Payment != Paid: belum bayar / pending / expired
     *
     * FIELDS:
     * - rental_id, booking_id, device_id, rental_status, duration_hours
     * - booking_code (untuk display)
     * - full_name, phone, email (customer info)
     * - device_name, category (device info)
     * - start_time, end_time, rented_at (formatted ISO 8601 via to_char)
     * - total_cost (numeric)
     * - late_fee_end_time = r.end_time (untuk calculate_late_fee)
     *
     * DATE FORMAT (to_char):
     * 'YYYY-MM-DD"T"HH24:MI:SSTZH:TZM'
     * - YYYY-MM-DD: tanggal
     * - "T": literal T separator
     * - HH24:MI:SS: jam 24h menit detik
     * - TZH:TZM: timezone offset (contoh: +07:00)
     *
     * ORDER BY:
     * - end_time ASC: yang paling cepat deadline dulu (priority handling)
     * - rental_id ASC: tie-breaker konsisten
     */
    $stmt = $pdo->prepare(
        "SELECT
            r.rental_id,
            r.booking_id,
            r.device_id,
            r.rental_status,
            r.duration_hours,
            b.booking_code,
            u.full_name,
            u.phone,
            u.email,
            d.device_name,
            d.category,
            to_char(
                r.start_time,
                'YYYY-MM-DD\"T\"HH24:MI:SSTZH:TZM'
            ) AS start_time,

            to_char(
                r.end_time,
                'YYYY-MM-DD\"T\"HH24:MI:SSTZH:TZM'
            ) AS end_time,

            to_char(
                r.rented_at,
                'YYYY-MM-DD\"T\"HH24:MI:SSTZH:TZM'
            ) AS rented_at,

            r.total_cost,
            r.end_time AS late_fee_end_time

         FROM v_rental r
         JOIN booking b
           ON b.booking_id = r.booking_id
         JOIN payment p
           ON p.booking_id = b.booking_id
         JOIN users u
           ON u.user_id = b.customer_id
         JOIN device d
           ON d.device_id = r.device_id

         WHERE r.rental_status IN ('Rented', 'Overdue')
           AND b.fulfillment_status = 'Complete'
           AND p.payment_status = 'Paid'

         ORDER BY r.end_time ASC, r.rental_id ASC"
    );

    $stmt->execute();

    /**
     * BUILD RESPONSE DATA
     * ===================
     * Loop rows -> build structured array dengan type casting.
     */
    $rentals = [];

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $rentals[] = [
            'rental_id' => (int) $row['rental_id'],
            'booking_id' => (int) $row['booking_id'],
            'device_id' => (int) $row['device_id'],
            'booking_code' => $row['booking_code'],
            'full_name' => $row['full_name'],
            'phone' => $row['phone'],
            'email' => $row['email'],
            'device_name' => $row['device_name'],
            'category' => $row['category'],
            'rental_status' => $row['rental_status'],
            /**
             * DURATION DAYS
             * ===========
             * duration_hours dari DB (integer jam)
             * Convert ke hari: intdiv(hours, 24) = floor division
             * Contoh: 72 jam -> 3 hari, 50 jam -> 2 hari
             */
            'duration_days' => intdiv(
                (int) $row['duration_hours'], 24
            ),
            'start_time' => $row['start_time'],
            'end_time' => $row['end_time'],
            'rented_at' => $row['rented_at'],
            'total_cost' => (float) $row['total_cost'],
            /**
             * LATE FEE CALCULATION
             * ====================
             * calculate_late_fee($end_time):
             * - Input: end_time (timestamp string dari DB)
             * - Logic: jika NOW() > end_time, hitung selisih hari * denda_per_hari
             * - Return: integer rupiah (0 jika belum lewat)
             * - Fungsi defined di app/includes/bootstrap.php atau functions
             */
            'late_fee' => calculate_late_fee($row['late_fee_end_time'])
        ];
    }

    /* =========================================
       3. JSON RESPONSE
       ========================================= */
    json_response([
        'success' => true,
        'data' => $rentals,
        'meta' => [
            'total' => count($rentals),
            /**
             * SERVER TIMESTAMP
             * ================
             * Waktu server (Asia/Jakarta) format ISO 8601 (DATE_ATOM)
             * Digunakan frontend untuk:
             * - Sync clock (detect time drift)
             * - Real-time countdown timer late fee
             * - Last updated indicator
             */
            'server_now' => (new DateTimeImmutable(
                'now', new DateTimeZone('Asia/Jakarta')
            ))->format(DATE_ATOM)
        ]
    ]);

} catch (Throwable $e) {

    /**
     * ERROR HANDLING
     * ==============
     * Log error detail untuk debugging.
     * Return generic 500 SERVER_ERROR.
     */
    error_log('Admin Activate Rentals Error: ' . $e->getMessage());
    json_error('SERVER_ERROR', 'Gagal mengambil rental aktif', 500);
}