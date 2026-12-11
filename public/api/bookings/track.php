<?php
/**
 * @file track.php
 * @description Customer API - Track Booking Status (Cek Status Pesanan)
 *
 * Endpoint untuk customer (atau guest dengan kode booking + no HP)
 * mengecek status pesanan lengkap dengan timeline dan detail rental.
 *
 * METHOD: POST
 * AUTH: None (public - but requires booking_code + phone)
 * CONTENT-TYPE: application/json
 *
 * REQUEST BODY:
 * {
 *   "booking_code": "BK20250120",  // 8 char alfanumerik
 *   "phone": "081234567890"         // format Indonesia 08xx
 * }
 *
 * RESPONSE (200):
 * {
 *   "success": true,
 *   "data": {
 *     "booking_code": "BK20250120",
 *     "created_at": "2025-01-20T10:00:00+07:00",
 *     "fulfillment_status": "Delivered",
 *     "scheduled_at": "2025-01-25T14:00:00+07:00",
 *     "shipped_at": "2025-01-25T13:30:00+07:00",
 *     "completed_at": null,
 *     "cancel_reason": null,
 *     "cancelled_at": null,
 *     "payment_method": "QRIS",
 *     "payment_proof_uploaded": false,
 *     "payment_verified": false,
 *     "payment": {
 *       "status": "Pending",
 *       "expires_at": "2025-01-20T10:05:00+07:00",
 *       "seconds_left": 120
 *     },
 *     "rental_subtotal": 100000,
 *     "shipping_cost": 15000,
 *     "delivery_distance_meters": 5000,
 *     "delivery_duration_seconds": 900,
 *     "total_cost": 115000,
 *     "items": [
 *       {
 *         "device_id": 12,
 *         "device_name": "PS5 Disc Edition",
 *         "category": "PS5",
 *         "start_time": "2025-01-25T14:00:00+07:00",
 *         "end_time": "2025-01-27T14:00:00+07:00",
 *         "duration_days": 2,
 *         "duration_hours": 48,
 *         "price_per_day": 50000,
 *         "total_cost": 100000,
 *         "rental_status": "Booked",
 *         "timeline": [...]
 *       }
 *     ]
 *   }
 * }
 *
 * BUSINESS LOGIC:
 *
 * 1. NO AUTH REQUIRED:
 *    - Public endpoint (guest check)
 *    - Validasi: booking_code + phone (normalized to 08xx)
 *    - Booking code: 8 char uppercase alfanumerik
 *    - Phone: Indonesia format 08xxxxxxxxxx (10-15 digit)
 *
 * 2. DATA REFRESH (Before Query):
 *    - expire_unpaid_bookings(): cleanup booking expired
 *    - mark_overdue(): update rental status Overdue
 *
 * 3. QUERY STRUCTURE:
 *    - FROM booking b
 *    - JOIN users u (customer_id = user_id) -> filter by phone
 *    - JOIN payment p (booking_id)
 *    - JOIN v_rental r (booking_id) -> VIEW rental dengan computed fields
 *    - JOIN device d (device_id)
 *    - WHERE booking_code = ? AND u.phone = ?
 *    - ORDER BY device_id ASC
 *
 * 4. VIEW v_rental:
 *    - Computed: rental_status, total_cost, end_time, overdue_at, etc
 *    - Base: rental table + business logic
 *
 * 5. TIMELINE BUILDING:
 *    - build_timeline() dari app/functions/bookings.php
 *    - Array of {status, at} chronological
 *    - Status: Booked, Rented, Overdue, Returned, Delivered, Cancelled, Expired
 *
 * 6. CANCELLED/EXPIRED HANDLING:
 *    - Jika rental_status='Cancelled' DAN (cancelled_at ATAU payment Expired)
 *    - Tambah timeline 'Cancelled' dengan timestamp cancelled_at/expires_at
 *
 * 7. PAYMENT COUNTDOWN:
 *    - seconds_left: calculated server-side via SQL EXTRACT EPOCH
 *    - GREATEST(0, CEIL(...)) -> tidak negatif
 *    - Hanya untuk status 'Pending', lain = 0/null
 *
 * 8. BOOLEAN NORMALIZATION:
 *    - Postgres boolean -> PHP true/false via isTruthy helper
 *    - payment_proof_uploaded, payment_verified
 *
 * ERROR CODES:
 * - 405 METHOD_NOT_ALLOWED
 * - 422 VALIDATION_ERROR (invalid format booking_code/phone)
 * - 404 NOT_FOUND (booking not found or phone mismatch)
 * - 500 SERVER_ERROR
 *
 * CACHING:
 * - header('Cache-Control: private, no-store') -> no browser cache
 * - Data real-time, sensitive
 *
 * @author NovaPS Team
 * @version 1.0.0
 */

