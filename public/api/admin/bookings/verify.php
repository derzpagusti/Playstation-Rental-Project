<?php
/**
 * @file verify.php
 * @description Admin Booking Verify API Endpoint
 *
 * Endpoint untuk admin memverifikasi pembayaran dan mengkonfirmasi booking.
 * Proses lengkap: lock row (SELECT FOR UPDATE), validasi identity, validasi payment,
 * cek device availability, recheck reservation conflict, update payment + booking status.
 * Digunakan oleh admin-order-detail.js tombol "Verifikasi & Konfirmasi".
 *
 * FEATURES:
 * - Row-level locking: booking, customer, payment, device, rental (SELECT FOR UPDATE)
 * - Identity verification check: customer.identity_status = 'Verified' + doc uploaded + doc_type
 * - Payment verification:
 *   - QRIS: status=AwaitingVerification + proof_uploaded + proof path valid + file exists
 *   - Cash: status=Pending + not expired
 * - Device availability check: semua device status='Available'
 * - Rental status check: semua rental status='Booked'
 * - Reservation conflict recheck: overlap detection via v_rental view
 * - Atomic transaction: payment->Paid + booking->Confirmed + staff_id
 *
 * SECURITY:
 * - require_login(['admin', 'owner'])
 * - payment_confirmed=true wajib di body (admin attestation)
 * - booking_id integer >= 1 validation
 * - Prepared statements untuk SQL injection prevention
 * - File path validation untuk QRIS proof (regex pattern match)
 * - storage_download() verify file exists di bucket
 *
 * REQUEST:
 * POST /api/admin/bookings/verify.php
 * Content-Type: application/json
 * Body:
 * {
 *   "booking_id": int >= 1,
 *   "payment_confirmed": true  // wajib, admin attestation
 * }
 *
 * SUCCESS RESPONSE (200):
 * {
 *   "success": true,
 *   "data": {
 *     "booking_id": int,
 *     "booking_code": "string",
 *     "identity_status": "Verified",
 *     "payment_status": "Paid",
 *     "fulfillment_status": "Confirmed",
 *     "verified_by": "string",
 *     "items": [
 *       {"rental_id": int, "device_id": int, "rental_status": "Booked"}
 *     ]
 *   }
 * }
 *
 * ERROR RESPONSES:
 * - 405: METHOD_NOT_ALLOWED
 * - 422: VALIDATION_ERROR (invalid booking_id, missing payment_confirmed)
 * - 404: NOT_FOUND (booking/payment not found)
 * - 409: INVALID_STATUS_TRANSITION, IDENTITY_NOT_VERIFIED, PAYMENT_NOT_READY, PAYMENT_EXPIRED, DEVICE_UNAVAILABLE, SLOT_TAKEN
 * - 401/403: UNAUTHENTICATED/FORBIDDEN
 * - 500: SERVER_ERROR
 *
 * BUSINESS LOGIC - VERIFICATION FLOW:
 * ===================================
 * 1. START TRANSACTION
 * 2. Lock booking row (FOR UPDATE), check fulfillment_status='Pending'
 * 3. Lock customer row (FOR UPDATE), check identity_status='Verified' + doc uploaded
 * 4. Lock payment row (FOR UPDATE):
 *    - QRIS: status=AwaitingVerification + proof_url valid pattern + file exists
 *    - Cash: status=Pending + not expired
 * 5. Lock device rows (FOR UPDATE OF d), check status='Available'
 * 6. Lock rental rows (FOR UPDATE), check all rental_status='Booked'
 * 7. Recheck reservation conflicts per device (overlap detection)
 * 8. UPDATE payment: status='Paid', payment_verified_at=NOW(), paid_at=COALESCE(paid_at,NOW())
 * 9. UPDATE booking: staff_id=auth.user_id, fulfillment_status='Confirmed'
 * 10. COMMIT
 *
 * RESERVATION CONFLICT CHECK (Step 7):
 * ====================================
 * Query cek EXISTS overlapping rental untuk same device:
 * - Exclude current booking_id
 * - Exclude Cancelled fulfillment
 * - Rental status IN (Booked, Rented, Overdue)
 * - Payment status IN (Pending, AwaitingVerification, Paid) + Pending not expired
 * - Overlap conditions:
 *   a) Shipped + Paid (active delivery)
 *   b) Confirmed + Paid + scheduled_at past (active rental window)
 *   c) Overdue (still in possession)
 *   d) Rented + end_time future (currently rented)
 *   e) Time range overlap: planned_start < existing_end AND planned_end > existing_start
 * - estimatedStart = max(plannedStart, now) // earliest possible start
 * - estimatedEnd = estimatedStart + duration_hours
 *
 * @author NovaPS Team
 * @version 1.0.0
 */

