<?php
/**
 * @file refund.php
 * @description Admin Booking Refund Management API Endpoint
 *
 * Endpoint untuk admin mengelola proses refund booking yang dibatalkan (QRIS only).
 * Multi-action state machine untuk refund workflow.
 *
 * REFUND STATE MACHINE:
 * =====================
 * Hanya untuk booking QRIS dengan fulfillment_status='Cancelled' DAN
 * payment_status IN ('Rejected', 'Expired', 'Cancelled')
 *
 * State Transitions:
 *
 * UnderReview (initial setelah reject QRIS)
 *   ├── confirm_received  --> Pending    (admin confirm uang diterima customer, input amount+date)
 *   ├── not_required      --> NotRequired (admin: customer tidak minta refund / beda kasus)
 *   └── reopen            --> UnderReview (admin: buka lagi review, dari NotRequired)
 *
 * Pending (menunggu admin transfer refund)
 *   └── mark_refunded     --> Refunded   (admin confirm dana sudah dikembalikan, butuh refund_confirmed=true)
 *
 * Refunded (final)
 * NotRequired (final - no refund needed)
 *
 * SECURITY FEATURES:
 * - require_login(['admin', 'owner'])
 * - Action validation: whitelist ['confirm_received','not_required','reopen','mark_refunded']
 * - Note required: 5-255 chars untuk audit trail
 * - confirm_received: amount (positive integer regex) + received_at (datetime, not future)
 * - mark_refunded: refund_confirmed=true explicit required
 * - Row-level locking: FOR UPDATE OF b,p (booking+payment)
 * - Optimistic lock via WHERE refund_status = :old_status
 * - Transaction atomicity
 * - Cache-Control: private, no-store
 *
 * REQUEST:
 * POST /api/admin/bookings/refund.php
 * Content-Type: application/json
 * Body options:
 *   1. confirm_received: { booking_id, action:"confirm_received", note:"...", amount:"123456", received_at:"2024-01-15T14:30" }
 *   2. not_required:     { booking_id, action:"not_required", note:"..." }
 *   3. reopen:           { booking_id, action:"reopen", note:"..." }
 *   4. mark_refunded:    { booking_id, action:"mark_refunded", note:"...", refund_confirmed:true }
 *
 * SUCCESS RESPONSE (200):
 * {
 *   "success": true,
 *   "data": {
 *     "booking_id": int,
 *     "refund_status": "Pending|NotRequired|UnderReview|Refunded"
 *   }
 * }
 *
 * ERROR RESPONSES:
 * - 405: METHOD_NOT_ALLOWED
 * - 422: VALIDATION_ERROR (booking_id/action/note/amount/received_at invalid)
 * - 409: REFUND_NOT_AVAILABLE / INVALID_STATUS_TRANSITION / VERIFICATION_REQUIRED
 * - 404: NOT_FOUND
 * - 500: SERVER_ERROR
 *
 * PREREQUISITES (VALIDASI DI STEP 1):
 * ==========================
 * - booking.fulfillment_status = 'Cancelled'
 * - payment.payment_method = 'QRIS' (hanya QRIS yang butuh refund)
 * - payment.payment_status IN ('Rejected','Expired','Cancelled')
 * - payment.refund_status harus match expected untuk action
 *
 * ACTION DETAILS:
 * ===============
 *
 * 1. confirm_received (UnderReview -> Pending)
 *    Admin konfirmasi uang sudah diterima dari customer (misal customer transfer ke rekening toko).
 *    Butuh: amount (nominal rupiah, regex ^[1-9][0-9]{0,9}$), received_at (datetime-local format, not future)
 *    Update: refund_status='Pending', refund_amount, refund_received_at, refund_note
 *
 * 2. not_required (UnderReview -> NotRequired)
 *    Admin: refund tidak diperlukan (customer tidak minta / case closed).
 *    Butuh: note
 *    Update: refund_status='NotRequired', refund_note
 *
 * 3. reopen (NotRequired -> UnderReview)
 *    Admin: buka lagi kasus refund (dari NotRequired).
 *    Butuh: note
 *    Update: refund_status='UnderReview', refund_note
 *
 * 4. mark_refunded (Pending -> Refunded)
 *    Admin konfirmasi dana SUDAH dikembalikan ke customer (transfer done).
 *    Butuh: note + refund_confirmed=true (explicit checkbox)
 *    Update: refund_status='Refunded', refunded_at=NOW(), refunded_by=admin_id, refund_note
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
 * private, no-store: prevent caching sensitive refund data.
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
$bookingId = filter_var(
    $input['booking_id'] ?? null,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);

/**
 * VALIDASI ACTION
 * ===============
 * Whitelist allowed actions untuk state machine.
 * 4 actions: confirm_received, not_required, reopen, mark_refunded
 */
$action = $input['action'] ?? '';

