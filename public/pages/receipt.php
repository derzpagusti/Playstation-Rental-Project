<?php
/**
 * Halaman Receipt/Struk Pembayaran - NovaPS
 *
 * Menampilkan struk pembayaran untuk booking yang sudah dibayar.
 * Hanya accessible untuk customer yang login dan pemilik booking.
 *
 * Fitur:
 * - Validasi booking code format (8 karakter alfanumerik uppercase)
 * - Cek ownership booking (hanya customer yang booking bisa akses)
 * - Logika akses struk berbeda untuk Cash vs QRIS:
 *   - Cash: struk tersedia saat status Pending atau Paid
 *   - QRIS: struk tersedia saat status AwaitingVerification atau Paid
 * - Tampilkan detail: booking code, tanggal, tipe booking, jadwal delivery,
 *   customer, payment method, item rental, subtotal, shipping, total
 * - Status badge dengan label informatif
 * - Action buttons: Back to Order, Print Receipt
 *
 * Alur:
 * 1. Bootstrap app (session, DB, helpers, auth middleware)
 * 2. Validasi parameter 'order' dari query string
 * 3. Ambil data booking via get_customer_booking() dengan ownership check
 * 4. Tentukan apakah struk boleh ditampilkan berdasarkan method & status
 * 5. Format data untuk display (tanggal, uang, status label)
 * 6. Render HTML struk dengan Tailwind CSS
 *
 * Keamanan:
 * - require_customer_page() memastikan hanya customer login
 * - Ownership check di get_customer_booking() (customer_id match)
 * - Validasi format booking code (regex ^[A-Z0-9]{8}$)
 * - Semua output di-escape via receiptEscape() (XSS prevention)
 * - Cache-Control: private, no-store (tidak cache di browser/proxy)
 * - X-Content-Type-Options: nosniff (mencegah MIME sniffing)
 * - Tidak expose data sensitif (password, dll)
 *
 * Database:
 * - Query via get_customer_booking() di app/functions/bookings.php
 * - Join: bookings -> customers, booking_items, devices, payments
 * - Filter: booking_code + customer_id (dari session)
 *
 * Dependensi:
 * - app/includes/bootstrap.php: Inisialisasi app, session, DB, CORS
 * - app/functions/bookings.php: get_customer_booking()
 * - app/partials/popup-assets.php: SweetAlert2 (tidak dipakai tapi loaded via bootstrap)
 * - assets/css/tailwind.css: Styling
 *
 * @package NovaPS\Pages
 * @version 1.0
 */

declare(strict_types=1);

// 1. Load bootstrap aplikasi (config, DB connection, session, helpers, auth middleware)
require_once __DIR__ . '/../../app/includes/bootstrap.php';

// 2. Load fungsi booking (get_customer_booking)
require_once __DIR__ . '/../../app/functions/bookings.php';

// 3. Middleware auth: hanya customer yang login bisa akses halaman ini
// Redirect ke /pages/login.php jika belum login atau role bukan customer
$auth = require_customer_page();

// 4. Security headers - mencegah caching data sensitif & MIME sniffing
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');

// 5. Ambil & validasi booking code dari query string
// Format: 8 karakter uppercase alphanumeric (contoh: A1B2C3D4)
$code = $_GET['order'] ?? '';
$code = is_string($code) ? strtoupper(trim($code)) : '';

// Validasi format ketat - prevent injection & invalid lookup
if (!preg_match('/^[A-Z0-9]{8}$/', $code)) {
    http_response_code(400);
    exit('Invalid booking code.');
}

// 6. Ambil data booking dari database dengan ownership check
// get_customer_booking() sudah include verifikasi customer_id match session
try {
    $booking = get_customer_booking(
        $pdo,
        (int) $auth['user_id'],  // customer_id dari session (sudah validated)
        $code
    );
} catch (Throwable $e) {
    error_log('Receipt error: ' . $e->getMessage());
    http_response_code(500);
    exit('Unable to load receipt.');
}

// 7. Handle booking tidak ditemukan (404) atau bukan milik user (403 via get_customer_booking)
if ($booking === null) {
    http_response_code(404);
    exit('Receipt not found.');
}

// 8. Tentukan eligibility struk berdasarkan payment method & status
// Cash: struk available saat Pending (menunggu bayar cash ke staff) atau Paid
// QRIS: struk available saat AwaitingVerification (upload bukti) atau Paid (verified)
$method = $booking['payment_method'];
$status = $booking['payment']['status'];

