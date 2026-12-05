<?php
declare(strict_types=1);

require_once __DIR__ . '/../../../../app/includes/bootstrap.php';

header('Cache-Control: private, no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('METHOD_NOT_ALLOWED', 'Gunakan metode POST', 405);
}

$auth = require_login(['admin', 'owner']);
$input = read_json_body();

$bookingId = filter_var(
    $input['booking_id'] ?? null,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);

if ($bookingId === false || $bookingId === null) {
    json_error('VALIDATION_ERROR', 'booking_id tidak valid', 422);
}

if (($input['shipping_confirmed'] ?? null) !== true) {
    json_error('CONFIRMATION_REQUIRED', 'Admin wajib mengonfirmasi pengiriman perangkat',422);
}

try {
    $pdo->beginTransaction();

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

        json_error('NOT_FOUND', 'Booking tidak ditemukan',404);
    }

    // 2. Hanya booking terkonfirmasi yang sudah dibayar.
    if ($booking['fulfillment_status'] !== 'Confirmed' || $booking['payment_status'] !== 'Paid') {
        $pdo->rollBack();

        json_error('INVALID_STATUS_TRANSITION', 'Hanya booking Confirmed dan Paid yang dapat dikirim',409);
    }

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

    // Untuk pre-order, estimasi mulai tidak lebih awal
    // dari jadwal yang dipilih customer.
    $estimatedStart = (
        $scheduledAt !== null &&
        $scheduledAt > $now
    ) ? $scheduledAt : $now;

    $priorityStart = $scheduledAt ?? $now;

    foreach ($rentals as $rental) {
        if ($rental['rental_status'] !== 'Booked') {
            $pdo->rollBack();

            json_error('INVALID_STATUS_TRANSITION', 'Seluruh rental harus berstatus Booked', 409);
        }

        $deviceId = (int) $rental['device_id'];

        $physicalConflict->execute([
            'device_id' => $deviceId,
            'booking_id' => $bookingId
        ]);

        if ($physicalConflict->fetchColumn()) {
            $pdo->rollBack();

            json_error('DEVICE_UNAVAILABLE', "Perangkat ID {$deviceId} masih digunakan atau dikirim", 409);
        }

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

    $pdo->commit();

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
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log(
        'Admin Booking Ship API Error: ' . $e->getMessage()
    );

    json_error('SERVER_ERROR', 'Pengiriman booking gagal diproses',500);
}
