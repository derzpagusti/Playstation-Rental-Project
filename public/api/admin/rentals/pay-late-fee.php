<?php
/**
 * @file pay-late-fee.php
 * @description Admin API - Record Late Fee Payment for Returned Rental
 *
 * Endpoint untuk admin mencatat pembayaran denda keterlambatan (late fee)
 * setelah rental dikembalikan (status Returned).
 *
 * METHOD: POST
 * AUTH: Admin/Owner session + CSRF token + Sec-Fetch-Site check
 * CONTENT-TYPE: application/json
 *
 * REQUEST BODY:
 * {
 *   "rental_id": 123,
 *   "payment_method": "Cash" | "QRIS"
 * }
 *
 * RESPONSE SUCCESS (200):
 * {
 *   "success": true,
 *   "message": "Denda berhasil dilunasi",
 *   "data": {
 *     "rental_id": 123,
 *     "late_fee": 50000.00,
 *     "payment_method": "Cash",
 *     "late_fee_status": "Paid",
 *     "late_fee_paid_at": "2024-01-15T14:30:00+07:00"
 *   }
 * }
 *
 * BUSINESS RULES:
 * 1. Rental harus status 'Returned' DAN returned_at tidak NULL
 * 2. Late fee belum dibayar (late_fee_paid_at IS NULL)
 * 3. Late fee > 0 (hitung dari end_time vs returned_at)
 * 4. Payment method: Cash atau QRIS
 *
 * LATE FEE CALCULATION:
 * Menggunakan fungsi calculate_late_fee(end_time, returned_at) dari functions/rentals.php:
 * - Base: price_per_day / 24 * jam_telat
 * - Minimum 1 jam jika telat > 0
 * - Round up ke jam penuh
 *
 * OPTIMISTIC LOCKING (UPDATE):
 * WHERE clause memverifikasi state sebelum update:
 * - rental_status = 'Returned'
 * - late_fee_paid_at IS NULL
 * - late_fee_payment_method IS NULL
 *
 * RETURNING clause: late_fee_paid_at (waktu pembayaran dicatat)
 *
 * ERROR CODES:
 * - 400 INVALID_JSON
 * - 401 UNAUTHORIZED
 * - 403 FORBIDDEN (role/CSRF/Fetch-Site)
 * - 405 METHOD_NOT_ALLOWED
 * - 422 VALIDATION_ERROR (rental_id, payment_method)
 * - 404 NOT_FOUND (rental not found)
 * - 409 INVALID_RENTAL_STATUS (not Returned)
 * - 409 ALREADY_PAID (late fee sudah dibayar)
 * - 409 NO_LATE_FEE (tidak ada denda)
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
 * - calculate_late_fee() function (dari app/functions/rentals.php via bootstrap)
 * - Session start
 */
require_once __DIR__ . '/../../../../app/includes/bootstrap.php';

/**
 * VALIDASI HTTP METHOD
 * ====================
 * Hanya POST allowed untuk state-changing operation (mencatat pembayaran).
 */
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('METHOD_NOT_ALLOWED', 'Gunakan POST', 405);
}

/**
 * AUTENTIKASI & AUTHORIZATION
 * ===========================
 * require_login(['admin', 'owner']):
 * 1. Validasi session aktif
 * 2. Cek role dalam session (admin/owner)
 * 3. Cross-check role dengan database (prevent session tampering)
 * 4. Return $auth array
 */
$auth = require_login(['admin', 'owner']);

/**
 * SEC-FETCH-SITE HEADER CHECK (CSRF DEFENSE IN DEPTH)
 * ===================================================
 * Header Sec-Fetch-Site dikirim browser modern untuk cross-origin request.
 * Values: 'same-origin', 'same-site', 'cross-site', 'none'
 *
 * Jika bukan 'same-origin' (dan bukan empty untuk compat) -> 403 FORBIDDEN
 * Mencegah CSRF dari subdomain/third-party site.
 */
$fetchSite = $_SERVER['HTTP_SEC_FETCH_SITE'] ?? '';

if ($fetchSite !== '' && $fetchSite !== 'same-origin') {
    json_error('FORBIDDEN', 'Origin tidak valid', 403);
}

/**
 * CSRF TOKEN VALIDATION (DOUBLE-SUBMIT COOKIE PATTERN)
 * ====================================================
 * - Cookie: $_SESSION['admin_csrf'] (64 char hex, generated at login)
 * - Header: X-CSRF-Token (kirim frontend)
 * - Comparison: hash_equals() (timing-safe)
 *
 * Validasi:
 * 1. expectedToken: string, length 64
 * 2. suppliedToken: string
 * 3. hash_equals(expected, supplied) === true
 */
$expected = $_SESSION['admin_csrf'] ?? '';
$supplied = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';

if (
    !is_string($expected) ||
    strlen($expected) !== 64 ||
    !is_string($supplied) ||
    !hash_equals($expected, $supplied)
) {
    json_error('FORBIDDEN', 'CSRF token tidak valid', 403);
}

/**
 * READ & VALIDATE JSON INPUT
 * ==========================
 * read_json_body():
 * - Parse application/json
 * - Return associative array
 */
$input = read_json_body();

/**
 * EXTRACT INPUT FIELDS
 * ====================
 */
$rentalId = $input['rental_id'] ?? null;
$paymentMethod = $input['payment_method'] ?? null;

/**
 * VALIDATE PAYMENT_METHOD
 * =======================
 * Harus string: 'Cash' atau 'QRIS' (exact match)
 */
if (
    !is_string($paymentMethod) ||
    !in_array($paymentMethod, ['Cash', 'QRIS'], true)
) {
    json_error('VALIDATION_ERROR', 'Metode pembayaran harus Cash atau QRIS', 422);
}

