<?php
/**
 * @file cancel.php
 * @description Customer API - Cancel Booking
 *
 * Endpoint untuk customer membatalkan booking yang belum dibayar (status Pending).
 * Hanya bisa cancel jika:
 * - payment_status = 'Pending' (belum dibayar, belum expired)
 * - fulfillment_status = 'Pending' (belum diverifikasi admin)
 *
 * METHOD: POST
 * AUTH: Customer session
 * CONTENT-TYPE: application/json
 *
 * REQUEST BODY:
 * {
 *   "booking_code": "BK-20240115-001",   // wajib, format uppercase alphanumeric 8 char
 *   "reason": "Saya tidak jadi sewa"      // wajib, 5-200 karakter
 * }
 *
 * RESPONSE SUCCESS (200):
 * {
 *   "success": true,
 *   "data": {
 *     "booking_code": "BK-20240115-001",
 *     "payment_status": "Cancelled",
 *     "fulfillment_status": "Cancelled",
 *     "cancel_reason": "Saya tidak jadi sewa"
 *   }
 * }
 *
 * BUSINESS RULES:
 * 1. Booking hanya bisa dibatalkan jika payment_status = 'Pending' DAN fulfillment_status = 'Pending'
 * 2. Customer hanya bisa cancel booking milik sendiri (customer_id match)
 * 3. Booking code format: 8 karakter uppercase alphanumeric (contoh: BK240115)
 * 4. Reason: 5-200 karakter
 * 5. Jika payment_method = 'QRIS' -> refund_status = 'UnderReview' (butuh review admin)
 * 6. Jika payment_method = 'Cash' -> refund_status = 'NotRequired' (tidak perlu refund)
 * 7. Rental terkait diupdate status = 'Cancelled' (hanya yang status 'Booked')
 *
 * LOCK ORDER (DEADLOCK PREVENTION):
 * 1. booking FOR UPDATE OF b, p (lock booking + payment atomik)
 * 2. payment UPDATE dengan WHERE payment_status = 'Pending' (optimistic lock)
 * 3. booking UPDATE dengan WHERE fulfillment_status = 'Pending' (optimistic lock)
 * 4. rental UPDATE (bulk, no conflict expected)
 *
 * STATE MACHINE (BOOKING):
 * Pending -(cancel)-> Cancelled
 *
 * STATE MACHINE (PAYMENT):
 * Pending -(cancel)-> Cancelled
 *
 * STATE MACHINE (RENTAL):
 * Booked -(cancel)-> Cancelled
 *
 * ERROR CODES:
 * - 400 INVALID_JSON
 * - 401 UNAUTHORIZED
 * - 404 NOT_FOUND (booking tidak ditemukan / bukan milik customer)
 * - 405 METHOD_NOT_ALLOWED
 * - 409 INVALID_STATUS_TRANSITION (payment bukan Pending, atau fulfillment bukan Pending, atau payment sudah expired/diproses)
 * - 422 VALIDATION_ERROR (booking_code format, reason length)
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
 * - bootstrap.php: Database ($pdo), helpers (require_login, read_json_body, json_response, json_error)
 * - functions/bookings.php: expire_unpaid_bookings() (sudah di-require di bootstrap)
 */
require_once __DIR__ . '/../../../app/includes/bootstrap.php';

/**
 * CACHE CONTROL
 * =============
 * Private, no-store: respons tidak boleh di-cache proxy/browser.
 * Data sensitif (booking info) harus fresh setiap request.
 */
header('Cache-Control: private, no-store');

/**
 * VALIDASI HTTP METHOD
 * ====================
 * Hanya POST allowed untuk cancel booking.
 */
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('METHOD_NOT_ALLOWED', 'Gunakan metode POST', 405);
}

/**
 * AUTENTIKASI CUSTOMER
 * ====================
 * require_login(['customer']):
 * 1. Validasi session aktif
 * 2. Cek role = 'customer'
 * 3. Cross-check role dengan database (prevent session tampering)
 * 4. Return $auth array dengan user_id
 */
$auth = require_login(['customer']);

/**
 * VALIDASI CUSTOMER_ID
 * ====================
 * Cast ke int, validasi >= 1.
 */
$customerId = (int) ($auth['user_id'] ?? 0);

if ($customerId < 1) {
    json_error('UNAUTHORIZED', 'Sesi customer tidak valid', 401);
}

/**
 * READ JSON INPUT
 * ===============
 */
$input = read_json_body();

