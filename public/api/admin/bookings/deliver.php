<?php
/**
 * @file deliver.php
 * @description Admin Booking Delivery Confirmation API Endpoint
 *
 * Endpoint untuk admin mengonfirmasi customer telah menerima perangkat (delivery complete).
 * Memindahkan booking dari Shipped -> Complete, activate rental (Booked -> Rented).
 *
 * FLOW DELIVERY:
 * 1. Validasi input: booking_id + delivery_confirmed=true (wajib)
 * 2. Begin transaction + FOR UPDATE locks
 * 3. Lock & validate booking:
 *    - fulfillment_status='Shipped' + payment_status='Paid'
 * 4. Lock & validate devices: semua status='Available'
 * 5. Lock & validate rentals: semua status='Booked'
 * 6. Check scheduled_at: pre-order tidak bisa diaktifkan sebelum jadwal
 * 7. Calculate activated_at = clock_timestamp() (single activation time for all)
 * 8. Recheck availability untuk new time slot (shifted to actual delivery time)
 * 9. Update rentals: status='Rented', rented_at, start_time, overdue_at=NULL
 * 10. Update booking: fulfillment_status='Complete', completed_at
 * 11. Commit transaction
 *
 * SECURITY FEATURES:
 * - require_login(['admin', 'owner'])
 * - delivery_confirmed=true required (explicit admin confirmation)
 * - Row-level locking: FOR UPDATE OF b,p (booking+payment), FOR UPDATE OF d (devices), FOR UPDATE (rentals)
 * - Race condition prevention: recheck availability dengan new_start/new_end
 * - Pre-order protection: scheduled_at check sebelum activasi
 * - Transaction atomicity
 * - Cache-Control: private, no-store
 *
 * REQUEST:
 * POST /api/admin/bookings/deliver.php
 * Content-Type: application/json
 * Body: { "booking_id": int, "delivery_confirmed": true }
 *
 * SUCCESS RESPONSE (200):
 * {
 *   "success": true,
 *   "data": {
 *     "booking_id": int,
 *     "booking_code": "string",
 *     "payment_status": "Paid",
 *     "fulfillment_status": "Complete",
 *     "scheduled_at": "ISO8601|null",
 *     "completed_at": "ISO8601",
 *     "items": [
 *       {"rental_id":int,"device_id":int,"start_time":"ISO8601","end_time":"ISO8601","rental_status":"Rented"}
 *     ]
 *   }
 * }
 *
 * ERROR RESPONSES:
 * - 405: METHOD_NOT_ALLOWED
 * - 422: VALIDATION_ERROR / CONFIRMATION_REQUIRED
 * - 404: NOT_FOUND
 * - 409: INVALID_STATUS_TRANSITION / DEVICE_UNAVAILABLE / RENTAL_TOO_EARLY / SLOT_TAKEN
 * - 500: SERVER_ERROR
 *
 * KEY DIFFERENCES FROM VERIFY:
 * ==========================
 * - verify.php: Payment verification (Pending -> Paid, Pending -> Confirmed)
 * - deliver.php: Device handover confirmation (Shipped -> Complete, Booked -> Rented)
 * - deliver.php uses activated_at = NOW() as actual rental start
 * - deliver.php checks scheduled_at (pre-order timing)
 * - deliver.php conflict check uses activated_at as new_start (not planned)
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
 * private, no-store: prevent caching sensitive delivery confirmation data.
 */
header('Cache-Control: private, no-store');

/**
 * VALIDASI HTTP METHOD
 * ====================
 * Hanya POST allowed untuk mutating operation.
 */
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('METHOD_NOT_ALLOWED', 'Gunakan POST', 405);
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
 * Harus integer >= 1.
 */
$bookingId = filter_var(
    $input['booking_id'] ?? null,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);

if ($bookingId === false || $bookingId === null) {
    json_error('VALIDATION_ERROR', 'booking_id tidak valid', 422);
}

/**
 * VALIDASI DELIVERY_CONFIRMED
 * ===========================
 * Admin WAJIB eksplisit confirm delivery (checkbox di UI).
 * Mencegah accidental delivery completion.
 */
