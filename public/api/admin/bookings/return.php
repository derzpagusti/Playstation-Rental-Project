<?php
/**
 * @file return.php
 * @description Admin Booking Return API Endpoint
 *
 * Endpoint untuk admin mencatat pengembalian perangkat dari customer (return order).
 * Memindahkan rental dari Rented/Overdue -> Returned, menghitung late fee jika ada.
 *
 * FLOW RETURN:
 * 1. Validasi HTTP method POST
 * 2. CSRF Protection: Sec-Fetch-Site + X-CSRF-Token validation
 * 3. Validasi input: rental_id (wajib, int >= 1), condition_at_return (opsional, string max 100 char)
 * 4. Pre-transaction: expire_unpaid_bookings() + mark_overdue() (cleanup stale state)
 * 5. Begin transaction + FOR UPDATE locks
 * 6. Lock booking parent (FOR UPDATE OF b) - serialize returns per booking
 * 7. Lock rental row (FOR UPDATE OF r)
 * 8. Validate rental exists + status IN ('Rented', 'Overdue')
 * 9. Update rental: status='Returned', returned_at=clock_timestamp(), condition_at_return
 * 10. Get end_time dari v_rental untuk late fee calculation
 * 11. Calculate late_fee = calculate_late_fee(endTime, returnedAt)
 * 12. Check if ALL rentals in booking returned -> booking_all_returned flag
 * 13. Commit transaction
 *
 * SECURITY FEATURES:
 * - require_login(['admin', 'owner'])
 * - CSRF Protection:
 *   - Sec-Fetch-Site header check (same-origin required)
 *   - X-CSRF-Token header validation dengan hash_equals (timing attack safe)
 *   - Session token: $_SESSION['admin_csrf'] (64 char hex)
 * - Row-level locking: FOR UPDATE OF b (booking), FOR UPDATE OF r (rental)
 * - Status transition validation: hanya Rented/Overdue -> Returned
 * - Condition at return: optional, max 100 chars, trimmed
 * - Late fee calculation: server-side, tamper-proof
 * - Transaction atomicity
 *
 * REQUEST:
 * POST /api/admin/bookings/return.php
 * Headers:
 *   - X-CSRF-Token: <64-char-hex-from-session>
 *   - Sec-Fetch-Site: same-origin (browser automatic)
 * Content-Type: application/json
 * Body: { "rental_id": int, "condition_at_return": "string|null" }
 *
 * SUCCESS RESPONSE (200):
 * {
 *   "success": true,
 *   "data": {
 *     "rental_id": int,
 *     "booking_code": "string",
 *     "device_id": int,
 *     "rental_status": "Returned",
 *     "returned_at": "ISO8601",
 *     "late_fee": int (rupiah),
 *     "late_fee_status": "Unpaid"|"NotApplicable",
 *     "booking_all_returned": boolean
 *   }
 * }
 *
 * ERROR RESPONSES:
 * - 405: METHOD_NOT_ALLOWED
 * - 403: FORBIDDEN (CSRF/Sec-Fetch-Site)
 * - 422: VALIDATION_ERROR (rental_id/condition_at_return invalid)
 * - 404: NOT_FOUND
 * - 409: INVALID_STATUS_TRANSITION
 * - 500: SERVER_ERROR
 *
 * KEY DIFFERENCES FROM OTHER BOOKING APIs:
 * ==========================
 * - Uses rental_id (not booking_id) - granular per-device return
 * - CSRF protection required (mutating + admin action)
 * - Calls expire_unpaid_bookings() & mark_overdue() BEFORE transaction
 * - Locks booking first (serialize concurrent returns on same booking)
 * - Calculates late_fee based on end_time vs returned_at
 * - Returns booking_all_returned flag for frontend UX
 * - COALESCE for condition_at_return (preserve existing if null)
 *
 * LATE FEE CALCULATION:
 * =====================
 * calculate_late_fee(endTime, returnedAt) di app/functions/late-fee.php:
 * - Jika returnedAt <= endTime: fee = 0
 * - Jika returnedAt > endTime: fee = jam_terlambat * tarif_per_jam
 * - Tarif per jam dari category pricing
 *
 * @author NovaPS Team
 * @version 1.0.0
 */

