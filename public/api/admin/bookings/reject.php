<?php
/**
 * @file reject.php
 * @description Admin Booking Reject API Endpoint
 *
 * Endpoint untuk admin menolak booking (reject order) pada status Pending.
 * Membatalkan booking, payment, dan rental items secara atomic.
 *
 * FLOW REJECT:
 * 1. Validasi input: booking_id + reason (wajib, string 5-200 char)
 * 2. Begin transaction + FOR UPDATE locks
 * 3. Lock & validate booking: fulfillment_status='Pending'
 * 4. Validate payment status based on payment_method:
 *    - QRIS: payment_status='AwaitingVerification' (customer upload proof, admin reject)
 *    - Cash: payment_status='Pending' (belum bayar, admin reject)
 * 5. Lock & validate rentals: semua status='Booked' (belum diproses)
 * 6. Update payment: status='Rejected', refund_status='UnderReview' (QRIS) / 'NotRequired' (Cash)
 * 7. Update rentals: status='Cancelled' (WHERE booking_id AND status='Booked')
 * 8. Update booking: fulfillment_status='Cancelled', cancel_reason, cancelled_at, staff_id
 * 9. Commit transaction
 *
 * SECURITY FEATURES:
 * - require_login(['admin', 'owner'])
 * - Reason required: min 5, max 200 karakter (trimmed)
 * - Row-level locking: FOR UPDATE OF b,p (booking+payment), FOR UPDATE (rentals)
 * - Status transition validation: hanya Pending -> Cancelled
 * - Payment method specific validation (QRIS vs Cash)
 * - Optimistic locks via WHERE conditions on updates
 * - Transaction atomicity
 * - Cache-Control: private, no-store
 *
 * REQUEST:
 * POST /api/admin/bookings/reject.php
 * Content-Type: application/json
 * Body: { "booking_id": int, "reason": "string (5-200 chars)" }
 *
 * SUCCESS RESPONSE (200):
 * {
 *   "success": true,
 *   "data": {
 *     "booking_id": int,
 *     "booking_code": "string",
 *     "payment_status": "Rejected",
 *     "fulfillment_status": "Cancelled",
 *     "cancel_reason": "string"
 *   }
 * }
 *
 * ERROR RESPONSES:
 * - 405: METHOD_NOT_ALLOWED
 * - 422: VALIDATION_ERROR (booking_id invalid / reason missing/invalid length)
 * - 404: NOT_FOUND
 * - 409: INVALID_STATUS_TRANSITION (wrong fulfillment/payment/rental status)
 * - 500: SERVER_ERROR
 *
 * KEY DIFFERENCES FROM OTHER BOOKING APIs:
 * ==========================
 * - verify.php: Approve payment (Pending -> Paid, Confirmed)
 * - reject.php: Reject payment (Pending -> Cancelled, Rejected)
 * - reject.php requires REASON (mandatory, 5-200 chars)
 * - reject.php sets refund_status: UnderReview (QRIS) / NotRequired (Cash)
 * - reject.php cancels ALL rentals in booking (Booked -> Cancelled)
 * - Only works on fulfillment_status='Pending' (before any processing)
 *
 * REFUND STATUS LOGIC:
 * ====================
 * QRIS payment rejected:
 * - payment_status = 'Rejected'
 * - refund_status = 'UnderReview' (admin perlu review refund manual/bank transfer)
 *
 * Cash payment rejected:
 * - payment_status = 'Rejected'
 * - refund_status = 'NotRequired' (tidak ada uang yg dikirim customer)
 *
 * @author NovaPS Team
 * @version 1.0.0
 */

declare(strict_types=1);

/**
 * LOAD BOOTSTRAP
 * ==============
 * Memuat koneksi database ($pdo), helper functions (json_response, json_error, require_login, read_json_body),
 * dan inisialisasi session.
 */
require_once __DIR__ . '/../../../../app/includes/bootstrap.php';

/**
 * CACHE CONTROL
 * =============
 * private, no-store: prevent caching sensitive rejection data.
 */
header('Cache-Control: private, no-store');

/**
 * VALIDASI HTTP METHOD
 * ====================
 * Hanya POST allowed untuk mutating operation.
 */
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('METHOD_NOT_ALLOWED', 'Gunakan method POST', 405);
}