/**
 * EXTRACT & SANITIZE INPUT
 * ========================
 * booking_code: uppercase, trim, validasi regex 8 char alphanumeric
 * reason: trim, validasi panjang 5-200 char
 */
$rawCode = $input['booking_code'] ?? null;
$rawReason = $input['reason'] ?? null;

$bookingCode = is_string($rawCode)
    ? strtoupper(trim($rawCode))
    : '';

$reason = is_string($rawReason)
    ? trim($rawReason)
    : '';

/**
 * VALIDASI BOOKING CODE FORMAT
 * ============================
 * Format: 8 karakter uppercase alphanumeric (A-Z, 0-9)
 * Contoh: BK240115, PS3RENTAL, dll
 */
if (!preg_match('/^[A-Z0-9]{8}$/', $bookingCode)) {
    json_error('VALIDATION_ERROR', 'Kode booking tidak valid', 422);
}

/**
 * VALIDASI REASON LENGTH
 * ======================
 * Minimal 5 karakter, maksimal 200 karakter.
 * mb_strlen untuk support multibyte (UTF-8).
 */
if (mb_strlen($reason) < 5 || mb_strlen($reason) > 200) {
    json_error('VALIDATION_ERROR', 'Alasan pembatalan harus 5 sampai 200 karakter', 422);
}

/**
 * DATABASE TRANSACTION
 * ====================
 * Semua operasi dalam transaksi atomic.
 */