/**
 * VALIDASI NOTE (CATATAN ADMIN)
 * =============================
 * WAJIB untuk semua action (audit trail).
 * String, trim, 5-255 karakter (mb_strlen UTF-8 safe).
 */
$note = $input['note'] ?? '';

if ($bookingId === false || $bookingId === null) {
    json_error('VALIDATION_ERROR', 'Booking ID tidak valid', 422);
}

if (!in_array(
    $action,
    ['confirm_received', 'not_required', 'reopen', 'mark_refunded'],
    true
)) {
    json_error('VALIDATION_ERROR', 'Tindakan refund tidak valid', 422);
}

if (!is_string($note)) {
    json_error('VALIDATION_ERROR', 'Catatan tidak valid', 422);
}

$note = trim($note);

if (mb_strlen($note) < 5 || mb_strlen($note) > 255) {
    json_error(
        'VALIDATION_ERROR',
        'Catatan wajib diisi dengan 5–255 karakter',
        422
    );
}

/**
 * VARIABEL TAMBAHAN UNTUK confirm_received
 * ========================================
 */
$amount = null;
$receivedAt = null;

/**
 * VALIDASI TAMBAHAN UNTUK confirm_received
 * ========================================
 * Jika action = confirm_received, butuh:
 * - amount: string, regex ^[1-9][0-9]{0,9}$ (positive integer, no leading zero, max 10 digit ~ 9.9 miliar)
 * - received_at: string, format 'Y-m-d\TH:i' (datetime-local), timezone Asia/Jakarta, not future
 */
if ($action === 'confirm_received') {

    $rawAmount = $input['amount'] ?? null;

    if (
        !is_string($rawAmount) ||
        !preg_match('/^[1-9][0-9]{0,9}$/D', $rawAmount)
    ) {
        json_error(
            'VALIDATION_ERROR',
            'Masukkan nominal dana yang benar-benar diterima',
            422
        );
    }

    $amount = $rawAmount;

    $rawDate = $input['received_at'] ?? '';

    if (!is_string($rawDate)) {
        json_error('VALIDATION_ERROR', 'Waktu pembayaran tidak valid', 422);
    }

    $timezone = new DateTimeZone('Asia/Jakarta');

    $receivedAt = DateTimeImmutable::createFromFormat(
        '!Y-m-d\TH:i',
        $rawDate,
        $timezone
    );

    /**
     * VALIDASI DATETIME
     * ===============
     * 1. Parsing berhasil ($receivedAt !== false)
     * 2. Round-trip format check (prevent overflow/invalid dates)
     * 3. Not in future ($receivedAt <= now)
     */
    if (
        !$receivedAt ||
        $receivedAt->format('Y-m-d\TH:i') !== $rawDate ||
        $receivedAt > new DateTimeImmutable('now', $timezone)
    ) {
        json_error(
            'VALIDATION_ERROR',
            'Waktu penerimaan dana tidak valid',
            422
        );
    }
}

/**
 * VALIDASI TAMBAHAN UNTUK mark_refunded
 * =====================================
 * Butuh refund_confirmed=true explicit (checkbox di UI).
 * Mencegah accidental mark refunded.
 */
if (
    $action === 'mark_refunded' &&
    ($input['refund_confirmed'] ?? null) !== true
) {
    json_error(
        'VERIFICATION_REQUIRED',
        'Pastikan dana sudah dikembalikan sebelum konfirmasi',
        422
    );
}