if (($input['delivery_confirmed'] ?? null) !== true) {
    json_error(
        'CONFIRMATION_REQUIRED',
        'Admin wajib mengonfirmasi penerimaan perangkat',
        422
    );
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
     * Validasi: fulfillment_status='Shipped' + payment_status='Paid'
     * Hanya pesanan yang sudah shipped DAN paid yang bisa di-deliver.
     */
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

    $stmt->execute(['booking_id' => $bookingId]);
    $booking = $stmt->fetch();

    if (!$booking) {
        $pdo->rollBack();
        json_error('NOT_FOUND', 'Booking tidak ditemukan', 404);
    }

    if (
        $booking['fulfillment_status'] !== 'Shipped' ||
        $booking['payment_status'] !== 'Paid'
    ) {
        $pdo->rollBack();

        json_error(
            'INVALID_STATUS_TRANSITION',
            'Hanya pesanan Shipped yang sudah dibayar dapat diselesaikan',
            409
        );
    }

    /**
     * STEP 2: LOCK & VALIDATE DEVICES
     * ===============================
     * FOR UPDATE OF d lock device rows.
     * Validasi: semua device status='Available' (masih di gudang, belum diambil customer lain)
     * Join device -> rental -> booking untuk get devices dalam booking ini.
     */
    $stmt = $pdo->prepare(
        "SELECT d.device_id, d.status
         FROM device d
         JOIN rental r ON r.device_id = d.device_id
         WHERE r.booking_id = :booking_id
         ORDER BY d.device_id
         FOR UPDATE OF d"
    );

    $stmt->execute(['booking_id' => $bookingId]);
    $lockedDevices = $stmt->fetchAll();

    if (!$lockedDevices) {
        throw new RuntimeException('Tidak ada perangkat pada booking');
    }

    foreach ($lockedDevices as $device) {
        if ($device['status'] !== 'Available') {
            $pdo->rollBack();
            json_error('DEVICE_UNAVAILABLE', "Perangkat ID {$device['device_id']} tidak dapat diaktifkan", 409);
        }
    }

    /**
     * STEP 3: LOCK & VALIDATE RENTALS
     * ===============================
     * FOR UPDATE lock rental rows.
     * Validasi: semua rental_status='Booked' (belum rented/overdue)
     * Count check: jumlah rental harus == jumlah locked devices (integrity check)
     */
    $stmt = $pdo->prepare(
        "SELECT rental_id, device_id, duration_hours,
                rental_status
         FROM rental
         WHERE booking_id = :booking_id
         ORDER BY device_id
         FOR UPDATE"
    );

    $stmt->execute(['booking_id' => $bookingId]);
    $rentals = $stmt->fetchAll();

    if (count($rentals) !== count($lockedDevices)) {
        throw new RuntimeException(
            'Jumlah perangkat yang terkunci tidak sesuai'
        );
    }

    foreach ($rentals as $rental) {
        if ($rental['rental_status'] !== 'Booked') {
            $pdo->rollBack();
            json_error(
                'INVALID_STATUS_TRANSITION',
                'Seluruh perangkat harus berstatus Booked',
                409
            );
        }
    }

    /**
     * STEP 4: GET ACTIVATION TIMESTAMP
     * ================================
     * Single activation time untuk semua device dalam booking.
     * date_trunc('second', clock_timestamp()) -> precision ke detik.
     * clock_timestamp() = actual time of query execution (bukan transaction start).
     */
    $stmt = $pdo->query(
        "SELECT date_trunc('second', clock_timestamp()) AS activated_at"
    );

    $activatedAt = $stmt->fetchColumn();

    /**
     * STEP 5: PRE-ORDER SCHEDULE CHECK
     * ================================
     * Jika booking punya scheduled_at (pre-order),
     * tidak bisa diaktifkan sebelum jadwal.
     * Compare: actual activatedAt < scheduledAt -> error RENTAL_TOO_EARLY
     */
    if ($booking['scheduled_at'] !== null) {

        $scheduledAt = new DateTimeImmutable(
            $booking['scheduled_at']
        );

        $actualStart = new DateTimeImmutable(
            $activatedAt
        );

        if ($actualStart < $scheduledAt) {
            $pdo->rollBack();

            json_error(
                'RENTAL_TOO_EARLY',
                'Rental belum dapat dimulai sebelum jadwal pre-order',
                409
            );
        }
    }

    /**
     * STEP 6: RECHECK AVAILABILITY WITH ACTUAL DELIVERY TIME
     * =======================================================
     * Race condition prevention: delivery time mungkin != planned start_time.
     * Re-check conflicts menggunakan actual delivery time (activatedAt) sebagai new_start.
     *
     * Conflict query similar to verify.php tapi:
     * - new_start = activatedAt (actual delivery time)
     * - new_end = activatedAt + duration_hours
     * - Checks overlapping dengan other active rentals
     * - Considers: Shipped+Paid (active delivery), Rented, Overdue, time overlap
     */
    $conflictStmt = $pdo->prepare(
        "SELECT EXISTS (
            SELECT 1
            FROM v_rental other_r
            JOIN booking other_b
              ON other_b.booking_id = other_r.booking_id
            JOIN payment other_p
              ON other_p.booking_id = other_b.booking_id
            WHERE other_r.device_id = :device_id
              AND other_r.booking_id <> :booking_id
              AND other_r.rental_status IN (
                  'Booked', 'Rented', 'Overdue'
              )
              AND other_p.payment_status IN (
                  'Pending', 'AwaitingVerification', 'Paid'
              )
              AND (
                  other_p.payment_status <> 'Pending'
                  OR other_p.payment_expires_at IS NULL
                  OR other_p.payment_expires_at > clock_timestamp()
              )
              AND (
                  (
                      other_b.fulfillment_status = 'Shipped'
                      AND other_p.payment_status = 'Paid'
                  )
                  OR other_r.rental_status IN ('Rented', 'Overdue')
                  OR (
                      other_r.start_time < CAST(:new_end AS TIMESTAMPTZ)
                      AND other_r.end_time > CAST(:new_start AS TIMESTAMPTZ)
                  )
              )
        )"
    );

    /**
     * PREPARE RENTAL UPDATE STATEMENT
     * ===============================
     * Update rental: status='Rented', rented_at=activatedAt, start_time=new_start, overdue_at=NULL
     * WHERE rental_id = :rental_id AND rental_status = 'Booked' (optimistic lock)
     */
    $updateRental = $pdo->prepare(
        "UPDATE rental
         SET rental_status = 'Rented',
             rented_at = CAST(:activated_at AS TIMESTAMPTZ),
             start_time = CAST(:start_at AS TIMESTAMPTZ),
             overdue_at = NULL
         WHERE rental_id = :rental_id
           AND rental_status = 'Booked'"
    );

    $activated = [];

    foreach ($rentals as $rental) {
        /**
         * CALCULATE NEW TIME SLOT
         * =======================
         * newStart = activatedAt (actual delivery time)
         * newEnd = newStart + duration_hours
         */
        $newStart = new DateTimeImmutable($activatedAt);

        $newEnd = $newStart->modify(
            '+' . (int) $rental['duration_hours'] . ' hours'
        );

        /**
         * CONFLICT CHECK
         * ==============
         * Execute conflict query dengan new_start/new_end.
         * Jika conflict -> rollback + SLOT_TAKEN.
         */
        $conflictStmt->execute([
            'device_id' => (int) $rental['device_id'],
            'booking_id' => $bookingId,
            'new_start' => $newStart->format(DATE_ATOM),
            'new_end' => $newEnd->format(DATE_ATOM)
        ]);

        if ($conflictStmt->fetchColumn()) {
            $pdo->rollBack();

            json_error(
                'SLOT_TAKEN',
                'Jadwal baru berbenturan dengan reservasi lain. Perlu penanganan admin.',
                409
            );
        }

        /**
         * UPDATE RENTAL
         * =============
         * Execute update dengan activated_at + new_start.
         * RowCount harus 1.
         */
        $updateRental->execute([
            'activated_at' => $activatedAt,
            'start_at' => $newStart->format(DATE_ATOM),
            'rental_id' => (int) $rental['rental_id']
        ]);

        if ($updateRental->rowCount() !== 1) {
            throw new RuntimeException(
                'Gagal mengaktifkan rental'
            );
        }

        /**
         * BUILD RESPONSE ITEM
         * ===================
         */
        $activated[] = [
            'rental_id' => (int) $rental['rental_id'],
            'device_id' => (int) $rental['device_id'],
            'start_time' => $newStart->format(DATE_ATOM),
            'end_time' => $newEnd->format(DATE_ATOM),
            'rental_status' => 'Rented'
        ];
    }

    /**
     * STEP 7: UPDATE BOOKING TO COMPLETE
     * ==================================
     * Update booking: fulfillment_status='Complete', completed_at=activatedAt
     * WHERE booking_id = :booking_id AND fulfillment_status = 'Shipped'
     * RowCount harus 1.
     */
    $stmt = $pdo->prepare(
        "UPDATE booking
         SET fulfillment_status = 'Complete',
             completed_at = CAST(:completed_at AS TIMESTAMPTZ)
         WHERE booking_id = :booking_id
           AND fulfillment_status = 'Shipped'"
    );

    $stmt->execute([
        'completed_at' => $activatedAt,
        'booking_id' => $bookingId
    ]);

    if ($stmt->rowCount() !== 1) {
        throw new RuntimeException(
            'Gagal menyelesaikan pengiriman'
        );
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
            'payment_status' => 'Paid',
            'fulfillment_status' => 'Complete',
            'scheduled_at' => $booking['scheduled_at'],
            'completed_at' => $activatedAt,
            'items' => $activated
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

    error_log('Deliver Booking Error: ' . $e->getMessage());

    json_error(
        'SERVER_ERROR',
        'Gagal mengonfirmasi penerimaan perangkat',
        500
    );
}