require __DIR__ . '/../../../../app/includes/bootstrap.php';

/**
 * VALIDASI HTTP METHOD
 * ====================
 * Hanya POST allowed untuk mutating operation.
 * Return 405 dengan error code METHOD_NOT_ALLOWED.
 */
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('METHOD_NOT_ALLOWED', 'Metode HTTP tidak diizinkan. Gunakan metode POST', 405);
}

/**
 * AUTENTIKASI & AUTHORIZATION
 * ===========================
 * require_login(['admin', 'owner']) validasi session & role.
 * Harus login sebagai admin/owner.
 */
require_login(['admin', 'owner']);

/**
 * CSRF PROTECTION - SEC-FETCH-SITE
 * ================================
 * Browser modern mengirim header Sec-Fetch-Site otomatis.
 * Valid values: 'same-origin', 'same-site', 'cross-site', 'none'
 * Hanya terima 'same-origin' (request dari domain yg sama).
 * Empty string = browser lama/tidak support -> allow (fallback).
 *
 * Kenapa check ini? Defense-in-depth: bahkan kalau token CSRF bocor,
 * attacker tidak bisa bikin browser victim kirim Sec-Fetch-Site: same-origin
 * dari domain attacker (browser enforce).
 */
$fetchSite = $_SERVER['HTTP_SEC_FETCH_SITE'] ?? '';

if ($fetchSite !== '' && $fetchSite !== 'same-origin') {
    json_error('FORBIDDEN', 'Permintaan lintas origin ditolak', 403);
}

/**
 * CSRF PROTECTION - X-CSRF-TOKEN
 * ==============================
 * Double-submit cookie pattern: token di session + header.
 *
 * Expected token: $_SESSION['admin_csrf'] (64 char hex, di-generate saat login)
 * Supplied token: $_SERVER['HTTP_X_CSRF_TOKEN'] (dari header X-CSRF-Token)
 *
 * Validasi:
 * 1. expectedToken: is_string + strlen === 64 (format check)
 * 2. suppliedToken: is_string
 * 3. hash_equals(expectedToken, suppliedToken) - TIMING ATTACK SAFE
 *    hash_equals() constant-time comparison, prevent timing side-channel.
 *
 * Jika gagal -> 403 FORBIDDEN 'CSRF token tidak valid'
 */
$expectedToken = $_SESSION['admin_csrf'] ?? '';
$suppliedToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';

if (!is_string($expectedToken) || strlen($expectedToken) !== 64 || !is_string($suppliedToken) || !hash_equals($expectedToken, $suppliedToken)) {
    json_error('FORBIDDEN', 'CSRF token tidak valid', 403);
}

/**
 * BACA & VALIDASI JSON BODY
 * =========================
 * read_json_body() handle JSON parsing + Content-Type validation.
 */
$input = read_json_body();

/**
 * VALIDASI RENTAL_ID (WAJIB)
 * ==========================
 * - Harus present di input
 * - Harus integer (is_int) >= 1
 * - BEDA dengan booking APIs yang pakai filter_var:
 *   Di sini pakai is_int() strict check (JSON number -> PHP int/float)
 * - Return 422 VALIDATION_ERROR jika invalid
 */
$rentalId = $input['rental_id'] ?? null;

if (!is_int($rentalId) || $rentalId < 1) {
    json_error(
        'VALIDATION_ERROR',
        'rental_id harus berupa bilangan bulat minimal 1',
        422
    );
}

/**
 * VALIDASI CONDITION_AT_RETURN (OPSIONAL)
 * =======================================
 * - Optional field (array_key_exists check, bukan isset)
 * - Bisa null atau string
 * - Jika string: trim + max 100 karakter (mb_strlen untuk UTF-8 safe)
 * - Empty string setelah trim -> null (tidak simpan empty string)
 * - Return 422 VALIDATION_ERROR jika bukan string atau > 100 char
 */