try {
    /**
     * BEGIN TRANSACTION
     * =================
     */
    $pdo->beginTransaction();

    /**
     * STEP 1: LOCK & VALIDATE BOOKING + PAYMENT
     * =========================================
     * FOR UPDATE OF b, p lock booking & payment.
     * Select fields untuk validasi state machine.
     *
     * PREREQUISITE VALIDATIONS (harus semua true):
     * - fulfillment_status = 'Cancelled' (booking sudah dibatalkan)
     * - payment_method = 'QRIS' (hanya QRIS butuh refund)
     * - payment_status IN ('Rejected','Expired','Cancelled') (payment status yang eligible refund)
     */
    $stmt = $pdo->prepare(
        "SELECT
            b.fulfillment_status,
            p.payment_id,
            p.payment_method,
            p.payment_status,
            p.refund_status,
            p.refund_amount
         FROM booking b
         JOIN payment p
           ON p.booking_id = b.booking_id
         WHERE b.booking_id = :booking_id
         FOR UPDATE OF b, p"
    );

    $stmt->execute(['booking_id' => $bookingId]);

    $payment = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$payment) {
        $pdo->rollBack();
        json_error('NOT_FOUND', 'Booking tidak ditemukan', 404);
    }

    /**
     * VALIDASI PREREQUISITES
     * ======================
     * Semua kondisi harus terpenuhi, else REFUND_NOT_AVAILABLE (409).
     */
    if (
        $payment['fulfillment_status'] !== 'Cancelled' ||
        $payment['payment_method'] !== 'QRIS' ||
        !in_array(
            $payment['payment_status'],
            ['Rejected', 'Expired', 'Cancelled'],
            true
        )
    ) {
        $pdo->rollBack();

        json_error(
            'REFUND_NOT_AVAILABLE',
            'Booking tidak memenuhi persyaratan refund',
            409
        );
    }

    /**
     * STATE MACHINE: EXPECTED CURRENT refund_status PER ACTION
     * ========================================================
     * Match expression memetakan action -> expected current refund_status.
     *
     * confirm_received: harus 'UnderReview' (initial state setelah reject QRIS)
     * not_required:     harus 'UnderReview' (dari initial state)
     * reopen:           harus 'NotRequired' (dari not_required)
     * mark_refunded:    harus 'Pending' (dari confirm_received)
     *
     * Ini enforce valid state transitions.
     */
    $expectedStatus = match ($action) {
        'confirm_received', 'not_required' => 'UnderReview',
        'reopen' => 'NotRequired',
        'mark_refunded' => 'Pending'
    };

    /**
     * VALIDASI CURRENT STATE
     * ======================
     * Optimistic lock: refund_status harus match expected.
     * Jika beda -> INVALID_STATUS_TRANSITION (409) - race condition / stale UI.
     */
    if ($payment['refund_status'] !== $expectedStatus) {
        $pdo->rollBack();

        json_error(
            'INVALID_STATUS_TRANSITION',
            'Status refund sudah berubah. Muat ulang detail booking.',
            409
        );
    }

    /**
     * BUILD UPDATE QUERY PER ACTION
     * =============================
     * Base params: payment_id, old_status (untuk WHERE), note
     * Switch statement build SQL + additional params per action.
     */
    $params = [
        'payment_id' => $payment['payment_id'],
        'old_status' => $expectedStatus,
        'note' => $note
    ];

    switch ($action) {

        case 'confirm_received':
            /**
             * UNDERREVIEW -> PENDING
             * Admin confirm uang diterima dari customer.
             * Set: refund_status='Pending', refund_amount, refund_received_at, refund_note
             */
            $sql = "UPDATE payment
                    SET refund_status = 'Pending',
                        refund_amount = :amount,
                        refund_received_at = :received_at,
                        refund_note = :note";

            $params['amount'] = $amount;
            $params['received_at'] = $receivedAt->format(DATE_ATOM);

            $newStatus = 'Pending';
            break;

        case 'not_required':
            /**
             * UNDERREVIEW -> NOTREQUIRED
             * Admin: refund tidak diperlukan.
             * Set: refund_status='NotRequired', refund_note
             */
            $sql = "UPDATE payment
                    SET refund_status = 'NotRequired',
                        refund_note = :note";

            $newStatus = 'NotRequired';
            break;

        case 'reopen':
            /**
             * NOTREQUIRED -> UNDERREVIEW
             * Admin: buka lagi review refund.
             * Set: refund_status='UnderReview', refund_note
             */
            $sql = "UPDATE payment
                    SET refund_status = 'UnderReview',
                        refund_note = :note";

            $newStatus = 'UnderReview';
            break;

        case 'mark_refunded':
            /**
             * PENDING -> REFUNDED
             * Admin confirm dana SUDAH dikembalikan ke customer (transfer done).
             * Butuh refund_confirmed=true (validated earlier).
             * Set: refund_status='Refunded', refunded_at=NOW(), refunded_by=admin_id, refund_note
             */
            $sql = "UPDATE payment
                    SET refund_status = 'Refunded',
                        refunded_at = NOW(),
                        refunded_by = :admin_id,
                        refund_note = :note";

            $params['admin_id'] = (int) $auth['user_id'];

            $newStatus = 'Refunded';
            break;
    }

    /**
     * APPEND WHERE CLAUSE
     * ===================
     * Optimistic lock: WHERE payment_id = :payment_id AND refund_status = :old_status
     * RowCount harus 1.
     */
    $sql .= " WHERE payment_id = :payment_id
                AND refund_status = :old_status";

    $update = $pdo->prepare($sql);
    $update->execute($params);

    if ($update->rowCount() !== 1) {
        throw new RuntimeException('Gagal memperbarui status refund');
    }

    /**
     * COMMIT TRANSACTION
     * ==================
     */
    $pdo->commit();

    /**
     * SUCCESS RESPONSE
     * ================
     * Return booking_id + new refund_status.
     */
    json_response([
        'success' => true,
        'data' => [
            'booking_id' => $bookingId,
            'refund_status' => $newStatus
        ]
    ]);

} catch (Throwable $e) {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log('Refund Error: ' . $e->getMessage());

    json_error(
        'SERVER_ERROR',
        'Gagal memperbarui informasi refund',
        500
    );
}