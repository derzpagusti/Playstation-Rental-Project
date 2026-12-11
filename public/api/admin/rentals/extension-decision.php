<?php
/**
 * @file extension-decision.php
 * @description Admin API - Approve/Reject Rental Extension Request
 *
 * Endpoint untuk admin memverifikasi (approve/reject) pengajuan perpanjangan
 * rental (extend) yang sudah upload bukti pembayaran.
 *
 * METHOD: POST
 * AUTH: Admin/Owner session + CSRF token + Sec-Fetch-Site check
 * CONTENT-TYPE: application/json
 *
 * REQUEST BODY:
 * {
 *   "extension_id": 10,
 *   "action": "approve" | "reject",
 *   "payment_confirmed": true   // required if approve
 * }
 *
 * RESPONSE APPROVE (200):
 * {
 *   "success": true,
 *   "data": {
 *     "extension_id": 10,
 *     "rental_id": 123,
 *     "extension_status": "Approved",
 *     "new_end_time": "2024-01-20T10:00:00+07:00",
 *     "extra_days": 2,
 *     "additional_cost": 300000.00,
 *     "reviewed_by": 1
 *   }
 * }
 *
 * RESPONSE REJECT (200):
 * {
 *   "success": true,
 *   "data": {
 *     "extension_id": 10,
 *     "rental_id": 123,
 *     "extension_status": "Rejected",
 *     "reviewed_by": 1
 *   }
 * }
 *
 * BUSINESS RULES (APPROVE):
 * 1. Extension status harus 'AwaitingVerification'
 * 2. payment_proof_url harus ada (sudah upload bukti)
 * 3. Rental status harus 'Rented' (aktif)
 * 4. Booking fulfillment_status = 'Complete' (sudah delivered)
 * 5. Payment status = 'Paid'
 * 6. Rental end_time > NOW() (belum jatuh tempo)
 * 7. Total duration (current + extra) <= 7 hari (168 jam)
 * 8. NO SCHEDULE CONFLICT: device tidak double-booked di periode extended
 * 9. Payment proof file exists di storage & valid path format
 *
 * LOCK ORDER (DEADLOCK PREVENTION):
 * 1. booking (FOR UPDATE)
 * 2. device (FOR UPDATE)
 * 3. rental (FOR UPDATE OF rental)
 * 4. rental_extension (FOR UPDATE)
 * URUTAN INI HARUS KONSISTEN DI SEMUA ENDPOINT YANG LOCK TABLE YANG SAMA!
 *
 * SCHEDULE CONFLICT CHECK (COMPLEX):
 * Cek apakah device sudah dibooking rental lain di range [old_end, new_end).
 * Kondisi conflict (OR):
 * - Device being delivered (Shipped + Paid)
 * - Unresolved delayed delivery (Booked + Confirmed + Paid + scheduled_at < now)
 * - Overdue rental
 * - Rented but end_time < now (implicitly overdue)
 * - Normal overlap: other.start < new_end AND other.end > old_end
 *
 * MAX DURATION: 7 hari total (168 jam)
 * - Enforced di DB: duration_hours + extra_hours <= 168
 * - Enforced di PHP: currentDays + extraDays <= 7
 *
 * STORAGE VALIDATION:
 * - Path format: extensions/{extension_id}/{32_hex}.(jpg|png)
 * - storage_download() untuk verify file exists
 *
 * ERROR CODES:
 * - 400 INVALID_JSON
 * - 401 UNAUTHORIZED
 * - 403 FORBIDDEN (role/CSRF/Fetch-Site)
 * - 405 METHOD_NOT_ALLOWED
 * - 422 VALIDATION_ERROR (extension_id, action, payment_confirmed)
 * - 404 NOT_FOUND (extension/booking/device/rental not found)
 * - 409 INVALID_STATUS_TRANSITION (extension not AwaitingVerification)
 * - 409 PAYMENT_PROOF_REQUIRED (no proof uploaded)
 * - 409 RENTAL_NOT_ACTIVE (rental not active/expired)
 * - 409 MAX_DURATION_EXCEEDED (> 7 days total)
 * - 409 SLOT_TAKEN (schedule conflict)
 * - 409 INVALID_PAYMENT_PROOF (path invalid)
 * - 409 RENTAL_CHANGED (concurrent modification)
 * - 500 SERVER_ERROR
 *
 * @author NovaPS Team
 * @version 1.0.0
 */

