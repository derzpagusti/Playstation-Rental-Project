<?php

require __DIR__ . '/../../../../app/includes/bootstrap.php';
require_once __DIR__ . '/../../../../app/includes/storage.php';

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
    json_error(
        'VALIDATION_ERROR',
        'booking_id harus bilangan bulat minimal 1',
        422
    );
}

// Admin wajib menyatakan bahwa kedua pemeriksaan telah dilakukan.
if (
    ($input['identity_confirmed'] ?? null) !== true ||
    ($input['payment_confirmed'] ?? null) !== true
) {
    json_error(
        'VERIFICATION_REQUIRED',
        'Admin wajib mengonfirmasi identitas dan pembayaran',
        422
    );
}

try {
    $pdo->beginTransaction();

    // 1. Kunci booking dan cari customer.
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

    // 2. Kunci identitas customer agar tidak berubah
    // selama proses persetujuan.
    $stmt = $pdo->prepare(
        "SELECT user_id, identity_doc_type,
                identity_doc_url, identity_doc_verified
         FROM users
         WHERE user_id = :customer_id
           AND role = 'customer'
         FOR UPDATE"
    );
    $stmt->execute([
        'customer_id' => $booking['customer_id']
    ]);
    $customer = $stmt->fetch();

    if (
        !$customer ||
        empty($customer['identity_doc_type']) ||
        empty($customer['identity_doc_url'])
    ) {
        $pdo->rollBack();
        json_error(
            'IDENTITY_REQUIRED',
            'Dokumen identitas customer belum tersedia',
            409
        );
    }

    // Pastikan lokasi file identitas aman dan file tersedia.
    $identityPath = (string) $customer['identity_doc_url'];

    $expectedIdentity =
        '~^customers/' . (int) $booking['customer_id'] .
        '/[a-f0-9]{32}\.(jpg|png)$~D';

    if (!preg_match($expectedIdentity, $identityPath)) {
        $pdo->rollBack();

        json_error('IDENTITY_UNAVAILABLE', 'Lokasi dokumen identitas tidak valid', 409);
    }

    storage_download(
        storage_identity_bucket(),
        $identityPath
    );

    // 3. Kunci data pembayaran dari tabel payment.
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

        storage_download(
            storage_payment_bucket(),
            $proofPath
        );
        
    } elseif ($method === 'Cash') {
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

    // 5. Setujui identitas customer.
    $stmt = $pdo->prepare(
        "UPDATE users
         SET identity_doc_verified = TRUE
         WHERE user_id = :customer_id
           AND role = 'customer'"
    );
    $stmt->execute([
        'customer_id' => $booking['customer_id']
    ]);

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

    $pdo->commit();

    json_response([
        'success' => true,
        'data' => [
            'booking_id' => (int) $booking['booking_id'],
            'booking_code' => $booking['booking_code'],
            'identity_doc_verified' => true,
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