/**
 * VALIDATE RENTAL_ID
 * ==================
 * Harus integer >= 1
 */
if (!is_int($rentalId) || $rentalId < 1) {
    json_error('VALIDATION_ERROR', 'rental_id tidak valid', 422);
}

/**
 * MAIN TRANSACTION BLOCK
 * ======================
 * Transaksi atomic untuk:
 * 1. Lock rental row (FOR UPDATE)
 * 2. Validasi state
 * 3. Hitung late fee
 * 4. Update rental (mark paid)
 */
try {
    $pdo->beginTransaction();

    /**
     * LOCK RENTAL ROW (FOR UPDATE)
     * ============================
     * SELECT ... FOR UPDATE mencegah concurrent modification.
     * Ambil field yang dibutuhkan untuk validasi & kalkulasi:
     * - rental_id, rental_status
     * - end_time: calculated = start_time + duration_hours * INTERVAL '1 hour'
     * - returned_at (waktu aktual dikembalikan)
     * - late_fee_paid_at (sudah bayar atau belum)
     */
    $stmt = $pdo->prepare(
        "SELECT
            rental_id,
            rental_status,
            (
                start_time + duration_hours * INTERVAL '1 hour'
            ) AS end_time,
            returned_at,
            late_fee_paid_at
         FROM rental
         WHERE rental_id = :rental_id
         FOR UPDATE"
    );

    $stmt->execute(['rental_id' => $rentalId]);
    $rental = $stmt->fetch(PDO::FETCH_ASSOC);

    /**
     * VALIDASI: RENTAL EXISTS
     * =======================
     */
    if (!$rental) {
        $pdo->rollBack();
        json_error('NOT_FOUND', 'Rental tidak ditemukan', 404);
    }

    /**
     * VALIDASI: RENTAL STATUS = RETURNED
     * ==================================
     * Harus sudah dikembalikan (Returned) DAN returned_at tidak NULL.
     * Jika belum return -> INVALID_RENTAL_STATUS (409)
     */
    if ($rental['rental_status'] !== 'Returned' || $rental['returned_at'] === null) {
        $pdo->rollBack();
        json_error('INVALID_RENTAL_STATUS', 'Perangkat harus dikembalikan terlebih dahulu', 409);
    }

    /**
     * VALIDASI: LATE FEE BELUM DIBAYAR
     * ================================
     * late_fee_paid_at IS NULL = belum dibayar.
     * Jika sudah ada nilai -> ALREADY_PAID (409)
     */
    if ($rental['late_fee_paid_at'] !== null) {
        $pdo->rollBack();
        json_error('ALREADY_PAID', 'Denda sudah dilunasi', 409);
    }

    /**
     * HITUNG LATE FEE
     * ===============
     * calculate_late_fee(end_time, returned_at) dari functions/rentals.php
     *
     * Logika (di functions/rentals.php):
     * - Jika returned_at <= end_time: return 0 (tidak telat)
     * - Jika returned_at > end_time:
     *   - jam_telat = ceil((returned_at - end_time) / 3600)
     *   - minimal 1 jam
     *   - fee = (price_per_day / 24) * jam_telat
     *
     * Return: float (rupiah)
     */
    $lateFee = calculate_late_fee(
        $rental['end_time'],
        $rental['returned_at']
    );

    /**
     * VALIDASI: ADA DENDA (> 0)
     * =========================
     * Jika lateFee <= 0 -> tidak ada denda -> NO_LATE_FEE (409)
     */
    if ($lateFee <= 0) {
        $pdo->rollBack();
        json_error('NO_LATE_FEE', 'Rental ini tidak memiliki denda', 409);
    }

    /**
     * UPDATE RENTAL: MARK LATE FEE PAID
     * =================================
     * UPDATE dengan optimistic locking (WHERE conditions):
     * - rental_id = :rental_id
     * - rental_status = 'Returned' (masih returned)
     * - late_fee_paid_at IS NULL (belum dibayar)
     * - late_fee_payment_method IS NULL (belum set method)
     *
     * SET:
     * - late_fee_paid_at = clock_timestamp() (waktu transaksi)
     * - late_fee_payment_method = :payment_method (Cash/QRIS)
     *
     * RETURNING: late_fee_paid_at (ambil nilai yang baru di-set)
     *
     * clock_timestamp() = actual transaction time (bukan statement start)
     * Lebih akurat untuk audit trail.
     */
    $update = $pdo->prepare(
        "UPDATE rental
            SET
                late_fee_paid_at = clock_timestamp(),
                late_fee_payment_method = :payment_method
            WHERE rental_id = :rental_id
                AND rental_status = 'Returned'
                AND late_fee_paid_at IS NULL
                AND late_fee_payment_method IS NULL
            RETURNING late_fee_paid_at"
    );

    $update->execute([
        'rental_id' => $rentalId,
        'payment_method' => $paymentMethod
    ]);

    /**
     * GET RETURNED paid_at
     * ====================
     * fetchColumn() ambil late_fee_paid_at dari RETURNING clause.
     * false = 0 rows affected (concurrent modification / race condition)
     */
    $paidAt = $update->fetchColumn();

    if ($paidAt === false) {
        throw new RuntimeException('Gagal mencatat pembayaran');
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
        'message' => 'Denda berhasil dilunasi',
        'data' => [
            'rental_id' => $rentalId,
            'late_fee' => $lateFee,
            'payment_method' => $paymentMethod,
            'late_fee_status' => 'Paid',
            'late_fee_paid_at' => $paidAt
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

    error_log('Late Fee Payment Error: ' . $e->getMessage());
    json_error('SERVER_ERROR', 'Gagal memproses pembayaran denda', 500);
}