declare(strict_types=1);

/**
 * BOOTSTRAP & STORAGE
 * ===================
 * Memuat:
 * - bootstrap.php: Database ($pdo), helpers (require_login, read_json_body, json_response, json_error)
 * - storage.php: storage_payment_bucket(), storage_download()
 * - Session start
 */
require_once __DIR__ . '/../../../../app/includes/bootstrap.php';
require_once __DIR__ . '/../../../../app/includes/storage.php';

/**
 * HTTP RESPONSE HEADERS
 * =====================
 * Cache-Control: private, no-store
 * Mencegah caching decision result sensitif.
 */
header('Cache-Control: private, no-store');

/**
 * VALIDASI HTTP METHOD
 * ====================
 * Hanya POST allowed untuk state-changing operation.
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
 *
 * Catatan: Header ini tidak bisa dispoof dari JavaScript (forbidden header).
 */
$fetchSite = $_SERVER['HTTP_SEC_FETCH_SITE'] ?? '';

if ($fetchSite !== '' && $fetchSite !== 'same-origin') {
    json_error('FORBIDDEN', 'Origin tidak diizinkan', 403);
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
$expectedToken = $_SESSION['admin_csrf'] ?? '';
$suppliedToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';

if (
    !is_string($expectedToken) ||
    strlen($expectedToken) !== 64 ||
    !is_string($suppliedToken) ||
    !hash_equals($expectedToken, $suppliedToken)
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
$extensionId = $input['extension_id'] ?? null;
$action = $input['action'] ?? null;

/**
 * VALIDATE APPROVE: PAYMENT_CONFIRMED
 * ===================================
 * Jika approve, admin wajib konfirmasi sudah review bukti bayar (checkbox UI).
 * Frontend kirim payment_confirmed: true
 */
if ($action === 'approve' && ($input['payment_confirmed'] ?? null) !== true) {
    json_error('PAYMENT_CONFIRMATION_REQUIRED', 'Admin wajib mengonfirmasi pembayaran', 422);
}

/**
 * VALIDATE EXTENSION_ID
 * =====================
 * Harus integer >= 1
 */
if (!is_int($extensionId) || $extensionId < 1) {
    json_error('VALIDATION_ERROR', 'extension_id tidak valid', 422);
}

/**
 * VALIDATE ACTION
 * ===============
 * Harus 'approve' atau 'reject'
 */
if (!in_array($action, ['approve', 'reject'], true)) {
    json_error('VALIDATION_ERROR', 'Action harus approve atau reject', 422);
}

/**
 * MAIN TRANSACTION BLOCK
 * ======================
 * Multi-table locking dengan urutan tetap untuk deadlock prevention.
 * Semua operasi dalam transaksi atomic.
 */
try {
    $pdo->beginTransaction();

    /* =========================================
       1. FETCH RELATIONAL IDs (NO LOCK)
       ========================================= */
    /**
     * GET RENTAL, BOOKING, DEVICE IDs
     * ===============================
     * Query ringan tanpa lock untuk dapatkan foreign keys.
     * Join: rental_extension -> rental
     * Fields: rental_id, booking_id, device_id
     */
    $stmt = $pdo->prepare(
        "SELECT
            r.rental_id,
            r.booking_id,
            r.device_id
         FROM rental_extension e
         JOIN rental r ON r.rental_id = e.rental_id
         WHERE e.extension_id = :id"
    );

    $stmt->execute(['id' => $extensionId]);
    $ids = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$ids) {
        $pdo->rollBack();
        json_error('NOT_FOUND', 'Pengajuan Extend tidak ditemukan', 404);
    }

    /* =========================================
       2. LOCK TABLES IN FIXED ORDER
       ========================================= */
    /**
     * LOCK ORDER (CRITICAL FOR DEADLOCK PREVENTION):
     * ==============================================
     * 1. booking (parent entity)
     * 2. device (resource)
     * 3. rental (child of booking + device)
     * 4. rental_extension (child of rental)
     *
     * SEMUA ENDPOINT YANG LOCK KOMBINASI INI HARUS IKUTI URUTAN YANG SAMA!
     * Urutan: booking -> device -> rental -> rental_extension
     */

    /**
     * LOCK 1: BOOKING (FOR UPDATE)
     * ============================
     * Lock row booking untuk mencegah concurrent modification
     * (cancel, update fulfillment_status, dll).
     * Select: booking_id, fulfillment_status
     */
    $stmt = $pdo->prepare(
        "SELECT booking_id, fulfillment_status
         FROM booking
         WHERE booking_id = :id
         FOR UPDATE"
    );
    $stmt->execute(['id' => (int) $ids['booking_id']]);
    $booking = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$booking) {
        throw new RuntimeException('Booking tidak ditemukan');
    }

    /**
     * LOCK 2: DEVICE (FOR UPDATE)
     * ===========================
     * Lock row device untuk mencegah concurrent status change
     * (Maintenance, delete, dll) dan untuk schedule conflict check.
     */
    $stmt = $pdo->prepare(
        "SELECT device_id
         FROM device
         WHERE device_id = :id
         FOR UPDATE"
    );
    $stmt->execute(['id' => (int) $ids['device_id']]);

    if (!$stmt->fetchColumn()) {
        throw new RuntimeException('Device tidak ditemukan');
    }

    /**
     * LOCK 3: RENTAL (FOR UPDATE OF rental)
     * =====================================
     * FOR UPDATE OF rental: hanya lock table rental (bukan join tables).
     * Lebih granular, mengurangi lock contention.
     *
     * Select fields untuk validasi & calculation:
     * - rental_id, booking_id, device_id, rental_status, duration_hours
     * - end_time: calculated = start_time + duration_hours * INTERVAL '1 hour'
     * - price_per_day
     * - payment_status (dari join payment)
     */
    $stmt = $pdo->prepare(
        "SELECT
            r.rental_id,
            r.booking_id,
            r.device_id,
            r.rental_status,
            r.duration_hours,
            (
                r.start_time + r.duration_hours * INTERVAL '1 hour'
            ) AS end_time,
            r.price_per_day,
            p.payment_status
         FROM rental r
         JOIN payment p ON p.booking_id = r.booking_id
         WHERE r.rental_id = :id
         FOR UPDATE OF r"
    );
    $stmt->execute(['id' => (int) $ids['rental_id']]);
    $rental = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$rental) {
        throw new RuntimeException('Rental tidak ditemukan');
    }

    /**
     * LOCK 4: RENTAL_EXTENSION (FOR UPDATE)
     * =====================================
     * Lock row extension untuk update status.
     * Select: extension_id, rental_id, extra_days, status, payment_proof_url
     */
    $stmt = $pdo->prepare(
        "SELECT
            extension_id,
            rental_id,
            extra_days,
            status,
            payment_proof_url
         FROM rental_extension
         WHERE extension_id = :id
         FOR UPDATE"
    );
    $stmt->execute(['id' => $extensionId]);
    $extension = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$extension) {
        throw new RuntimeException('Pengajuan tidak ditemukan');
    }

    /* =========================================
       3. VALIDATE EXTENSION STATE
       ========================================= */
    /**
     * VALIDASI: RENTAL ID MATCH & STATUS
     * ==================================
     * - extension.rental_id harus match rental.rental_id (integrity)
     * - extension.status harus 'AwaitingVerification' (state machine)
     *   - Pending: belum bayar
     *   - AwaitingVerification: sudah bayar, upload bukti, menunggu admin
     *   - Approved/Rejected/Cancelled: sudah diproses
     */
    if ((int) $extension['rental_id'] !== (int) $rental['rental_id'] || $extension['status'] !== 'AwaitingVerification') {
        $pdo->rollBack();
        json_error('INVALID_STATUS_TRANSITION', 'Pengajuan sudah diproses atau berubah status', 409);
    }

    /**
     * VALIDASI: PAYMENT PROOF EXISTS
     * ==============================
     * Harus ada payment_proof_url (sudah upload bukti).
     */
    if (empty($extension['payment_proof_url'])) {
        $pdo->rollBack();
        json_error('PAYMENT_PROOF_REQUIRED', 'Bukti pembayaran belum tersedia', 409);
    }

    /* =========================================
       4. RE-VERIFY ADMIN ROLE (SESSION FIXATION PROTECTION)
       ========================================= */
    /**
     * CROSS-CHECK ADMIN ROLE DI DATABASE
     * ==================================
     * Double-check admin masih valid di DB (prevent session tampering).
     * Dilakukan SETELAH lock untuk konsistensi.
     */
    $adminCheck = $pdo->prepare(
        "SELECT 1
         FROM users
         WHERE user_id = :id
           AND role = :role"
    );
    $adminCheck->execute([
        'id' => (int) $auth['user_id'],
        'role' => $auth['role']
    ]);

    if (!$adminCheck->fetchColumn()) {
        $pdo->rollBack();
        json_error('FORBIDDEN', 'Akun admin tidak valid', 403);
    }

    /**
     * RESULT BASE OBJECT
     * ==================
     */
    $result = [
        'extension_id' => $extensionId,
        'rental_id' => (int) $rental['rental_id']
    ];

    /* =========================================
       5. PROCESS APPROVE (COMPLEX VALIDATION)
       ========================================= */
    if ($action === 'approve') {

        /**
         * VALIDASI RENTAL AKSI & ELIGIBLE
         * ===============================
         * Semua kondisi harus true:
         * 1. rental_status = 'Rented' (sedang aktif, bukan Overdue/Returned)
         * 2. fulfillment_status = 'Complete' (sudah delivered ke customer)
         * 3. payment_status = 'Paid' (sudah bayar rental asli)
         * 4. end_time > NOW() (belum jatuh tempo - strtotime untuk compare)
         *
         * Jika salah satu gagal -> RENTAL_NOT_ACTIVE (409)
         */
        if (
            $rental['rental_status'] !== 'Rented' ||
            $booking['fulfillment_status'] !== 'Complete' ||
            $rental['payment_status'] !== 'Paid' ||
            strtotime($rental['end_time']) <= time()
        ) {
            $pdo->rollBack();

            json_error('RENTAL_NOT_ACTIVE', 'Rental sudah tidak aktif atau jatuh tempo', 409);
        }

        /**
         * VALIDASI MAX DURATION (7 HARI TOTAL)
         * ====================================
         * currentDays = duration_hours / 24 (integer division)
         * extraDays = extension.extra_days
         * Total <= 7 hari (168 jam)
         */
        $days = (int) $extension['extra_days'];
        $currentDays = intdiv(
            (int) $rental['duration_hours'],
            24
        );

        if ($currentDays + $days > 7) {
            $pdo->rollBack();

            json_error('MAX_DURATION_EXCEEDED', 'Total rental maksimal 7 hari', 409);
        }

        /**
         * CALCULATE NEW END TIME
         * ======================
         * oldEnd = rental.end_time (DateTimeImmutable)
         * newEnd = oldEnd + extraDays
         */
        $oldEnd = new DateTimeImmutable(
            $rental['end_time']
        );

        $newEnd = $oldEnd->modify("+{$days} days");

        /**
         * SCHEDULE CONFLICT CHECK
         * =======================
         * Cek apakah device sudah dibooking rental LAIN di range [oldEnd, newEnd).
         *
         * Query: EXISTS subquery dengan kondisi overlap kompleks.
         *
         * FILTER RENTAL LAIN (v_rental):
         * - device_id = target device
         * - rental_id <> current rental (exclude self)
         * - booking.fulfillment_status <> 'Cancelled'
         * - rental_status IN ('Booked', 'Rented', 'Overdue')
         * - payment_status IN ('Pending', 'AwaitingVerification', 'Paid')
         * - Payment tidak expired: (paid/awaiting) OR (pending + expires_at > now)
         *
         * OVERLAP CONDITIONS (OR):
         * 1. Device being delivered: Shipped + Paid
         * 2. Unresolved delayed delivery: Booked + Confirmed + Paid + scheduled_at < now
         * 3. Overdue rental: rental_status = 'Overdue'
         * 4. Rented but end_time < now: implicitly overdue
         * 5. Normal overlap: other.start < newEnd AND other.end > oldEnd
         *
         * Parameter binding: device_id, rental_id, old_end, new_end
         */
        $conflict = $pdo->prepare(
            "SELECT EXISTS (
                SELECT 1
                FROM v_rental r

                JOIN booking b
                    ON b.booking_id = r.booking_id

                JOIN payment p
                    ON p.booking_id = b.booking_id

                WHERE r.device_id = :device_id

                AND r.rental_id <> :rental_id

                AND b.fulfillment_status <> 'Cancelled'

                AND r.rental_status IN (
                    'Booked',
                    'Rented',
                    'Overdue'
                )

                AND p.payment_status IN (
                    'Pending',
                    'AwaitingVerification',
                    'Paid'
                )

                AND (
                    p.payment_status <> 'Pending'
                    OR p.payment_expires_at IS NULL
                    OR p.payment_expires_at >
                        clock_timestamp()
                )

                AND (

                    -- Device currently being delivered.
                    (
                        b.fulfillment_status = 'Shipped'
                        AND p.payment_status = 'Paid'
                    )

                    OR

                    -- Unresolved delayed delivery.
                    (
                        r.rental_status = 'Booked'
                        AND b.fulfillment_status = 'Confirmed'
                        AND p.payment_status = 'Paid'
                        AND b.scheduled_at IS NOT NULL
                        AND b.scheduled_at <
                            clock_timestamp()
                    )

                    OR

                    r.rental_status = 'Overdue'

                    OR

                    (
                        r.rental_status = 'Rented'
                        AND r.end_time <
                            clock_timestamp()
                    )

                    OR

                    -- Normal extension overlap.
                    (
                        r.start_time <
                            CAST(:new_end AS TIMESTAMPTZ)

                        AND r.end_time >
                            CAST(:old_end AS TIMESTAMPTZ)
                    )
                )
            )"
        );

        $conflict->execute([
            'device_id' => (int) $rental['device_id'],
            'rental_id' => (int) $rental['rental_id'],
            'old_end' => $oldEnd->format(DATE_ATOM),
            'new_end' => $newEnd->format(DATE_ATOM)
        ]);

        /**
         * CHECK CONFLICT RESULT
         * =====================
         * fetchColumn() return: true/1/'1'/'t'/'true' = conflict EXISTS
         * in_array check untuk handle PostgreSQL boolean variations.
         */
        if (in_array($conflict->fetchColumn(), [true, 1, '1', 't', 'true'], true)) {
            $pdo->rollBack();
            json_error('SLOT_TAKEN', 'Jadwal perangkat berbenturan dengan rental lain', 409);
        }

        /**
         * VALIDATE PAYMENT PROOF FILE (STORAGE)
         * =====================================
         * 1. Path format validation: extensions/{extension_id}/{32_hex}.(jpg|png)
         *    - Prevent path traversal & unauthorized file access
         * 2. storage_download(): verify file exists di private bucket
         *    - Throw exception jika file tidak ada
         *    - Download bytes (tidak disimpan, hanya verify)
         *
         * Catatan: Mengunduh file saja tidak membuktikan pembayaran valid.
         * Admin WAJIB meninjau bukti manual di UI sebelum approve.
         * payment_confirmed=true di request = admin sudah review.
         */
        $proofPath = (string) $extension['payment_proof_url'];

        $expectedPath = '~^extensions/' . $extensionId .
            '/[a-f0-9]{32}\.(jpg|png)$~D';

        if (!preg_match($expectedPath, $proofPath)) {
            $pdo->rollBack();
            json_error('INVALID_PAYMENT_PROOF', 'Path bukti pembayaran tidak valid', 409);
        }

        // Mengunduh file saja tidak membuktikan pembayaran.
        // Admin wajib meninjau bukti sebelum approve di UI.
        storage_download(storage_payment_bucket(), $proofPath);

        /**
         * UPDATE RENTAL: EXTEND DURATION
         * ==============================
         * UPDATE rental SET:
         * - duration_hours = duration_hours + (extra_days * 24)
         *
         * WHERE conditions (optimistic lock):
         * - rental_id = :rental_id
         * - rental_status = 'Rented' (masih aktif)
         * - (start_time + duration_hours * INTERVAL '1 hour') > clock_timestamp()
         *   (belum jatuh tempo - double check di DB)
         * - duration_hours + extra_hours <= 168 (max 7 hari - DB constraint)
         *
         * clock_timestamp() = actual transaction time (bukan statement start)
         * Lebih akurat untuk concurrency check.
         */
        $stmt = $pdo->prepare(
            "UPDATE rental
             SET duration_hours =
                    duration_hours + CAST(:hours AS INTEGER)
             WHERE rental_id = :rental_id
               AND rental_status = 'Rented'
               AND (
                   start_time + duration_hours * INTERVAL '1 hour'
               ) > clock_timestamp()
               AND duration_hours +
                    CAST(:limit_hours AS INTEGER) <= 168"
        );

        $stmt->execute([
            'hours' => $days * 24,
            'rental_id' => (int) $rental['rental_id'],
            'limit_hours' => $days * 24
        ]);

        /**
         * VALIDASI ROW COUNT
         * ==================
         * Harus update tepat 1 row.
         * Jika 0 -> rental sudah berubah (concurrent) -> RENTAL_CHANGED (409)
         */
        if ($stmt->rowCount() !== 1) {
            $pdo->rollBack();
            json_error('RENTAL_CHANGED', 'Rental berubah sebelum persetujuan selesai', 409);
        }

        /**
         * ADD APPROVE-SPECIFIC RESULT FIELDS
         * ==================================
         */
        $result['new_end_time'] = $newEnd->format(DATE_ATOM);
        $result['extra_days'] = $days;
        $result['additional_cost'] =
            (float) $rental['price_per_day'] * $days;
    }

    /* =========================================
       6. UPDATE EXTENSION STATUS (APPROVE/REJECT)
       ========================================= */
    /**
     * NEXT STATUS
     * ===========
     * approve -> 'Approved'
     * reject -> 'Rejected'
     */
    $nextStatus = $action === 'approve'
        ? 'Approved'
        : 'Rejected';

    /**
     * UPDATE RENTAL_EXTENSION
     * =======================
     * SET:
     * - status = :status (Approved/Rejected)
     * - reviewed_at = clock_timestamp() (waktu review)
     * - reviewed_by = :admin_id (audit trail)
     *
     * WHERE (optimistic lock):
     * - extension_id = :id
     * - status = 'AwaitingVerification' (belum diproses)
     */
    $stmt = $pdo->prepare(
        "UPDATE rental_extension
         SET status = :status,
             reviewed_at = clock_timestamp(),
             reviewed_by = :admin_id
         WHERE extension_id = :id
           AND status = 'AwaitingVerification'"
    );

    $stmt->execute([
        'status' => $nextStatus,
        'admin_id' => (int) $auth['user_id'],
        'id' => $extensionId
    ]);

    /**
     * VALIDASI ROW COUNT
     * ==================
     * Harus 1 row affected.
     */
    if ($stmt->rowCount() !== 1) {
        throw new RuntimeException('Gagal menyimpan keputusan admin');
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
        'data' => array_merge($result, [
            'extension_status' => $nextStatus,
            'reviewed_by' => (int) $auth['user_id']
        ])
    ]);

} catch (Throwable $e) {

    /**
     * ERROR HANDLING & ROLLBACK
     * =========================
     */
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log('Admin Extension Decision Error: ' . $e->getMessage());
    json_error('SERVER_ERROR', 'Keputusan Extend gagal diproses', 500);
}