require __DIR__ . '/../../../../app/includes/bootstrap.php';
require_once __DIR__ . '/../../../../app/includes/storage.php';

/**
 * VALIDASI HTTP METHOD
 * ====================
 * Hanya POST allowed untuk write endpoint.
 */
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('METHOD_NOT_ALLOWED', 'Gunakan metode POST', 405);
}

/**
 * AUTENTIKASI & AUTHORIZATION
 * ===========================
 * require_login(['admin', 'owner']) validasi session & role.
 * Return $auth array dengan user_id, full_name, role.
 */
$auth = require_login(['admin', 'owner']);

/**
 * READ & VALIDATE JSON BODY
 * =========================
 * read_json_body() parse input stream, validate JSON.
 * booking_id: integer >= 1 (required)
 * payment_confirmed: boolean true (required) - admin attestation bahwa pembayaran dikonfirmasi
 */
$input = read_json_body();

$bookingId = filter_var(
    $input['booking_id'] ?? null,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);

if ($bookingId === false || $bookingId === null) {
    json_error(
        'VALIDATION_ERROR',
        'booking_id harus bilangan bulat minimal 1',
        422
    );
}

/**
 * ADMIN ATTESTATION CHECK
 * =======================
 * Admin wajib menyatakan bahwa kedua pemeriksaan telah dilakukan:
 * 1. Identitas customer sudah diverifikasi
 * 2. Pembayaran sudah valid
 * payment_confirmed harus boolean true (bukan string "true").
 */
if (($input['payment_confirmed'] ?? null) !== true) {
    json_error('VERIFICATION_REQUIRED', 'Admin wajib mengonfirmasi pembayaran', 422);
}

