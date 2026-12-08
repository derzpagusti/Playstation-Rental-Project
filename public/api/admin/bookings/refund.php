<?php
declare(strict_types=1);

require_once __DIR__ . '/../../../../app/includes/bootstrap.php';

header('Cache-Control: private, no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('METHOD_NOT_ALLOWED', 'Gunakan method POST', 405);
}

$auth = require_login(['admin', 'owner']);
$input = read_json_body();

$bookingId = filter_var(
    $input['booking_id'] ?? null,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);

$action = $input['action'] ?? '';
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

$amount = null;
$receivedAt = null;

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
    $pdo->beginTransaction();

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

    $expectedStatus = match ($action) {
        'confirm_received', 'not_required' => 'UnderReview',
        'reopen' => 'NotRequired',
        'mark_refunded' => 'Pending'
    };

    if ($payment['refund_status'] !== $expectedStatus) {
        $pdo->rollBack();

        json_error(
            'INVALID_STATUS_TRANSITION',
            'Status refund sudah berubah. Muat ulang detail booking.',
            409
        );
    }

    $params = [
        'payment_id' => $payment['payment_id'],
        'old_status' => $expectedStatus,
        'note' => $note
    ];

    switch ($action) {

        case 'confirm_received':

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

            $sql = "UPDATE payment
                    SET refund_status = 'NotRequired',
                        refund_note = :note";

            $newStatus = 'NotRequired';
            break;

        case 'reopen':

            $sql = "UPDATE payment
                    SET refund_status = 'UnderReview',
                        refund_note = :note";

            $newStatus = 'UnderReview';
            break;

        case 'mark_refunded':

            $sql = "UPDATE payment
                    SET refund_status = 'Refunded',
                        refunded_at = NOW(),
                        refunded_by = :admin_id,
                        refund_note = :note";

            $params['admin_id'] = (int) $auth['user_id'];

            $newStatus = 'Refunded';
            break;
    }

    $sql .= " WHERE payment_id = :payment_id
                AND refund_status = :old_status";

    $update = $pdo->prepare($sql);
    $update->execute($params);

    if ($update->rowCount() !== 1) {
        throw new RuntimeException('Gagal memperbarui status refund');
    }

    $pdo->commit();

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