$conditionAtReturn = null;
if (array_key_exists('condition_at_return', $input) && $input['condition_at_return'] !== null) {
    if (!is_string($input['condition_at_return'])) {
        json_error('VALIDATION_ERROR', 'condition_at_return harus berupa teks', 422);
    }
    $trimmedCond = trim($input['condition_at_return']);
    if (mb_strlen($trimmedCond) > 100) {
        json_error('VALIDATION_ERROR', 'condition_at_return maksimal 100 karakter', 422);
    }
    $conditionAtReturn = $trimmedCond !== '' ? $trimmedCond : null;
}

try {
    /**
     * PRE-TRANSACTION CLEANUP
     * =======================
     * expire_unpaid_bookings($pdo): auto-cancel booking dengan payment Pending expired
     * mark_overdue($pdo): update rental status Rented -> Overdue jika lewat end_time
     *
     * Dipanggil SEBELUM beginTransaction agar cleanup tidak rollback
     * kalau transaksi utama gagal. Juga memastikan state fresh sebelum lock.
     */
    expire_unpaid_bookings($pdo);
    mark_overdue($pdo);

    /**
     * BEGIN TRANSACTION
     * =================
     */
    $pdo->beginTransaction();

    /**
     * STEP 1: LOCK BOOKING PARENT
     * ===========================
     * FOR UPDATE OF b lock booking row (parent).
     * Tujuan: SERIALIZE concurrent returns pada booking YANG SAMA.
     * Jika booking punya 3 device, return diproses satu-satu (queue).
     *
     * Query: SELECT booking_id FROM booking JOIN rental WHERE rental_id = :rental_id FOR UPDATE OF b
     * Hanya lock booking, bukan rental (rental di-lock step 2).
     */
    $stmtBooking = $pdo->prepare(
        'SELECT b.booking_id
         FROM booking b
         JOIN rental r ON r.booking_id = b.booking_id
         WHERE r.rental_id = :rental_id
         FOR UPDATE OF b'
    );
    $stmtBooking->execute(['rental_id' => $rentalId]);

    if ($stmtBooking->fetchColumn() === false) {
        $pdo->rollBack();

        json_error('NOT_FOUND', 'Item rental tidak ditemukan', 404);
    }

    /**
     * STEP 2: LOCK & VALIDATE RENTAL
     * ==============================
     * FOR UPDATE OF r lock rental row.
     * Select: rental_id, booking_id, device_id, rental_status, booking_code
     * Validasi: rental_status IN ('Rented', 'Overdue') - hanya yang sedang dipakai.
     */
    $stmtRental = $pdo->prepare(
        "SELECT r.rental_id, r.booking_id, r.device_id, r.rental_status, b.booking_code
         FROM rental r
         JOIN booking b ON b.booking_id = r.booking_id
         WHERE r.rental_id = :rental_id
         FOR UPDATE OF r"
    );
    $stmtRental->execute(['rental_id' => $rentalId]);
    $rental = $stmtRental->fetch();

    if (!$rental) {
        $pdo->rollBack();
        json_error('NOT_FOUND', 'Item rental tidak ditemukan', 404);
    }

    // b. Validasi transisi status
    if (!in_array($rental['rental_status'], ['Rented', 'Overdue'], true)) {
        $pdo->rollBack();

        json_error(
            'INVALID_STATUS_TRANSITION',
            'Hanya rental berstatus Rented atau Overdue yang dapat dikembalikan',
            409
        );
    }

    /**
     * STEP 3: UPDATE RENTAL -> RETURNED
     * =================================
     * Update rental:
     * - rental_status = 'Returned'
     * - returned_at = clock_timestamp() (actual return time)
     * - condition_at_return = COALESCE(:cond, condition_at_return)
     *   COALESCE: jika :cond null -> keep existing value (preserve)
     * WHERE rental_id = :rental_id AND rental_status IN ('Rented', 'Overdue')
     *   Optimistic lock via WHERE condition (prevent double return).
     * RETURNING returned_at formatted as ISO8601 (to_char dengan TZ).
     */
    $stmtUpdate = $pdo->prepare(
        "UPDATE rental
        SET rental_status = 'Returned',
            returned_at = clock_timestamp(),
            condition_at_return = COALESCE(
                :cond, condition_at_return
            )
        WHERE rental_id = :rental_id
        AND rental_status IN ('Rented', 'Overdue')
        RETURNING to_char(
            returned_at,
            'YYYY-MM-DD\"T\"HH24:MI:SSTZH:TZM'
        ) AS returned_at"
    );

    $stmtUpdate->execute([
        'cond' => $conditionAtReturn,
        'rental_id' => $rentalId
    ]);

    $returnedAt = $stmtUpdate->fetchColumn();

    if ($returnedAt === false) {
        throw new RuntimeException('Status pengembalian gagal diperbarui');
    }

    /**
     * STEP 4: GET END TIME FOR LATE FEE
     * =================================
     * Query v_rental view untuk mendapatkan end_time (calculated).
     * v_rental sudah compute start_time + duration_hours = end_time.
     */
    $lateFeeEnd = $pdo->prepare(
        "SELECT end_time
        FROM v_rental
        WHERE rental_id = :rental_id"
    );

    $lateFeeEnd->execute([
        'rental_id' => $rentalId
    ]);

    $endTime = $lateFeeEnd->fetchColumn();

    if ($endTime === false) {
        throw new RuntimeException(
            'Deadline rental tidak ditemukan'
        );
    }

    /**
     * STEP 5: CALCULATE LATE FEE
     * ==========================
     * calculate_late_fee(endTime, returnedAt) dari app/functions/late-fee.php
     * Logic:
     * - returnedAt <= endTime -> fee = 0
     * - returnedAt > endTime -> fee = ceil(jam_terlambat) * tarif_per_jam
     * - tarif_per_jam dari category pricing (late_fee_per_hour)
     */
    $lateFee = calculate_late_fee(
        $endTime,
        $returnedAt
    );

    /**
     * STEP 6: CHECK IF BOOKING FULLY RETURNED
     * =======================================
     * Count rentals dalam booking yang BELUM Returned.
     * Jika 0 -> booking_all_returned = true.
     * Frontend gunakan flag ini untuk update booking status ke Complete.
     */
    $stmtCount = $pdo->prepare(
        "SELECT COUNT(*)
         FROM rental
         WHERE booking_id = :booking_id
           AND rental_status <> 'Returned'"
    );
    $stmtCount->execute(['booking_id' => $rental['booking_id']]);
    $remaining = (int)$stmtCount->fetchColumn();
    $bookingAllReturned = ($remaining === 0);

    /**
     * COMMIT TRANSACTION
     * ==================
     */
    $pdo->commit();

    /**
     * SUCCESS RESPONSE
     * ================
     * Return rental info + late_fee + booking_all_returned flag.
     * late_fee_status: 'Unpaid' jika fee > 0, else 'NotApplicable'
     */
    json_response([
        'success' => true,
        'data' => [
            'rental_id' => (int)$rental['rental_id'],
            'booking_code' => $rental['booking_code'],
            'device_id' => (int)$rental['device_id'],
            'rental_status' => 'Returned',
            'returned_at' => $returnedAt,
            'late_fee' => $lateFee,
            'late_fee_status' => $lateFee > 0
                ? 'Unpaid'
                : 'NotApplicable',
            'booking_all_returned' => $bookingAllReturned,
        ],
    ]);

} catch (Throwable $e) {
    /**
     * ERROR HANDLING & ROLLBACK
     * =========================
     */
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log("Admin Booking Return API Error: " . $e->getMessage());
    json_error('SERVER_ERROR', 'Terjadi kesalahan internal pada server', 500);
}