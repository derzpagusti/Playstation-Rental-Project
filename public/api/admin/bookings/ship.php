<?php
/**
 * @file ship.php
 * @description Admin Booking Ship API Endpoint
 *
 * Endpoint untuk admin menandai booking sebagai dikirim (Shipped).
 * Proses lengkap: lock row, validasi status Confirmed+Paid, cek timing (1 jam sebelum scheduled),
 * cek device availability, cek physical conflict (device sedang dipakai/dikirim booking lain),
 * cek delayed conflict (reservasi terlambat dengan jadwal lebih awal), cek schedule conflict,
 * update booking fulfillment_status='Shipped' + shipped_at.
 * Digunakan oleh admin-order-detail.js tombol "Kirim Perangkat".
 *
 * FEATURES:
 * - Row-level locking: booking+payment (FOR UPDATE OF b,p), device (FOR UPDATE OF d), rental (FOR UPDATE)
 * - Status validation: fulfillment_status='Confirmed' + payment_status='Paid'
 * - Timing validation: pre-order bisa dikirim 1 jam sebelum scheduled_at (atau immediate jika scheduled_at null)
 * - Device availability: semua device status='Available'
 * - Rental status: semua rental status='Booked'
 * - Physical conflict check: device sedang Rented/Overdue atau Booked+Shipped di booking lain
 * - Delayed conflict check: reservasi Confirmed+Paid dengan scheduled_at < now (terlambat) dan priority lebih tinggi
 * - Schedule conflict check: overlap dengan reservasi Booked lain (Pending/Confirmed/Shipped + valid payment)
 * - Atomic transaction: UPDATE booking SET fulfillment_status='Shipped', shipped_at=clock_timestamp()
 *
 * SECURITY:
 * - require_login(['admin', 'owner'])
 * - shipping_confirmed=true wajib di body (admin attestation)
 * - booking_id integer >= 1 validation
 * - Prepared statements untuk SQL injection prevention
 * - Cache-Control: private, no-store
 *
 * REQUEST:
 * POST /api/admin/bookings/ship.php
 * Content-Type: application/json
 * Body:
 * {
 *   "booking_id": int >= 1,
 *   "shipping_confirmed": true  // wajib, admin attestation
 * }
 *
 * SUCCESS RESPONSE (200):
 * {
 *   "success": true,
 *   "data": {
 *     "booking_id": int,
 *     "booking_code": "string",
 *     "payment_status": "Paid",
 *     "fulfillment_status": "Shipped",
 *     "scheduled_at": "ISO8601|null",
 *     "shipped_at": "ISO8601",
 *     "shipped_by": "string"
 *   }
 * }
 *
 * ERROR RESPONSES:
 * - 405: METHOD_NOT_ALLOWED
 * - 422: VALIDATION_ERROR (invalid booking_id, missing shipping_confirmed)
 * - 404: NOT_FOUND
 * - 409: INVALID_STATUS_TRANSITION, SHIPPING_TOO_EARLY, DEVICE_UNAVAILABLE, EARLIER_RESERVATION_PENDING, SLOT_TAKEN
 * - 401/403: UNAUTHENTICATED/FORBIDDEN
 * - 500: SERVER_ERROR
 *
 * BUSINESS LOGIC - SHIPPING FLOW:
 * ===============================
 * 1. START TRANSACTION
 * 2. Lock booking+payment (FOR UPDATE OF b,p), check Confirmed+Paid
 * 3. Validate shipping timing: now >= scheduled_at - 1 hour (or scheduled_at null)
 * 4. Lock devices (FOR UPDATE OF d), check status='Available'
 * 5. Lock rentals (FOR UPDATE), check all rental_status='Booked', count match devices
 * 6. Physical conflict check per device:
 *    - EXIST rental WHERE device_id AND booking_id <> current
 *    - rental_status IN (Rented, Overdue) OR (Booked AND fulfillment_status='Shipped')
 * 7. Delayed conflict check per device:
 *    - EXIST rental WHERE device_id AND booking_id <> current
 *    - rental_status='Booked' + fulfillment_status='Confirmed' + payment_status='Paid'
 *    - scheduled_at IS NOT NULL AND scheduled_at < statement_timestamp() (terlambat)
 *    - Priority: (scheduled_at, booking_id) < (priority_start, priority_id)
 *    - priority_start = scheduledAt ?? now, priority_id = current booking_id
 * 8. Schedule conflict check per device:
 *    - EXIST v_rental WHERE device_id AND booking_id <> current
 *    - rental_status='Booked' + fulfillment_status IN (Pending,Confirmed,Shipped)
 *    - payment_status IN (Pending,AwaitingVerification,Paid) + Pending not expired
 *    - Time overlap: r.start_time < estimatedEnd AND r.end_time > estimatedStart
 *    - estimatedStart = scheduledAt > now ? scheduledAt : now
 *    - estimatedEnd = estimatedStart + duration_hours
 * 9. UPDATE booking SET fulfillment_status='Shipped', shipped_at=clock_timestamp() RETURNING shipped_at
 * 10. COMMIT
 *
 * PRIORITY SYSTEM (Delayed Conflict):
 * ===================================
 * "Earlier reservation pending" = reservasi yang scheduled_at lebih awal tapi terlambat dikirim.
 * Priority ordering: (scheduled_at ASC, booking_id ASC)
 * Jika ada reservasi dengan priority lebih tinggi (scheduled_at lebih awal), harus diselesaikan dulu.
 * Ini mencegah device "dipesan" oleh booking terlambat yang block booking dengan jadwal lebih awal.
 *
 * @author NovaPS Team
 * @version 1.0.0
 */