declare(strict_types=1);

/**
 * BOOTSTRAP
 * =========
 * Memuat:
 * - bootstrap.php: Database ($pdo), helpers (read_json_body, json_response, json_error, normalize_phone)
 * - functions/bookings.php: expire_unpaid_bookings(), mark_overdue(), build_timeline()
 */
require_once __DIR__ . '/../../../app/includes/bootstrap.php';

/**
 * CACHE CONTROL HEADER
 * ====================
 * Private, no-store: data sensitif, jangan di-cache browser/CDN.
 * Real-time status tracking, harus fresh setiap request.
 * Menghindari caching yang menyebabkan customer melihat status lama.
 */
header('Cache-Control: private, no-store');

/**
 * VALIDASI HTTP METHOD
 * ====================
 * Hanya POST allowed untuk track booking.
 */
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error(
        'METHOD_NOT_ALLOWED',
        'Gunakan metode POST',
        405
    );
}

/**
 * READ JSON INPUT & VALIDASI
 * ==========================
 */
$input = read_json_body();

$rawCode = $input['booking_code'] ?? null;
$rawPhone = $input['phone'] ?? null;

/**
 * VALIDASI TIPE DATA
 * ==================
 * Keduanya wajib string.
 */
if (!is_string($rawCode) || !is_string($rawPhone)) {
    json_error(
        'VALIDATION_ERROR',
        'Kode booking dan nomor HP wajib berupa teks',
        422
    );
}

/**
 * NORMALIZE BOOKING CODE
 * ======================
 * Uppercase + trim untuk konsistensi.
 * Format: 8 karakter uppercase alphanumeric (A-Z, 0-9).
 */
$bookingCode = strtoupper(trim($rawCode));

/**
 * NORMALIZE PHONE NUMBER
 * ======================
 * normalize_phone() dari bootstrap.php:
 * - Hapus karakter non-digit
 * - Convert 62xxx -> 08xxx
 * - Validate panjang 10-15 digit
 * Return normalized phone atau empty string jika invalid.
 */
$phone = normalize_phone($rawPhone);

/**
 * VALIDASI FORMAT KETAT
 * =====================
 * - booking_code: 8 char uppercase alphanumeric
 * - phone: format Indonesia 08xxxxxxxxxx (10-15 digit, diawali 08)
 */
if (
    !preg_match('/^[A-Z0-9]{8}$/', $bookingCode) ||
    !preg_match('/^08\d{8,13}$/', $phone)
) {
    json_error(
        'VALIDATION_ERROR',
        'Kode booking atau format nomor HP tidak valid',
        422
    );
}

/**
 * DATABASE OPERATIONS
 * ===================
 */