try {

    /**
     * EXPIRE UNPAID BOOKINGS (CLEANUP)
     * ================================
     * expire_unpaid_bookings() dari functions/bookings.php:
     * - Update booking: payment Expired -> booking Cancelled
     * - Release device slots (rental status -> Cancelled)
     * - Hanya untuk booking lama yang belum bayar
     * Jalankan SEBELUM transaksi utama untuk membersihkan state.
     */
    expire_unpaid_bookings($pdo);

    /**
     * BEGIN TRANSACTION
     * =================
     */
    $pdo->beginTransaction();

    /* -----------------------------------------
       1. LOCK BOOKING & PAYMENT (FOR UPDATE)
       ----------------------------------------- */

    /**
     * SELECT ... FOR UPDATE OF b, p
     * =============================
     * Lock row booking DAN payment secara atomik (PostgreSQL specific).
     * Mencegah race condition: concurrent cancel/verify/expire pada booking sama.
     *
     * Columns:
     * - b.booking_id: PK booking
     * - b.fulfillment_status: status fulfillment (Pending/Confirmed/Shipped/Complete/Cancelled/Rejected)
     * - p.payment_id: PK payment
     * - p.payment_status: status payment (Pending/Confirmed/Expired/Cancelled/Rejected)
     *
     * WHERE:
     * - booking_code match (customer input)
     * - customer_id match (authorization: customer hanya akses booking sendiri)
     */
    $stmt = $pdo->prepare(
        "SELECT
            b.booking_id,
            b.fulfillment_status,
            p.payment_id,
            p.payment_status
         FROM booking b
         JOIN payment p
             ON p.booking_id = b.booking_id
         WHERE b.booking_code = :booking_code
           AND b.customer_id = :customer_id
         FOR UPDATE OF b, p"
    );

    $stmt->execute([
        'booking_code' => $bookingCode,
        'customer_id' => $customerId
    ]);

    $booking = $stmt->fetch();

    /**
     * VALIDASI: BOOKING DITEMUKAN
     * ===========================
     * Jika tidak ketemu: booking_code salah ATAU bukan milik customer ini.
     * Return 404 NOT_FOUND (tidak reveal apakah booking exist tapi bukan milik user).
     */
    if (!$booking) {
        $pdo->rollBack();
        json_error('NOT_FOUND', 'Booking tidak ditemukan', 404);
    }

    /**
     * VALIDASI STATUS TRANSITION
     * ==========================
     * Hanya boleh cancel jika:
     * - payment_status = 'Pending' (belum dibayar, belum expired)
     * - fulfillment_status = 'Pending' (belum diverifikasi admin)
     *
     * Jika payment sudah Confirmed/Expired/Cancelled -> tidak bisa cancel
     * Jika fulfillment sudah Confirmed/Shipped/Complete/Rejected -> tidak bisa cancel
     */
    if ($booking['payment_status'] !== 'Pending' || $booking['fulfillment_status'] !== 'Pending') {
        $pdo->rollBack();
        json_error('INVALID_STATUS_TRANSITION', 'Booking tidak dapat dibatalkan', 409);
    }

    $bookingId = (int) $booking['booking_id'];

    /* -----------------------------------------
       2. UPDATE PAYMENT STATUS -> CANCELLED
       ----------------------------------------- */

    /**
     * UPDATE PAYMENT
     * ==============
     * Set payment_status = 'Cancelled'
     * Set refund_status:
     * - QRIS -> 'UnderReview' (butuh review admin untuk refund ke payment gateway)
     * - Cash -> 'NotRequired' (tidak ada transfer, bayar di tempat)
     *
     * OPTIMISTIC LOCK:
     * WHERE payment_id = :payment_id
     *   AND payment_status = 'Pending' (harus masih Pending)
     *   AND (payment_expires_at IS NULL OR payment_expires_at > clock_timestamp()) (belum expired)
     *
     * clock_timestamp() = waktu aktual saat eksekusi (bukan transaction start)
     * Lebih akurat untuk expiry check.
     *
     * rowCount() harus 1 -> jika 0 berarti status sudah berubah (concurrent update)
     */
    $stmt = $pdo->prepare(
        "UPDATE payment
            SET payment_status = 'Cancelled',
                refund_status = CASE
                    WHEN payment_method = 'QRIS'
                        THEN 'UnderReview'
                    ELSE 'NotRequired'
                END
         WHERE payment_id = :payment_id
           AND payment_status = 'Pending'
           AND (
               payment_expires_at IS NULL
               OR payment_expires_at > clock_timestamp()
           )"
    );

    $stmt->execute([
        'payment_id' => $booking['payment_id']
    ]);

    if ($stmt->rowCount() !== 1) {
        $pdo->rollBack();

        json_error('INVALID_STATUS_TRANSITION', 'Pembayaran sudah diproses atau kedaluwarsa', 409);
    }

    /* -----------------------------------------
       3. UPDATE BOOKING FULFILLMENT -> CANCELLED
       ----------------------------------------- */

    /**
     * UPDATE BOOKING
     * ==============
     * Set fulfillment_status = 'Cancelled'
     * Set cancel_reason = :reason (alasan customer)
     * Set cancelled_at = clock_timestamp() (waktu cancel)
     *
     * OPTIMISTIC LOCK:
     * WHERE booking_id = :booking_id AND fulfillment_status = 'Pending'
     *
     * rowCount() harus 1 -> jika 0 throw exception (harusnya tidak terjadi karena sudah lock)
     */
    $stmt = $pdo->prepare(
        "UPDATE booking
            SET fulfillment_status  = 'Cancelled',
                cancel_reason = :reason,
                cancelled_at = clock_timestamp()
            WHERE booking_id = :booking_id AND fulfillment_status = 'Pending'"
    );

    $stmt->execute([
        'reason' => $reason,
        'booking_id' => $bookingId
    ]);

    if ($stmt->rowCount() !== 1) {
        throw new RuntimeException('Status booking gagal diperbarui');
    }

    /* -----------------------------------------
       4. UPDATE RENTALS -> CANCELLED
       ----------------------------------------- */

    /**
     * UPDATE RENTAL (BULK)
     * ====================
     * Set rental_status = 'Cancelled' untuk SEMUA rental di booking ini
     * HANYA yang status 'Booked' (belum aktif/shipped)
     *
     * rental_status 'Booked' -> 'Cancelled'
     * Rental lain (Rented/Overdue/Returned/Completed) tidak terpengaruh
     * (seharusnya tidak ada karena booking Pending -> rental Booked)
     */
    $stmt = $pdo->prepare(
        "UPDATE rental
         SET rental_status = 'Cancelled'
         WHERE booking_id = :booking_id
           AND rental_status = 'Booked'"
    );

    $stmt->execute([
        'booking_id' => $bookingId
    ]);

    /**
     * COMMIT TRANSACTION
     * ==================
     */
    $pdo->commit();

    /* -----------------------------------------
       5. SUCCESS RESPONSE
       ----------------------------------------- */

    /**
     * RESPONSE DATA
     * =============
     * Status 200 OK.
     * Return booking_code, status baru, dan reason.
     */
    json_response([
        'success' => true,
        'data' => [
            'booking_code' => $bookingCode,
            'payment_status' => 'Cancelled',
            'fulfillment_status' => 'Cancelled',
            'cancel_reason' => $reason
        ]
    ]);

} catch (Throwable $e) {

    /**
     * ERROR HANDLING & ROLLBACK
     * =========================
     */
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log(
        'Cancel Booking API Error: ' . $e->getMessage()
    );

    json_error('SERVER_ERROR', 'Gagal membatalkan booking', 500);
}