try {
    /**
     * START TRANSACTION
     * =================
     * Semua operasi dalam satu transaksi atomic.
     * Rollback otomatis jika error di tengah.
     */
    $pdo->beginTransaction();

    /**
     * STEP 1: LOCK BOOKING & VALIDATE STATUS
     * ======================================
     * SELECT FOR UPDATE lock row booking.
     * Ambil: booking_id, booking_code, customer_id, fulfillment_status, scheduled_at
     * Validasi: fulfillment_status harus 'Pending' (belum diproses).
     */
    $stmt = $pdo->prepare(
        "SELECT booking_id, booking_code, customer_id, fulfillment_status, scheduled_at
         FROM booking
         WHERE booking_id = :booking_id
         FOR UPDATE"
    );
    $stmt->execute(['booking_id' => $bookingId]);
    $booking = $stmt->fetch();

    if (!$booking) {
        $pdo->rollBack();
        json_error('NOT_FOUND', 'Booking tidak ditemukan', 404);
    }

    if ($booking['fulfillment_status'] !== 'Pending') {
        $pdo->rollBack();
        json_error('INVALID_STATUS_TRANSITION', 'Pesanan sudah diproses sebelumnya', 409);
    }

    /**
     * STEP 2: LOCK CUSTOMER & VALIDATE IDENTITY VERIFICATION
     * ======================================================
     * SELECT FOR UPDATE lock row customer (users table).
     * Filter: role='customer' + user_id=booking.customer_id
     * Ambil: user_id, identity_status, identity_doc_type, identity_doc_url
     * Validasi: identity_status='Verified' + identity_doc_type not empty + identity_doc_url not empty
     * Semua 3 harus true untuk dianggap identity verified.
     */
    $stmt = $pdo->prepare(
        "SELECT
            user_id,
            identity_status,
            identity_doc_type,
            identity_doc_url
         FROM users
         WHERE user_id = :customer_id
           AND role = 'customer'
         FOR UPDATE"
    );

    $stmt->execute([
        'customer_id' => $booking['customer_id']
    ]);

    $customer = $stmt->fetch();

    if (!$customer || $customer['identity_status'] !== 'Verified' || empty($customer['identity_doc_type']) || trim((string) ($customer['identity_doc_url'] ?? '')) === '') {
        $pdo->rollBack();
        json_error('IDENTITY_NOT_VERIFIED', 'Verifikasi identitas customer terlebih dahulu melalui Manage Users', 409);
    }

    /**
     * STEP 3: LOCK PAYMENT & VALIDATE PAYMENT READY
     * =============================================
     * SELECT FOR UPDATE lock row payment.
     * Ambil: payment_id, payment_method, payment_status, payment_proof_url, payment_expires_at
     * Validasi per payment_method:
     * - QRIS: status='AwaitingVerification' + proof_url not empty + proof path valid regex + file exists
     * - Cash: status='Pending' + (expires_at null OR expires_at > now)
     */
    $stmt = $pdo->prepare(
        "SELECT payment_id, payment_method,
                payment_status, payment_proof_url,
                payment_expires_at
         FROM payment
         WHERE booking_id = :booking_id
         FOR UPDATE"
    );
    $stmt->execute(['booking_id' => $bookingId]);
    $payment = $stmt->fetch();

    if (!$payment) {
        $pdo->rollBack();
        json_error(
            'PAYMENT_NOT_FOUND',
            'Data pembayaran tidak ditemukan',
            404
        );
    }

    $method = $payment['payment_method'];
    $status = $payment['payment_status'];

    if ($method === 'QRIS') {
        /**
         * QRIS VALIDATION
         * ===============
         * - Status harus 'AwaitingVerification' (customer sudah upload proof)
         * - proof_url tidak kosong
         * - Proof path harus match pattern: bookings/{booking_id}/{32-char-hex}.(jpg|png)
         * - File harus exist di storage bucket (storage_download verify)
         */
        if (
            $status !== 'AwaitingVerification' ||
            empty($payment['payment_proof_url'])
        ) {
            $pdo->rollBack();
            json_error(
                'PAYMENT_NOT_READY',
                'Bukti pembayaran QRIS belum siap diverifikasi',
                409
            );
        }

        $proofPath = (string) $payment['payment_proof_url'];

        $expectedProof =
            '~^bookings/' . $bookingId .
            '/[a-f0-9]{32}\.(jpg|png)$~D';

        if (!preg_match($expectedProof, $proofPath)) {
            $pdo->rollBack();

            json_error(
                'PAYMENT_PROOF_UNAVAILABLE',
                'Lokasi bukti pembayaran tidak valid',
                409
            );
        }

        /**
         * VERIFY FILE EXISTS IN STORAGE
         * =============================
         * storage_download() akan throw exception jika file tidak ditemukan.
         * Ini memastikan bukti pembayaran fisik ada sebelum approve.
         */
        storage_download(
            storage_payment_bucket(),
            $proofPath
        );

    } elseif ($method === 'Cash') {
        /**
         * CASH VALIDATION
         * ===============
         * - Status harus 'Pending'
         * - Jika expires_at tidak null, harus > time() (belum expired)
         */
        if ($status !== 'Pending') {
            $pdo->rollBack();
            json_error(
                'INVALID_STATUS_TRANSITION',
                'Pembayaran Cash tidak lagi berstatus Pending',
                409
            );
        }

        if (
            $payment['payment_expires_at'] !== null &&
            strtotime($payment['payment_expires_at']) <= time()
        ) {
            $pdo->rollBack();
            json_error(
                'PAYMENT_EXPIRED',
                'Batas waktu pembayaran telah berakhir',
                409
            );
        }
    } else {
        $pdo->rollBack();
        json_error(
            'INVALID_PAYMENT_METHOD',
            'Metode pembayaran tidak didukung',
            409
        );
    }

    /**
     * STEP 4: LOCK DEVICES & VALIDATE AVAILABILITY
     * ============================================
     * SELECT FOR UPDATE OF d (lock hanya device table, bukan rental).
     * Join device d + rental r ON r.device_id = d.device_id
     * WHERE r.booking_id = :booking_id
     * Validasi: semua device status='Available'
     */
    //Lock booking devices
    $deviceStmt = $pdo->prepare(
        "SELECT
            d.device_id,
            d.status
        FROM device d
        JOIN rental r
            ON r.device_id = d.device_id
        WHERE r.booking_id = :booking_id
        ORDER BY d.device_id
        FOR UPDATE OF d"
    );

    $deviceStmt->execute([
        'booking_id' => $bookingId
    ]);

    $devices = $deviceStmt->fetchAll(PDO::FETCH_ASSOC);

    if (!$devices) {
        $pdo->rollBack();
        json_error('DEVICE_NOT_FOUND', 'Booking tidak memiliki perangkat', 409);
    }

    foreach ($devices as $device) {
        if ($device['status'] !== 'Available') {
            $pdo->rollBack();
            json_error('DEVICE_UNAVAILABLE', "Perangkat ID {$device['device_id']} " . "tidak tersedia", 409);
        }
    }

    /**
     * STEP 5: LOCK RENTALS & VALIDATE ALL BOOKED
     * ==========================================
     * SELECT FOR UPDATE lock rental rows.
     * Ambil: rental_id, device_id, rental_status, start_time, duration_hours
     * Validasi: semua rental_status='Booked'
     * Jika ada yang sudah Rented/Overdue/Returned -> tidak bisa verify.
     */
    // 4. Pastikan seluruh rental masih berstatus Booked.
    $stmt = $pdo->prepare(
        "SELECT rental_id, device_id, rental_status, start_time, duration_hours
         FROM rental
         WHERE booking_id = :booking_id
         ORDER BY rental_id
         FOR UPDATE"
    );
    $stmt->execute(['booking_id' => $bookingId]);
    $rentals = $stmt->fetchAll();

    if (!$rentals) {
        $pdo->rollBack();
        json_error(
            'INVALID_STATUS_TRANSITION',
            'Booking tidak memiliki item rental',
            409
        );
    }

    foreach ($rentals as $rental) {
        if ($rental['rental_status'] !== 'Booked') {
            $pdo->rollBack();
            json_error(
                'INVALID_STATUS_TRANSITION',
                'Seluruh item rental harus berstatus Booked',
                409
            );
        }
    }

    /**
     * STEP 6: RECHECK RESERVATION AVAILABILITY (CONFLICT DETECTION)
     * ==============================================================
     * Untuk setiap rental item, cek apakah device memiliki konflik jadwal
     * dengan booking LAIN yang masih aktif.
     *
     * Query kompleks dengan kondisi overlap:
     * - Exclude current booking_id
     * - Exclude Cancelled fulfillment
     * - Rental status IN (Booked, Rented, Overdue)
     * - Payment status IN (Pending, AwaitingVerification, Paid) + Pending not expired
     * - Overlap conditions (OR):
     *   a) Shipped + Paid (active delivery)
     *   b) Confirmed + Paid + scheduled_at past (active rental window)
     *   c) Overdue (still in possession)
     *   d) Rented + end_time future (currently rented)
     *   e) Time range overlap: planned_start < existing_end AND planned_end > existing_start
     *
     * estimatedStart = max(plannedStart, now) // earliest possible start
     * estimatedEnd = estimatedStart + duration_hours
     */
    /* =========================================
    Recheck reservation availability
    ========================================= */
    $timezone = new DateTimeZone('Asia/Jakarta');

    $now = new DateTimeImmutable('now', $timezone);

    $conflictStmt = $pdo->prepare(
        "SELECT EXISTS (
        SELECT 1
        FROM v_rental r

        JOIN booking b
            ON b.booking_id = r.booking_id

        JOIN payment p
            ON p.booking_id = b.booking_id

        WHERE r.device_id = :device_id

          AND r.booking_id <> :booking_id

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
                  statement_timestamp()
          )

          AND (
              (
                  b.fulfillment_status = 'Shipped'
                  AND p.payment_status = 'Paid'
              )

              OR

              (
                  r.rental_status = 'Booked'
                  AND b.fulfillment_status = 'Confirmed'
                  AND p.payment_status = 'Paid'
                  AND b.scheduled_at IS NOT NULL
                  AND b.scheduled_at <
                      statement_timestamp()
              )

              OR

              r.rental_status = 'Overdue'

              OR

              (
                  r.rental_status = 'Rented'
                  AND r.end_time <
                      statement_timestamp()
              )

              OR

              (
                  r.start_time <
                      CAST(:end_time AS TIMESTAMPTZ)

                  AND r.end_time >
                      CAST(:start_time AS TIMESTAMPTZ)
                )
            )
        )"
    );

    foreach ($rentals as $rental) {
        $plannedStart = new DateTimeImmutable($rental['start_time']);

        //Estimate the earliest possible rental start
        $estimatedStart = $plannedStart > $now
            ? $plannedStart
            : $now;

        $estimatedEnd = $estimatedStart->modify('+' . (int) $rental['duration_hours'] . ' hours');

        $conflictStmt->execute([
            'device_id' => (int) $rental['device_id'],
            'booking_id' => $bookingId,
            'start_time' => $estimatedStart->format(DATE_ATOM),
            'end_time' => $estimatedEnd->format(DATE_ATOM)
        ]);

        $hasConflict = in_array($conflictStmt->fetchColumn(), [true, 1, '1', 't', 'true'], true);

        if ($hasConflict) {
            $pdo->rollBack();
            json_error('SLOT_TAKEN', 'Jadwal perangkat sudah tidak tersedia. ' . 'Periksa reservasi yang berbenturan ' . 'sebelum menyetujui pembayaran', 409);
        }
    }

    /**
     * STEP 7: UPDATE PAYMENT -> PAID
     * ==============================
     * UPDATE payment SET:
     * - payment_status = 'Paid'
     * - payment_verified_at = NOW() (waktu verifikasi admin)
     * - paid_at = COALESCE(paid_at, NOW()) (jika belum ada, set NOW)
     * WHERE payment_id = :payment_id AND payment_status = :current_status (optimistic lock)
     * Validasi rowCount() === 1.
     */
    // 6. Setujui pembayaran.
    $stmt = $pdo->prepare(
        "UPDATE payment
     SET payment_status = 'Paid',
         payment_verified_at = NOW(),
         paid_at = COALESCE(paid_at, NOW())
     WHERE payment_id = :payment_id
       AND payment_status = :current_status"
    );
    $stmt->execute([
        'payment_id' => $payment['payment_id'],
        'current_status' => $status
    ]);

    if ($stmt->rowCount() !== 1) {
        throw new RuntimeException(
            'Status pembayaran gagal diperbarui'
        );
    }

    /**
     * STEP 8: UPDATE BOOKING -> CONFIRMED
     * ===================================
     * UPDATE booking SET:
     * - staff_id = auth.user_id (admin yang verify)
     * - fulfillment_status = 'Confirmed'
     * WHERE booking_id = :booking_id AND fulfillment_status = 'Pending' (optimistic lock)
     * Validasi rowCount() === 1.
     */
    // 7. Konfirmasi booking setelah pembayaran diverifikasi.
    $stmt = $pdo->prepare(
        "UPDATE booking
     SET staff_id = :staff_id,
         fulfillment_status = 'Confirmed'
     WHERE booking_id = :booking_id
       AND fulfillment_status = 'Pending'"
    );

    $stmt->execute([
        'staff_id' => (int) $auth['user_id'],
        'booking_id' => $bookingId
    ]);

    if ($stmt->rowCount() !== 1) {
        throw new RuntimeException('Gagal mengubah status pesanan menjadi Confirmed');
    }

    /**
     * COMMIT TRANSACTION
     * ==================
     * Semua update berhasil, commit transaksi.
     */
    $pdo->commit();

    /**
     * SUCCESS RESPONSE
     * ================
     * Return booking info terbaru setelah verifikasi.
     * Items: map rental array ke format response.
     */
    json_response([
        'success' => true,
        'data' => [
            'booking_id' => (int) $booking['booking_id'],
            'booking_code' => $booking['booking_code'],
            'identity_status' => $customer['identity_status'],
            'payment_status' => 'Paid',
            'fulfillment_status' => 'Confirmed',
            'verified_by' => $auth['full_name'],
            'items' => array_map(
                static fn(array $rental): array => [
                    'rental_id' => (int) $rental['rental_id'],
                    'device_id' => (int) $rental['device_id'],
                    'rental_status' => $rental['rental_status']
                ],
                $rentals
            )
        ]
    ]);

} catch (Throwable $e) {
    /**
     * ERROR HANDLING
     * ==============
     * Rollback transaksi jika masih aktif.
     * Log error detail untuk debugging.
     * Return generic SERVER_ERROR ke client.
     */
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log(
        'Admin Booking Verify API Error: ' . $e->getMessage()
    );

    json_error(
        'SERVER_ERROR',
        'Verifikasi booking gagal diproses', 500
    );
}