/**
 * AUTENTIKASI & AUTHORIZATION
 * ===========================
 * require_login(['admin', 'owner']) validasi session & role.
 */
$auth = require_login(['admin', 'owner']);

/**
 * BACA & VALIDASI JSON BODY
 * =========================
 */
$input = read_json_body();

/**
 * VALIDASI BOOKING_ID
 * ===================
 * filter_var dengan FILTER_VALIDATE_INT + min_range=1.
 */
$bookingId = filter_var($input['booking_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

/**
 * VALIDASI REASON (ALASAN PENOLAKAN)
 * ==================================
 * - WAJIB present (is_string check)
 * - trim() untuk remove whitespace
 * - mb_strlen untuk UTF-8 safe length check
 * - Min 5 karakter, Max 200 karakter
 * - Return 422 VALIDATION_ERROR jika invalid
 */
$reason = $input['reason'] ?? null;

if ($bookingId === false || $bookingId === null) {
    json_error('VALIDATION_ERROR', 'Booking ID tidak valid', 422);
}

if (!is_string($reason)) {
    json_error('VALIDATION_ERROR', 'Alasan penolakan wajib diisi', 422);
}

$reason = trim($reason);

if (mb_strlen($reason) < 5 || mb_strlen($reason) > 200) {
    json_error('VALIDATION_ERROR', 'Alasan penolakan harus minimal 5 sampai 200 karakter', 422);
}

try {
    /**
     * BEGIN TRANSACTION
     * =================
     * Semua operasi dalam satu transaksi atomic.
     */
    $pdo->beginTransaction();

    /**
     * STEP 1: LOCK & VALIDATE BOOKING + PAYMENT
     * =========================================
     * FOR UPDATE OF b, p lock booking & payment rows.
     * Select: booking_id, booking_code, fulfillment_status, payment_id, payment_method, payment_status
     * Validasi: fulfillment_status = 'Pending' (hanya pending yang bisa ditolak)
     */
    $stmt = $pdo->prepare(
        "SELECT
            b.booking_id,
            b.booking_code,
            b.fulfillment_status,
            p.payment_id,
            p.payment_method,
            p.payment_status
         FROM booking b
         JOIN payment p
           ON p.booking_id = b.booking_id
         WHERE b.booking_id = :booking_id
         FOR UPDATE OF b, p"
    );

    $stmt->execute(['booking_id' => $bookingId]);
    $booking = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$booking) {
        $pdo->rollBack();
        json_error('NOT_FOUND', 'Booking tidak ditemukan', 404);
    }

    if ($booking['fulfillment_status'] !== 'Pending') {
        $pdo->rollBack();
        json_error('INVALID_STATUS_TRANSITION', 'Hanya booking Pending yang dapat ditolak', 409);
    }

    /**
     * STEP 2: VALIDATE PAYMENT STATUS BY METHOD
     * =========================================
     * Match expression (PHP 8.0+) untuk validasi payment status berdasarkan method:
     *
     * QRIS:
     * - Customer sudah upload proof -> payment_status='AwaitingVerification'
     * - Admin reject -> valid (customer claim bayar tapi admin tolak)
     *
     * Cash:
     * - Customer belum bayar -> payment_status='Pending'
     * - Admin reject -> valid (batalkan pesanan cash)
     *
     * Default: false (method tidak dikenali)
     *
     * Kenapa beda? QRIS customer *claim* sudah bayar (upload proof),
     * Cash customer *belum* bayar. Keduanya bisa di-reject admin.
     */
    $allowedPayment = match ($booking['payment_method']) {
        'QRIS' => $booking['payment_status'] === 'AwaitingVerification',
        'Cash' => $booking['payment_status'] === 'Pending',
        default => false
    };

    if (!$allowedPayment) {
        $pdo->rollBack();
        json_error('INVALID_STATUS_TRANSITION', 'Pembayaran tidak dapat ditolak pada status sekarang', 409);
    }

    /**
     * STEP 3: LOCK & VALIDATE RENTALS
     * ===============================
     * FOR UPDATE lock rental rows (ordered by rental_id).
     * Validasi: SEMUA rental_status = 'Booked' (belum diproses sama sekali)
     * Jika ada yang sudah Rented/Overdue/Returned -> tidak bisa reject.
     */
    $stmt = $pdo->prepare(
        "SELECT rental_id, rental_status
         FROM rental
         WHERE booking_id = :booking_id
         ORDER BY rental_id
         FOR UPDATE"
    );

    $stmt->execute(['booking_id' => $bookingId]);
    $rentals = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (!$rentals) {
        $pdo->rollBack();
        json_error('INVALID_STATUS_TRANSITION', 'Booking tidak memiliki rental', 409);
    }

    foreach ($rentals as $rental) {
        if ($rental['rental_status'] !== 'Booked') {
            $pdo->rollBack();
            json_error('INVALID_STATUS_TRANSITION', 'Booking memiliki perangkat yang sudah diproses', 409);
        }
    }

    /**
     * STEP 4: UPDATE PAYMENT -> REJECTED
     * ==================================
     * Update payment:
     * - payment_status = 'Rejected'
     * - refund_status = CASE:
     *     WHEN payment_method = 'QRIS' THEN 'UnderReview' (butuh review refund manual)
     *     ELSE 'NotRequired' (Cash - tidak ada uang transfer)
     * WHERE payment_id = :payment_id AND payment_status = :old_status (optimistic lock)
     * RowCount harus 1.
     */
    $stmt = $pdo->prepare(
        "UPDATE payment
     SET payment_status = 'Rejected',
         refund_status = CASE
             WHEN payment_method = 'QRIS'
                 THEN 'UnderReview'
             ELSE 'NotRequired'
         END
     WHERE payment_id = :payment_id
       AND payment_status = :old_status"
    );

    $stmt->execute([
        'payment_id' => $booking['payment_id'],
        'old_status' => $booking['payment_status']
    ]);

    if ($stmt->rowCount() !== 1) {
        throw new RuntimeException('Gagal menolak pembayaran');
    }

    /**
     * STEP 5: UPDATE RENTALS -> CANCELLED
     * ===================================
     * Update SEMUA rental dalam booking:
     * - rental_status = 'Cancelled'
     * WHERE booking_id = :booking_id AND rental_status = 'Booked'
     * RowCount harus == jumlah rentals (semua harus Booked).
     */
    $stmt = $pdo->prepare(
        "UPDATE rental
         SET rental_status = 'Cancelled'
         WHERE booking_id = :booking_id AND rental_status = 'Booked'"
    );

    $stmt->execute(['booking_id' => $bookingId]);

    if ($stmt->rowCount() !== count($rentals)) {
        throw new RuntimeException('Gagal membatalkan rental');
    }

    /**
     * STEP 6: UPDATE BOOKING -> CANCELLED
     * ===================================
     * Update booking:
     * - fulfillment_status = 'Cancelled'
     * - cancel_reason = :reason (alasan dari admin)
     * - cancelled_at = clock_timestamp()
     * - staff_id = :staff_id (admin yang reject)
     * WHERE booking_id = :booking_id AND fulfillment_status = 'Pending' (optimistic lock)
     * RowCount harus 1.
     */
    $stmt = $pdo->prepare(
        "UPDATE booking
         SET fulfillment_status = 'Cancelled',
             cancel_reason = :reason,
             cancelled_at = clock_timestamp(),
             staff_id = :staff_id
         WHERE booking_id = :booking_id
           AND fulfillment_status = 'Pending'"
    );

    $stmt->execute([
        'reason' => $reason,
        'staff_id' => (int) $auth['user_id'],
        'booking_id' => $bookingId
    ]);

    if ($stmt->rowCount() !== 1) {
        throw new RuntimeException('Gagal memperbarui booking');
    }

    /**
     * COMMIT TRANSACTION
     * ==================
     */
    $pdo->commit();

    /**
     * SUCCESS RESPONSE
     * ================
     */
    json_response([
        'success' => true,
        'data' => [
            'booking_id' => $bookingId,
            'booking_code' => $booking['booking_code'],
            'payment_status' => 'Rejected',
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

    error_log('Admin Reject Error: ' . $e->getMessage());
    json_error('SERVER_ERROR', 'Gagal menolak booking', 500);
}