declare(strict_types=1);

require_once __DIR__ . '/../../../../app/includes/bootstrap.php';

// Prevent caching of sensitive shipping data
header('Cache-Control: private, no-store');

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
 * shipping_confirmed: boolean true (required) - admin attestation bahwa pengiriman dikonfirmasi
 */
$input = read_json_body();

$bookingId = filter_var(
    $input['booking_id'] ?? null,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);

if ($bookingId === false || $bookingId === null) {
    json_error('VALIDATION_ERROR', 'booking_id tidak valid', 422);
}

/**
 * ADMIN ATTESTATION CHECK
 * =======================
 * Admin wajib menyatakan bahwa pengiriman perangkat dikonfirmasi.
 * shipping_confirmed harus boolean true (bukan string "true").
 */
if (($input['shipping_confirmed'] ?? null) !== true) {
    json_error('CONFIRMATION_REQUIRED', 'Admin wajib mengonfirmasi pengiriman perangkat', 422);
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
     * STEP 1: LOCK BOOKING + PAYMENT & VALIDATE STATUS
     * ================================================
     * SELECT FOR UPDATE OF b, p lock row booking dan payment.
     * Ambil: booking_id, booking_code, fulfillment_status, scheduled_at, payment_status
     * Validasi: fulfillment_status='Confirmed' DAN payment_status='Paid'
     * Hanya booking yang sudah diverifikasi dan dibayar yang bisa dikirim.
     */
    // 1. Kunci booking dan payment.
    $stmt = $pdo->prepare(
        "SELECT
            b.booking_id,
            b.booking_code,
            b.fulfillment_status,
            b.scheduled_at,
            p.payment_status
         FROM booking b
         JOIN payment p
            ON p.booking_id = b.booking_id
         WHERE b.booking_id = :booking_id
         FOR UPDATE OF b, p"
    );

    $stmt->execute([
        'booking_id' => $bookingId
    ]);

    $booking = $stmt->fetch();

    if (!$booking) {
        $pdo->rollBack();

        json_error('NOT_FOUND', 'Booking tidak ditemukan', 404);
    }

    // 2. Hanya booking terkonfirmasi yang sudah dibayar.
    if ($booking['fulfillment_status'] !== 'Confirmed' || $booking['payment_status'] !== 'Paid') {
        $pdo->rollBack();

        json_error('INVALID_STATUS_TRANSITION', 'Hanya booking Confirmed dan Paid yang dapat dikirim', 409);
    }

    /**
     * STEP 2: VALIDATE SHIPPING TIMING
     * ================================
     * Pre-order (scheduled_at tidak null) bisa dikirim paling awal 1 jam sebelum jadwal.
     * Immediate order (scheduled_at null) bisa dikirim kapan saja.
     * Timezone: Asia/Jakarta (konsisten dengan DB).
     */
    // 3. Validasi jadwal pengiriman.
    $timezone = new DateTimeZone('Asia/Jakarta');

    $now = new DateTimeImmutable('now', $timezone);

    $scheduledAt = $booking['scheduled_at'] !== null
        ? new DateTimeImmutable($booking['scheduled_at'])
        : null;

    if ($scheduledAt !== null && $now < $scheduledAt->modify('-1 hour')) {
        $pdo->rollBack();

        json_error('SHIPPING_TOO_EARLY', 'Pre-order dapat dikirim paling awal satu jam sebelum jadwal', 409);
    }

    /**
     * STEP 3: LOCK DEVICES & VALIDATE AVAILABILITY
     * ============================================
     * SELECT FOR UPDATE OF d (lock hanya device table).
     * Join device d + rental r ON r.device_id = d.device_id
     * WHERE r.booking_id = :booking_id
     * ORDER BY d.device_id (consistent lock ordering防止死锁)
     * Validasi: semua device status='Available'
     */
    // 4. Kunci seluruh device berdasarkan urutan ID.
    $stmt = $pdo->prepare(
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

    $stmt->execute([
        'booking_id' => $bookingId
    ]);

    $devices = $stmt->fetchAll();

    if (!$devices) {
        throw new RuntimeException('Booking tidak memiliki perangkat');
    }

    foreach ($devices as $device) {
        if ($device['status'] !== 'Available') {
            $pdo->rollBack();

            json_error('DEVICE_UNAVAILABLE', "Perangkat ID {$device['device_id']} tidak tersedia", 409);
        }
    }

    /**
     * STEP 4: LOCK RENTALS & VALIDATE ALL BOOKED
     * ==========================================
     * SELECT FOR UPDATE lock rental rows.
     * Ambil: rental_id, device_id, duration_hours, rental_status
     * ORDER BY device_id (consistent lock ordering)
     * Validasi: semua rental_status='Booked'
     * Validasi: count(rentals) === count(devices) (data integrity)
     */
    // 5. Kunci rental pada booking ini.
    $stmt = $pdo->prepare(
        "SELECT
            rental_id,
            device_id,
            duration_hours,
            rental_status
         FROM rental
         WHERE booking_id = :booking_id
         ORDER BY device_id
         FOR UPDATE"
    );

    $stmt->execute([
        'booking_id' => $bookingId
    ]);

    $rentals = $stmt->fetchAll();

    if (count($rentals) !== count($devices)) {
        throw new RuntimeException('Jumlah rental dan perangkat tidak sesuai');
    }

    /**
     * PREPARE CONFLICT CHECK QUERIES
     * ==============================
     * Siapkan 3 prepared statements untuk conflict detection per device:
     * 1. physicalConflict: device sedang dipakai fisik (Rented/Overdue) atau dikirim (Booked+Shipped)
     * 2. delayedConflict: reservasi terlambat dengan priority lebih tinggi
     * 3. scheduleConflict: overlap jadwal dengan reservasi Booked lain
     */

    // 6. Periksa apakah unit masih digunakan
    // atau sedang dikirim untuk booking lain.
    $physicalConflict = $pdo->prepare(
        "SELECT EXISTS (
            SELECT 1
            FROM rental r
            JOIN booking b
                ON b.booking_id = r.booking_id
            WHERE r.device_id = :device_id
              AND r.booking_id <> :booking_id
              AND (
                  r.rental_status IN ('Rented', 'Overdue')
                  OR (
                      r.rental_status = 'Booked'
                      AND b.fulfillment_status = 'Shipped'
                  )
              )
        )"
    );

    /**
     * DELAYED CONFLICT CHECK
     * ======================
     * Cek reservasi Confirmed+Paid yang scheduled_at sudah lewat (terlambat).
     * Priority: (scheduled_at, booking_id) ASC - yang scheduled lebih awal priority lebih tinggi.
     * Jika ada reservasi dengan priority lebih tinggi, harus diselesaikan dulu.
     * Parameter: priority_start = scheduledAt ?? now, priority_id = current booking_id
     */
    /* =========================================
    Check earlier delayed reservations
    ========================================= */
    $delayedConflict = $pdo->prepare(
        "SELECT EXISTS (
            SELECT 1
            FROM rental r

            JOIN booking b
                ON b.booking_id = r.booking_id
            JOIN payment p
                ON p.booking_id = b.booking_id

            WHERE r.device_id = :device_id
            AND r.booking_id <> :booking_id
            AND r.rental_status = 'Booked'
            AND b.fulfillment_status = 'Confirmed'
            AND p.payment_status = 'Paid'
            AND b.scheduled_at IS NOT NULL
            AND b.scheduled_at <
                statement_timestamp()
            AND (
                b.scheduled_at,
                b.booking_id
            ) < (
                CAST(:priority_start AS TIMESTAMPTZ),
                CAST(:priority_id AS INTEGER)
            )
        )"
    );

    /**
     * SCHEDULE CONFLICT CHECK
     * =======================
     * Cek overlap jadwal dengan reservasi Booked lain yang masih valid.
     * Conditions:
     * - rental_status='Booked'
     * - fulfillment_status IN (Pending, Confirmed, Shipped) - booking belum Complete/Cancelled
     * - payment_status IN (Pending, AwaitingVerification, Paid) - payment valid
     * - Pending payment: not expired (payment_expires_at > clock_timestamp())
     * - Time overlap: r.start_time < estimatedEnd AND r.end_time > estimatedStart
     */
    // 7. Periksa konflik jadwal dengan reservasi lain.
    $scheduleConflict = $pdo->prepare(
        "SELECT EXISTS (
            SELECT 1
            FROM v_rental r
            JOIN booking b
                ON b.booking_id = r.booking_id
            JOIN payment p
                ON p.booking_id = b.booking_id
            WHERE r.device_id = :device_id
              AND r.booking_id <> :booking_id
              AND r.rental_status = 'Booked'
              AND b.fulfillment_status IN (
                  'Pending', 'Confirmed', 'Shipped'
              )
              AND p.payment_status IN (
                  'Pending', 'AwaitingVerification', 'Paid'
              )
              AND (
                  p.payment_status <> 'Pending'
                  OR p.payment_expires_at IS NULL
                  OR p.payment_expires_at > clock_timestamp()
              )
              AND (
                  r.start_time < CAST(:end_time AS TIMESTAMPTZ)
                  AND r.end_time > CAST(:start_time AS TIMESTAMPTZ)
              )
        )"
    );

    /**
     * CALCULATE ESTIMATED RENTAL WINDOW
     * =================================
     * Untuk pre-order: estimatedStart = scheduledAt (customer chosen time)
     * Untuk immediate: estimatedStart = now
     * estimatedEnd = estimatedStart + duration_hours
     * Digunakan untuk scheduleConflict check.
     */
    // Untuk pre-order, estimasi mulai tidak lebih awal
    // dari jadwal yang dipilih customer.
    $estimatedStart = (
        $scheduledAt !== null &&
        $scheduledAt > $now
    ) ? $scheduledAt : $now;

    $priorityStart = $scheduledAt ?? $now;

    /**
     * PER-DEVICE CONFLICT CHECKS
     * ==========================
     * Loop setiap rental item, jalankan 3 conflict checks.
     * Semua harus pass untuk bisa ship.
     */
    foreach ($rentals as $rental) {
        // Validasi rental status masih Booked
        if ($rental['rental_status'] !== 'Booked') {
            $pdo->rollBack();

            json_error('INVALID_STATUS_TRANSITION', 'Seluruh rental harus berstatus Booked', 409);
        }

        $deviceId = (int) $rental['device_id'];

        // 6a. PHYSICAL CONFLICT: device sedang dipakai/dikirim booking lain
        $physicalConflict->execute([
            'device_id' => $deviceId,
            'booking_id' => $bookingId
        ]);

        if ($physicalConflict->fetchColumn()) {
            $pdo->rollBack();

            json_error('DEVICE_UNAVAILABLE', "Perangkat ID {$deviceId} masih digunakan atau dikirim", 409);
        }

        // 6b. DELAYED CONFLICT: reservasi terlambat dengan priority lebih tinggi
        $delayedConflict->execute([
            'device_id' => $deviceId,
            'booking_id' => $bookingId,
            'priority_start' => $priorityStart->format(DATE_ATOM),
            'priority_id' => $bookingId
        ]);

        $hasDelayedConflict = in_array($delayedConflict->fetchColumn(), [true, 1, '1', 't', 'true'], true);

        if ($hasDelayedConflict) {
            $pdo->rollBack();
            json_error('EARLIER_RESERVATION_PENDING', 'Perangkat masih memiliki reservasi ' . 'terlambat dengan jadwal yang lebih awal. ' . 'Selesaikan reservasi tersebut terlebih dahulu', 409);
        }

        // 6c. SCHEDULE CONFLICT: overlap dengan reservasi Booked lain
        $estimatedEnd = $estimatedStart->modify(
            '+' . (int) $rental['duration_hours'] . ' hours'
        );

        $scheduleConflict->execute([
            'device_id' => $deviceId,
            'booking_id' => $bookingId,
            'start_time' => $estimatedStart->format(DATE_ATOM),
            'end_time' => $estimatedEnd->format(DATE_ATOM)
        ]);

        if ($scheduleConflict->fetchColumn()) {
            $pdo->rollBack();

            json_error('SLOT_TAKEN', 'Pengiriman berpotensi mengganggu reservasi lain', 409);
        }
    }

    /**
     * STEP 5: UPDATE BOOKING -> SHIPPED
     * =================================
     * UPDATE booking SET:
     * - fulfillment_status = 'Shipped'
     * - shipped_at = clock_timestamp() (waktu aktual transaksi commit)
     * WHERE booking_id = :booking_id AND fulfillment_status = 'Confirmed' (optimistic lock)
     * RETURNING shipped_at untuk response.
     * Validasi row returned (shipped_at not null).
     */
    // 8. Catat pengiriman perangkat.
    $stmt = $pdo->prepare(
        "UPDATE booking
         SET fulfillment_status = 'Shipped',
             shipped_at = clock_timestamp()
         WHERE booking_id = :booking_id
           AND fulfillment_status = 'Confirmed'
         RETURNING shipped_at"
    );

    $stmt->execute([
        'booking_id' => $bookingId
    ]);

    $shippedAt = $stmt->fetchColumn();

    if (!$shippedAt) {
        throw new RuntimeException('Gagal memperbarui status pengiriman');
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
     * Return booking info terbaru setelah shipping.
     */
    json_response([
        'success' => true,
        'data' => [
            'booking_id' => $bookingId,
            'booking_code' => $booking['booking_code'],
            'payment_status' => 'Paid',
            'fulfillment_status' => 'Shipped',
            'scheduled_at' => $booking['scheduled_at'],
            'shipped_at' => $shippedAt,
            'shipped_by' => $auth['full_name']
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
        'Admin Booking Ship API Error: ' . $e->getMessage()
    );

    json_error('SERVER_ERROR', 'Pengiriman booking gagal diproses', 500);
}