$allowed = (
    $method === 'Cash'
    && in_array($status, ['Pending', 'Paid'], true)
) || (
    $method === 'QRIS'
    && in_array($status, ['AwaitingVerification', 'Paid'], true)
);

// 9. Jika tidak eligible, return 403 Forbidden
if (!$allowed) {
    http_response_code(403);
    exit('Receipt is not available for this order.');
}

// 10. Helper function: Escape output untuk HTML (XSS prevention)
// ENT_QUOTES: escape single & double quotes
// ENT_SUBSTITUTE: replace invalid UTF-8 sequences dengan Unicode replacement char
function receiptEscape(mixed $value): string
{
    return htmlspecialchars(
        (string) $value,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

// 11. Helper function: Format uang Indonesia (Rp x.xxx)
// number_format: decimal=0, dec_point=',', thousands_sep='.'
function receiptMoney(float $value): string
{
    return 'Rp' . number_format($value, 0, ',', '.');
}

// 12. Format tanggal order ke timezone Asia/Jakarta (WIB)
$date = (new DateTimeImmutable($booking['created_at']))
    ->setTimezone(new DateTimeZone('Asia/Jakarta'))
    ->format('d M Y, H:i');

// 13. Cek apakah pre-order (scheduled_at != null)
$isPreOrder = $booking['scheduled_at'] !== null;

// 14. Format jadwal delivery
$scheduledDelivery = $isPreOrder
    ? (new DateTimeImmutable($booking['scheduled_at']))
        ->setTimezone(new DateTimeZone('Asia/Jakarta'))
        ->format('d M Y, H:i') . ' WIB'
    : 'As soon as possible';

// 15. Mapping status payment ke label display
$statusLabel = match ($status) {
    'Paid' => 'PAID',
    'AwaitingVerification' => 'WAITING VERIFICATION',
    default => 'PENDING CASH PAYMENT'
};

// 16. Mapping status payment ke note informatif untuk user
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
    <!-- Tailwind CSS via asset() helper untuk cache busting -->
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

    <!-- Booking Code -->
    <div class="receipt-row">
        <span>Booking Code</span>
        <strong><?= receiptEscape($code) ?></strong>
    </div>

    <!-- Order Date -->
    <div class="receipt-row">
        <span>Order Date</span>
        <span>
            <?= receiptEscape($date) ?> WIB
        </span>
    </div>

    <!-- Booking Type: Pre-order vs Rent Now -->
    <div class="receipt-row">
        <span>Booking Type</span>
        <span>
            <?= $isPreOrder ? 'Pre-order' : 'Rent Now' ?>
        </span>
    </div>

    <!-- Delivery Schedule -->
    <div class="receipt-row">
        <span>Delivery Schedule</span>
        <span>
            <?= receiptEscape($scheduledDelivery) ?>
        </span>
    </div>

    <!-- Customer Name -->
    <div class="receipt-row">
        <span>Customer</span>
        <span>
            <?= receiptEscape($booking['customer']['full_name']) ?>
        </span>
    </div>

    <!-- Payment Method -->
    <div class="receipt-row">
        <span>Payment Method</span>
        <strong><?= receiptEscape($method) ?></strong>
    </div>

    <div class="receipt-divider"></div>

    <!-- Rental Details - Loop melalui items -->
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

    <!-- Rental Subtotal -->
    <div class="receipt-row">
        <span>Rental Subtotal</span>
        <span>
            <?= receiptMoney(
                (float) $booking['rental_subtotal']
            ) ?>
        </span>
    </div>

    <!-- Shipping Cost -->
    <div class="receipt-row">
        <span>Shipping Cost</span>
        <span>
            <?= receiptMoney(
                (float) $booking['shipping_cost']
            ) ?>
        </span>
    </div>

    <!-- Estimated Distance (hanya jika ada data) -->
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

    <!-- TOTAL -->
    <div class="receipt-row text-lg font-bold">
        <span>TOTAL</span>
        <strong>
            <?= receiptMoney(
                (float) $booking['total_cost']
            ) ?>
        </strong>
    </div>

    <div class="receipt-divider"></div>

    <!-- Status Badge & Note -->
    <div class="rounded-lg bg-slate-50 p-3 text-center text-[13px]">
        <strong class="mb-1.25 block"><?= receiptEscape($statusLabel) ?></strong>
        <?= receiptEscape($statusNote) ?>
    </div>

    <!-- Footer Note -->
    <p class="my-3 text-center text-xs leading-[1.6] text-slate-500">
        Thank you for choosing NovaPS!
        <br>
        Keep this receipt for your rental records.
    </p>
</main>

<!-- Action Buttons (hidden saat print) -->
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