try {

    /**
     * DATA REFRESH (CLEANUP) - SEBELUM QUERY UTAMA
     * ============================================
     * 1. expire_unpaid_bookings(): cleanup booking yang payment Expired
     *    - Update booking: payment Expired -> booking Cancelled
     *    - Release device slots (rental status -> Cancelled)
     *
     * 2. mark_overdue(): update rental status jadi Overdue
     *    - Cek rental dengan end_time < now DAN status Booked/Rented
     *    - Update status -> Overdue
     *
     * Jalankan SEBELUM query utama agar data yang dikembalikan up-to-date.
     * Ini memastikan status tracking real-time dan akurat.
     */

    // 1. Expire unpaid bookings (cleanup pending payments)
    expire_unpaid_bookings($pdo);

    // 2. Mark overdue rentals (update status jadi Overdue)
    mark_overdue($pdo);

    /**
     * MAIN QUERY - COMPLEX JOIN
     * =========================
     * Query kompleks dengan JOIN multi-table dan computed fields.
     *
     * Tables:
     * - booking b: main booking info
     * - users u: customer phone (untuk verifikasi ownership)
     * - payment p: payment info, expiry, proof, verification
     * - v_rental r: VIEW rental dengan computed fields (status, cost, timeline timestamps)
     * - device d: device info (name, category)
     *
     * Key Features:
     * - to_char() dengan format ISO 8601 'YYYY-MM-DD"T"HH24:MI:SSTZH:TZM' untuk semua timestamp
     * - seconds_left: calculated di SQL via EXTRACT EPOCH (server-side, akurat)
     * - payment_proof_uploaded: boolean dari (payment_proof_url IS NOT NULL)
     * - payment_verified: boolean dari (payment_verified_at IS NOT NULL)
     * - ORDER BY device_id ASC untuk konsistensi
     */
    $stmt = $pdo->prepare(
        "SELECT
            b.booking_code,
            b.fulfillment_status,
            b.shipping_cost,
            b.delivery_distance_meters,
            b.delivery_duration_seconds,
            to_char(
                b.scheduled_at,
                'YYYY-MM-DD\"T\"HH24:MI:SSTZH:TZM'
            ) AS scheduled_at,
            to_char(
                b.shipped_at,
                'YYYY-MM-DD\"T\"HH24:MI:SSTZH:TZM'
            ) AS shipped_at,
            to_char(
                b.completed_at,
                'YYYY-MM-DD\"T\"HH24:MI:SSTZH:TZM'
            ) AS completed_at,
            b.cancel_reason,
            to_char(
                b.cancelled_at,
                'YYYY-MM-DD\"T\"HH24:MI:SSTZH:TZM'
            ) AS cancelled_at,
            to_char(
                b.created_at,
                'YYYY-MM-DD\"T\"HH24:MI:SSTZH:TZM'
            ) AS created_at,

            p.payment_method,
            p.payment_status,
            to_char(
                p.payment_expires_at,
                'YYYY-MM-DD\"T\"HH24:MI:SSTZH:TZM'
            ) AS payment_expires_at,

            CASE
                WHEN p.payment_expires_at IS NULL THEN NULL
                WHEN p.payment_status = 'Pending' THEN
                    GREATEST(
                        0,
                        CEIL(EXTRACT(EPOCH FROM (
                            p.payment_expires_at -
                            statement_timestamp()
                        )))
                    )::integer
                ELSE 0
            END AS seconds_left,

            (p.payment_proof_url IS NOT NULL)
                AS payment_proof_uploaded,

            (p.payment_verified_at IS NOT NULL)
                AS payment_verified,

            r.device_id,
            d.device_name,
            d.category,
            r.duration_hours,
            r.price_per_day,
            r.total_cost,
            r.rental_status,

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

            to_char(
                r.overdue_at,
                'YYYY-MM-DD\"T\"HH24:MI:SSTZH:TZM'
            ) AS overdue_at,

            to_char(
                r.returned_at,
                'YYYY-MM-DD\"T\"HH24:MI:SSTZH:TZM'
            ) AS returned_at

         FROM booking b

         JOIN users u
            ON u.user_id = b.customer_id

         JOIN payment p
            ON p.booking_id = b.booking_id

         JOIN v_rental r
            ON r.booking_id = b.booking_id

         JOIN device d
            ON d.device_id = r.device_id

         WHERE b.booking_code = :booking_code
           AND u.phone = :phone

         ORDER BY r.device_id ASC"
    );

    $stmt->execute([
        'booking_code' => $bookingCode,
        'phone' => $phone
    ]);

    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    /**
     * VALIDASI: BOOKING DITEMUKAN
     * ===========================
     * Jika tidak ketemu: booking_code salah ATAU phone tidak cocok.
     * Return 404 NOT_FOUND (tidak reveal detail mana yang salah).
     */
    if (!$rows) {
        json_error(
            'NOT_FOUND',
            'Pesanan tidak ditemukan. Periksa kode booking dan nomor HP.',
            404
        );
    }

    /**
     * BUILD RESPONSE
     * ==============
     * $first = row pertama (data level booking, sama untuk semua row)
     * Loop $rows untuk build items (per device/rental).
     */
    $first = $rows[0]; // Data booking level (same for all rows)

    $items = [];
    $grandTotal = 0.0;

    foreach ($rows as $row) {
        $durationHours = (int) $row['duration_hours'];
        $itemCost = (float) $row['total_cost'];

        $grandTotal += $itemCost;

        /**
         * BUILD TIMELINE
         * ==============
         * build_timeline() dari app/functions/bookings.php:
         * - Input: row rental dengan timestamps (booked_at, rented_at, overdue_at, returned_at, dll)
         * - Output: array of {status, at} chronological
         * - Status: Booked, Rented, Overdue, Returned, Delivered, Cancelled, Expired
         */
        $timeline = build_timeline($row);

        /**
         * HANDLE CANCELLED/EXPIRED TIMELINE
         * =================================
         * Khusus untuk rental yang dibatalkan:
         * - rental_status = 'Cancelled' DAN
         * - (cancelled_at tidak null ATAU payment_status = 'Expired')
         *
         * Tambahkan entry 'Cancelled' ke timeline dengan timestamp:
         * - cancelled_at jika ada
         * - fallback ke payment_expires_at (untuk expired)
         *
         * Ini memastikan timeline lengkap untuk booking yang dibatalkan/expired.
         */
        if (
            $row['rental_status'] === 'Cancelled' &&
            ($first['cancelled_at'] !== null ||
             $first['payment_status'] === 'Expired')
        ) {
            $timeline[] = [
                'status' => 'Cancelled',
                'at' => $first['cancelled_at'] ??
                    $first['payment_expires_at']
            ];
        }

        $items[] = [
            'device_id' => (int) $row['device_id'],
            'device_name' => $row['device_name'],
            'category' => $row['category'],

            'start_time' => $row['start_time'],
            'end_time' => $row['end_time'],

            'duration_days' => intdiv($durationHours, 24),
            'duration_hours' => $durationHours,

            'price_per_day' => (float) $row['price_per_day'],
            'total_cost' => $itemCost,

            'rental_status' => $row['rental_status'],
            'timeline' => $timeline
        ];
    }

    /**
     * BOOLEAN NORMALIZATION HELPER
     * ============================
     * Postgres boolean (t/f) -> PHP true/false.
     * PDO return 't'/'f' string untuk boolean column.
     * isTruthy: check against [true, 1, '1', 't', 'true'] (strict comparison).
     */
    $isTruthy = static fn(mixed $value): bool =>
        in_array(
            $value,
            [true, 1, '1', 't', 'true'],
            true
        );

    /**
     * SUCCESS RESPONSE
     * ================
     * Status 200 OK.
     * Return semua detail booking, payment, dan items dengan timeline.
     */
    json_response([
        'success' => true,
        'data' => [
            'booking_code' => (string) $first['booking_code'],
            'created_at' => $first['created_at'],
            'fulfillment_status' => $first['fulfillment_status'],
            'scheduled_at' => $first['scheduled_at'],
            'shipped_at' => $first['shipped_at'],
            'completed_at' => $first['completed_at'],

            'cancel_reason' => $first['cancel_reason'],
            'cancelled_at' => $first['cancelled_at'],

            'payment_method' => $first['payment_method'],

            'payment_proof_uploaded' => $isTruthy(
                $first['payment_proof_uploaded']
            ),

            'payment_verified' => $isTruthy(
                $first['payment_verified']
            ),

            'payment' => [
                'status' => $first['payment_status'],
                'expires_at' => $first['payment_expires_at'],
                'seconds_left' =>
                    $first['seconds_left'] !== null
                        ? (int) $first['seconds_left']
                        : null
            ],
            'rental_subtotal' => $grandTotal,
            'shipping_cost' => (int) $first['shipping_cost'],
            'delivery_distance_meters' =>
                $first['delivery_distance_meters'] !== null
                    ? (int) $first['delivery_distance_meters']
                    : null,
            'delivery_duration_seconds' =>
                $first['delivery_duration_seconds'] !== null
                    ? (int) $first['delivery_duration_seconds']
                    : null,
            'total_cost' =>
                $grandTotal + (int) $first['shipping_cost'],
            'items' => $items
        ]
    ]);

} catch (Throwable $e) {

    /**
     * ERROR HANDLING
     * ==============
     * Log error detail untuk debugging.
     * Return generic SERVER_ERROR ke client.
     */
    error_log(
        'Booking Track API Error: ' . $e->getMessage()
    );

    json_error(
        'SERVER_ERROR',
        'Status pesanan gagal diambil',
        500
    );
}