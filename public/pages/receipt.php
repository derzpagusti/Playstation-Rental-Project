<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/includes/bootstrap.php';
require_once __DIR__ . '/../../app/functions/bookings.php';

$auth = require_customer_page();

header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');

$code = $_GET['order'] ?? '';
$code = is_string($code) ? strtoupper(trim($code)) : '';

if (!preg_match('/^[A-Z0-9]{8}$/', $code)) {
    http_response_code(400);
    exit('Invalid booking code.');
}

try {
    $booking = get_customer_booking(
        $pdo,
        (int) $auth['user_id'],
        $code
    );
} catch (Throwable $e) {
    error_log('Receipt error: ' . $e->getMessage());
    http_response_code(500);
    exit('Unable to load receipt.');
}

if ($booking === null) {
    http_response_code(404);
    exit('Receipt not found.');
}

$method = $booking['payment_method'];
$status = $booking['payment']['status'];

// QRIS: struk setelah upload bukti berhasil.
// Cash: struk langsung setelah booking dibuat.
$allowed = (
    $method === 'Cash'
    && in_array($status, ['Pending', 'Paid'], true)
) || (
    $method === 'QRIS'
    && in_array($status, ['AwaitingVerification', 'Paid'], true)
);

if (!$allowed) {
    http_response_code(403);
    exit('Receipt is not available for this order.');
}

function receiptEscape(mixed $value): string
{
    return htmlspecialchars(
        (string) $value,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

function receiptMoney(float $value): string
{
    return 'Rp' . number_format($value, 0, ',', '.');
}

$date = (new DateTimeImmutable($booking['created_at']))
    ->setTimezone(new DateTimeZone('Asia/Jakarta'))
    ->format('d M Y, H:i');

$isPreOrder = $booking['scheduled_at'] !== null;

$scheduledDelivery = $isPreOrder
    ? (new DateTimeImmutable($booking['scheduled_at']))
        ->setTimezone(new DateTimeZone('Asia/Jakarta'))
        ->format('d M Y, H:i') . ' WIB'
    : 'As soon as possible';

$statusLabel = match ($status) {
    'Paid' => 'PAID',
    'AwaitingVerification' => 'WAITING VERIFICATION',
    default => 'PENDING CASH PAYMENT'
};

$statusNote = match ($status) {
    'Paid' => 'Payment has been verified by NovaPS.',
    'AwaitingVerification' =>
        'Payment proof received. Awaiting admin verification.',
    default =>
        'Please complete your Cash payment with NovaPS staff.'
};

?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="stylesheet" href="<?= asset('/assets/css/tailwind.css') ?>">
    <title>Receipt <?= receiptEscape($code) ?> - NovaPS</title>
</head>
<body class="receipt-page bg-slate-100 px-4 py-8
             font-[Arial,sans-serif] text-slate-900
             print:bg-white print:p-0">

<main class="receipt mx-auto max-w-107.5
             rounded-[14px] bg-white p-7.5
             shadow-[0_8px_28px_rgba(0,0,0,.07)]">
    <header class="text-center">
        <h1 class="m-0 text-3xl font-bold text-indigo-600">NovaPS</h1>
        <p class="my-1.25 text-xs text-slate-500">PLAYSTATION RENTAL</p>
        <p class="my-1.25 text-xs text-slate-500">ORDER RECEIPT</p>
    </header>

    <div class="receipt-divider"></div>

    <div class="receipt-row">
        <span>Booking Code</span>
        <strong><?= receiptEscape($code) ?></strong>
    </div>

    <div class="receipt-row">
        <span>Order Date</span>

        <span>
            <?= receiptEscape($date) ?> WIB
        </span>
    </div>

    <div class="receipt-row">
        <span>Booking Type</span>

        <span>
            <?= $isPreOrder ? 'Pre-order' : 'Rent Now' ?>
        </span>
    </div>

    <div class="receipt-row">
        <span>Delivery Schedule</span>

        <span>
            <?= receiptEscape($scheduledDelivery) ?>
        </span>
    </div>

    <div class="receipt-row">
        <span>Customer</span>
        <span>
            <?= receiptEscape($booking['customer']['full_name']) ?>
        </span>
    </div>

    <div class="receipt-row">
        <span>Payment Method</span>
        <strong><?= receiptEscape($method) ?></strong>
    </div>

    <div class="receipt-divider"></div>

    <strong>Rental Details</strong>

    <?php foreach ($booking['items'] as $item): ?>
        <div class="my-3.5 text-[13px]">
            <div class="receipt-row">
                <strong>
                    <?= receiptEscape($item['device_name']) ?>
                </strong>
                <strong>
                    <?= receiptMoney((float) $item['total_cost']) ?>
                </strong>
            </div>

            <div class="mt-1.25 text-slate-500">
                <?= (int) $item['duration_days'] ?> day(s)
                ×
                <?= receiptMoney((float) $item['price_per_day']) ?>
            </div>
        </div>
    <?php endforeach; ?>

    <div class="receipt-divider"></div>

    <div class="receipt-row">
        <span>Rental Subtotal</span>

        <span>
            <?= receiptMoney(
                (float) $booking['rental_subtotal']
            ) ?>
        </span>
    </div>

    <div class="receipt-row">
        <span>Shipping Cost</span>

        <span>
            <?= receiptMoney(
                (float) $booking['shipping_cost']
            ) ?>
        </span>
    </div>

    <?php if ($booking['delivery_distance_meters'] !== null): ?>

        <div class="receipt-row text-slate-500">

            <span>Est. Distance</span>

            <span>
                <?= number_format(
                    $booking['delivery_distance_meters'] / 1000,
                    2,
                    '.',
                    ''
                ) ?> km
            </span>

        </div>

    <?php endif; ?>

    <div class="receipt-divider"></div>

    <div class="receipt-row text-lg font-bold">

        <span>TOTAL</span>

        <strong>
            <?= receiptMoney(
                (float) $booking['total_cost']
            ) ?>
        </strong>

    </div>

    <div class="receipt-divider"></div>

    <div class="rounded-lg bg-slate-50 p-3 text-center text-[13px]">
        <strong class="mb-1.25 block"><?= receiptEscape($statusLabel) ?></strong>
        <?= receiptEscape($statusNote) ?>
    </div>

    <p class="my-3 text-center text-xs leading-[1.6] text-slate-500">
        Thank you for choosing NovaPS!
        <br>
        Keep this receipt for your rental records.
    </p>
</main>

<div class="mx-auto my-5 flex max-w-107.5 justify-center gap-3 print:hidden">
    <a class="receipt-action bg-white text-slate-700 hover:bg-slate-50"
        href="/pages/order-detail.php?order=<?= rawurlencode($code) ?>">
        Back to Order
    </a>
    <button class="receipt-action bg-indigo-600 text-white hover:bg-indigo-700"
        type="button"
        onclick="window.print()">
        Print Receipt
    </button>
</div>

</body>
</html>
