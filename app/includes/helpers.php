<?php
/**
 * @file helpers.php
 * @description Dokumentasi inline untuk file helpers.php
 * 
 * Catatan: Kode asli dipertahankan 100%, hanya ditambahkan dokumentasi komentar inline.
 * @author NovaPS Team
 * @version 1.0.0
 */


function read_json_body(): array
{
    $raw = file_get_contents('php://input');
    $data = json_decode($raw, true);

    if (!is_array($data)) {
        json_error('BAD_REQUEST', 'Format request tidak valid. Body harus berupa JSON', 400);
    }

    return $data;
}

function normalize_phone(string $phone): string
{
    $cleaned = preg_replace('/\D+/', '', $phone);

    if (str_starts_with($cleaned, '62')) {
        $cleaned = '0' . substr($cleaned, 2);
    }

    return $cleaned;
}

function validate_scheduled_at(mixed $value): ?DateTimeImmutable
{
    //Null berarti Rent Now.
    if ($value === null) {
        return null;
    }

    if (!is_string($value)) {
        json_error('VALIDATION_ERROR', 'Jadwal rental harus berupa teks', 422);
    }

    $timezone = new DateTimeZone('Asia/Jakarta');

    $scheduledAt = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s', $value, $timezone);

    if ($scheduledAt === false || $scheduledAt->format('Y-m-d\TH:i:s') !== $value) {
        json_error('INVALID_SCHEDULE', 'Format jadwal harus YYYY-MM-DDTHH:MM:SS dalam WIB', 422);
    }

    $now = new DateTimeImmutable('now', $timezone);

    $minimumDate = $now->modify('tomorrow')->setTime(0, 0, 0);

    $maximumDate = $now->modify('+30 days')->setTime(23, 59, 59);

    if ($scheduledAt < $minimumDate || $scheduledAt > $maximumDate) {
        json_error('INVALID_SCHEDULE', 'Pre-order hanya dapat dilakukan mulai besok hingga 30 hari ke depan', 422);
    }

    $hour = (int) $scheduledAt->format('H');
    $minute = (int) $scheduledAt->format('i');
    $second = (int) $scheduledAt->format('s');

    if ($hour < 10 || $hour > 22 || ($hour === 22 && $minute !== 0) || !in_array($minute, [0, 30], true) || $second !== 0) {
        json_error('INVALID_DELIVERY_TIME', 'Pilih jadwal pengiriman antara pukul 10.00 dan 22.00 WIB dengan interval 30 menit', 422);
    }
    return $scheduledAt;
}

function lock_device(PDO $pdo, int $deviceId): array|false
{
    $query = $pdo->prepare(
        "SELECT device_id, price_per_day, status
         FROM device
         WHERE device_id = :device_id
         FOR UPDATE"
    );

    $query->execute([
        'device_id' => $deviceId
    ]);

    return $query->fetch();
}

function device_is_held(PDO $pdo, int $deviceId): bool
{
    $stmt = $pdo->prepare(
        "SELECT EXISTS (
            SELECT 1
            FROM v_rental
            WHERE device_id = :device_id
              AND (
                  rental_status = 'Overdue'
                  OR (
                      rental_status = 'Rented'
                      AND end_time < NOW()
                  )
              )
        )"
    );

    $stmt->execute([
        'device_id' => $deviceId
    ]);

    return (bool)$stmt->fetchColumn();
}

function slot_is_free(PDO $pdo, int $deviceId, string $startDb, string $endDb): bool {
    $stmt = $pdo->prepare(
        "SELECT NOT EXISTS (
            SELECT 1
            FROM v_rental r

            JOIN booking b
                ON b.booking_id = r.booking_id

            JOIN payment p
                ON p.booking_id = b.booking_id

            WHERE r.device_id = :device_id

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

                  -- Device currently being delivered.
                  (
                      b.fulfillment_status = 'Shipped'
                      AND p.payment_status = 'Paid'
                  )

                  OR

                  -- Confirmed pre-order with delayed delivery.
                  (
                      r.rental_status = 'Booked'
                      AND b.fulfillment_status = 'Confirmed'
                      AND p.payment_status = 'Paid'
                      AND b.scheduled_at IS NOT NULL
                      AND b.scheduled_at <
                          statement_timestamp()
                  )

                  OR

                  -- Device has not been returned.
                  r.rental_status = 'Overdue'

                  OR

                  (
                      r.rental_status = 'Rented'
                      AND r.end_time <
                          statement_timestamp()
                  )

                  OR

                  -- Normal rental interval overlap.
                  (
                      r.start_time <
                          CAST(:end_db AS TIMESTAMPTZ)

                      AND r.end_time >
                          CAST(:start_db AS TIMESTAMPTZ)
                  )
              )
        )"
    );

    $stmt->execute([
        'device_id' => $deviceId,
        'start_db' => $startDb,
        'end_db' => $endDb
    ]);

    return in_array(
        $stmt->fetchColumn(),
        [true, 1, '1', 't', 'true'],
        true
    );
}

function mark_overdue(PDO $pdo): void
{
    $pdo->exec(
        "UPDATE rental
         SET rental_status = 'Overdue',
             overdue_at = NOW()
         WHERE rental_status = 'Rented'
           AND (
               start_time + duration_hours * INTERVAL '1 hour') < NOW()"
    );
}

function build_timeline(array $row): array
{
    $timeline = [
        [
            'status' => 'Booked',
            'at' => $row['created_at']
        ]
    ];

    if ($row['rented_at'] !== null) {
        $timeline[] = [
            'status' => 'Rented',
            'at' => $row['rented_at']
        ];
    }

    if ($row['overdue_at'] !== null) {
        $timeline[] = [
            'status' => 'Overdue',
            'at' => $row['overdue_at']
        ];
    }

    if ($row['returned_at'] !== null) {
        $timeline[] = [
            'status' => 'Returned',
            'at' => $row['returned_at']
        ];
    }

    return $timeline;
}

function expire_unpaid_bookings(PDO $pdo): void
{
    $pdo->exec(
        "WITH expired AS (
            UPDATE payment
            SET payment_status = 'Expired',
                refund_status = CASE
                    WHEN payment_method = 'QRIS'
                        THEN 'UnderReview'
                    ELSE 'NotRequired'
                END
            WHERE payment_status = 'Pending'
              AND payment_expires_at IS NOT NULL
              AND payment_expires_at <= statement_timestamp()
            RETURNING booking_id
        ),
        cancelled_rentals AS (
            UPDATE rental
            SET rental_status = 'Cancelled'
            WHERE booking_id IN (
                SELECT booking_id FROM expired
            )
              AND rental_status = 'Booked'
            RETURNING booking_id
        )
        UPDATE booking
        SET fulfillment_status = 'Cancelled',
            cancel_reason = 'Payment time expired',
            cancelled_at = statement_timestamp()
        WHERE booking_id IN (
            SELECT booking_id FROM expired
        )
          AND fulfillment_status = 'Pending'"
    );
}

function calculate_late_fee(string $endTime, ?string $returnedAt = null, ?DateTimeImmutable $now = null): int 
{
    $deadline = new DateTimeImmutable($endTime);

    $actualTime = $returnedAt !== null
        ? new DateTimeImmutable($returnedAt)
        : ($now ?? new DateTimeImmutable('now'));

    $lateSeconds = max(
        0,
        $actualTime->getTimestamp() - $deadline->getTimestamp()
    );

    // Denda hanya berlaku untuk setiap jam penuh.
    $lateHours = intdiv($lateSeconds, 3600);

    return $lateHours * 10000;
}

function customer_order_block_reason(PDO $pdo, int $customerId): ?string 
{
    $stmt = $pdo->prepare(
        "SELECT
            EXISTS (
                SELECT 1
                FROM v_rental r
                JOIN booking b ON b.booking_id = r.booking_id
                WHERE b.customer_id = :customer_overdue
                  AND (
                      r.rental_status = 'Overdue'
                      OR (
                          r.rental_status = 'Rented'
                          AND r.end_time < statement_timestamp()
                      )
                  )
            ) AS has_overdue,
            EXISTS (
                SELECT 1
                FROM v_rental r
                JOIN booking b ON b.booking_id = r.booking_id
                WHERE b.customer_id = :customer_unpaid
                  AND r.rental_status = 'Returned'
                  AND r.returned_at IS NOT NULL
                  AND r.returned_at >= r.end_time + INTERVAL '1 hour'
                  AND r.late_fee_paid_at IS NULL
            ) AS has_unpaid_fee"
    );

    $stmt->execute([
        'customer_overdue' => $customerId,
        'customer_unpaid' => $customerId
    ]);

    $result = $stmt->fetch(PDO::FETCH_ASSOC);

    $isTrue = static fn($value): bool => in_array(
        $value,
        [true, 1, '1', 't', 'true'],
        true
    );

    if ($isTrue($result['has_overdue'] ?? false)) {
        return 'overdue';
    }

    if ($isTrue($result['has_unpaid_fee'] ?? false)) {
        return 'unpaid_late_fee';
    }

    return null;
}

function customer_has_overdue_rental(PDO $pdo, int $customerId): bool 
{
    return customer_order_block_reason(
        $pdo,
        $customerId
    ) !== null;
}

function admin_whatsapp_number(): ?string
{
    $number = trim(
        (string) env('ADMIN_WHATSAPP_NUMBER', '')
    );

    $number = preg_replace('/\D+/', '', $number);

    if (str_starts_with($number, '08')) {
        $number = '62' . substr($number, 1);
    }

    if (!preg_match('/^628[0-9]{8,12}$/D', $number)) {
        return null;
    }

    return $number;
}

function admin_whatsapp_url(string $message = ''): ?string
{
    $number = admin_whatsapp_number();

    if ($number === null) {
        return null;
    }

    $url = 'https://wa.me/' . $number;

    if ($message !== '') {
        $url .= '?text=' . rawurlencode($message);
    }

    return $url;
}

