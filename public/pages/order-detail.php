<?php
/**
 * Halaman Detail Order / Booking - NovaPS
 *
 * Menampilkan detail lengkap booking termasuk timeline status, informasi rental,
 * detail pembayaran (QRIS/bukti transfer), refund, dan informasi device.
 *
 * Fitur:
 * - Validasi booking code format (8 karakter alfanumerik uppercase)
 * - Ownership check (hanya customer pemilik booking)
 * - Timeline status visual (Order Placed → Confirmed → Payment → Delivered → Active → Returned)
 * - Informasi rental: device, durasi, alamat, total biaya, late fee
 * - Payment section: QRIS image, bukti pembayaran, status verifikasi
 * - Refund section: status refund, alasan, bukti refund
 * - Device info: foto, spesifikasi, kondisi
 * - Action buttons: Cancel (jika eligible), Extend (jika rental active)
 *
 * Alur:
 * 1. Bootstrap app (session, DB, helpers, auth middleware)
 * 2. Validasi parameter 'order' dari query string
 * 3. Ambil data booking via get_customer_booking() dengan ownership check
 * 4. Tentukan current status & progress untuk timeline
 * 5. Format semua data untuk display
 * 6. Render HTML dengan Tailwind CSS + inline SVG icons
 *
 * Keamanan:
 * - require_customer_page() memastikan hanya customer login
 * - Ownership check di get_customer_booking() (customer_id match session)
 * - Validasi format booking code (regex ^[A-Z0-9]{8}$)
 * - Semua output di-escape via e() (XSS prevention)
 * - Cache-Control: private, no-store
 * - X-Content-Type-Options: nosniff
 * - Referrer-Policy: no-referrer untuk gambar bukti pembayaran
 * - Tidak expose data sensitif
 *
 * Database:
 * - Query via get_customer_booking() di app/functions/bookings.php
 * - Join kompleks: bookings -> customers, booking_items, devices, categories,
 *   payments, rentals, delivery_addresses, refunds
 * - Filter: booking_code + customer_id (dari session)
 *
 * Dependensi:
 * - app/includes/bootstrap.php: Inisialisasi app, session, DB, CORS
 * - app/functions/bookings.php: get_customer_booking()
 * - app/partials/navbar.php: Customer navbar
 * - app/partials/back-button.php: Tombol back
 * - app/partials/popup-assets.php: SweetAlert2
 * - assets/js/order-detail.js: Interaktivitas (modal cancel, extend, image zoom)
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
    error_log('Order Detail Error: ' . $e->getMessage());
    http_response_code(500);
    exit('Unable to load order details.');
}

// 7. Handle booking tidak ditemukan (404) atau bukan milik user (403 via get_customer_booking)
if ($booking === null) {
    http_response_code(404);
    exit('Order not found.');
}

// 8. Helper function: Escape output untuk HTML (XSS prevention)
// ENT_QUOTES: escape single & double quotes
function e(mixed $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

// 9. Helper function: Format uang Indonesia (Rp x.xxx)
// number_format: decimal=0, dec_point=',', thousands_sep='.'
function money(float $value): string
{
    return 'Rp' . number_format($value, 0, ',', '.');
}

// 10. Helper function: Format tanggal ke WIB (Asia/Jakarta)
// Return format: 'd M Y, H:i' (contoh: 15 Dec 2024, 14:30)
function date_wib(?string $value): string
{
    if (!$value) return '—';
    return (new DateTimeImmutable($value))
        ->setTimezone(new DateTimeZone('Asia/Jakarta'))
        ->format('d M Y, H:i');
}

// 11. Helper function: Format tanggal singkat (untuk timeline)
// Return format: 'd M Y' (contoh: 15 Dec 2024)
function date_short(?string $value): string
{
    if (!$value) return '—';
    return (new DateTimeImmutable($value))
        ->setTimezone(new DateTimeZone('Asia/Jakarta'))
        ->format('d M Y');
}

// 12. Helper function: Format timestamp ke ISO 8601 (untuk data attributes JS)
// DATE_ATOM = ISO 8601 format (contoh: 2024-12-15T14:30:00+07:00)
function iso(?string $value): string
{
    if (!$value) return '';
    return (new DateTimeImmutable($value))
        ->setTimezone(new DateTimeZone('Asia/Jakarta'))
        ->format(DATE_ATOM);
}

// 13. Extract data yang sering digunakan dari array booking untuk kemudahan akses
$payment = $booking['payment'] ?? [];
$rental = $booking['rental'] ?? null;
$items = $booking['items'] ?? [];
$customer = $booking['customer'] ?? [];
$refund = $booking['refund'] ?? null;
$delivery = $booking['delivery'] ?? null;

// 14. Tentukan status booking & rental untuk timeline & logic
// bookingStatus: Pending, Confirmed, Cancelled, Completed
// paymentStatus: Pending, Paid, AwaitingVerification, Failed, Refunded
// rentalStatus: Rented, Returned, Overdue, null
$bookingStatus = $booking['status'] ?? 'Pending';
$paymentStatus = $payment['status'] ?? 'Pending';
$rentalStatus = $rental['rental_status'] ?? null;

// 15. Timeline steps definition (urutan proses bisnis)
// Setiap step punya: label, time (timestamp), completed (boolean)
$timelineSteps = [
    'ordered' => [
        'label' => 'Order Placed',
        'time' => $booking['created_at'],
        'completed' => true,  // Selalu true karena order sudah dibuat
    ],
    'confirmed' => [
        'label' => 'Order Confirmed',
        'time' => $booking['confirmed_at'] ?? null,
        'completed' => $bookingStatus !== 'Pending',  // Completed jika bukan Pending
    ],
    'payment' => [
        'label' => 'Payment',
        'time' => $payment['paid_at'] ?? $payment['proof_uploaded_at'] ?? null,
        'completed' => in_array($paymentStatus, ['Paid', 'AwaitingVerification'], true),
    ],
    'delivered' => [
        'label' => 'Delivered',
        'time' => $rental['delivered_at'] ?? null,
        'completed' => $rental && in_array($rentalStatus, ['Rented', 'Returned', 'Overdue'], true),
    ],
    'active' => [
        'label' => 'Rental Active',
        'time' => $rental['started_at'] ?? null,
        'completed' => $rental && $rentalStatus === 'Rented',
    ],
    'returned' => [
        'label' => 'Returned',
        'time' => $rental['returned_at'] ?? null,
        'completed' => $rental && $rentalStatus === 'Returned',
    ],
];

// 16. Cek eligibility untuk aksi: Cancel & Extend
// Cancel: hanya jika booking Pending/Confirmed DAN payment belum Paid/AwaitingVerification
$canCancel = in_array($bookingStatus, ['Pending', 'Confirmed'], true)
    && $paymentStatus !== 'Paid'
    && $paymentStatus !== 'AwaitingVerification';

// Extend: hanya jika rental active DAN durasi < 7 hari (max extension)
$canExtend = $rental
    && $rentalStatus === 'Rented'
    && (int) $rental['duration_days'] < 7;

// 17. Set variabel untuk partial navbar
$currentPage = 'order-status';
$showOrderButton = true;
?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>Order <?= e($code) ?> - NovaPS</title>
    <link rel="icon" type="image/svg+xml" href="/assets/img/favicon.svg">

    <!-- Preconnect Google Fonts untuk performa -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&family=Poppins:wght@600;700&display=swap" rel="stylesheet">

    <!-- Tailwind CSS via asset() helper untuk cache busting -->
    <link rel="stylesheet" href="<?= asset('/assets/css/tailwind.css') ?>">

    <!-- Session JS (cek login status, dll) -->
    <script src="/assets/js/shared/session.js" data-require-login="/pages/login.php"></script>

    <!-- SweetAlert2 Assets -->
    <?php require __DIR__ . '/../../app/partials/popup-assets.php'; ?>

    <!-- Navbar JS -->
    <script src="<?= asset('/assets/js/shared/navbar.js') ?>" defer></script>

    <!-- Order Detail JS (modal cancel, extend, image zoom, dll) -->
    <script src="<?= asset('/assets/js/order-detail.js') ?>" defer></script>
</head>

<body class="min-h-screen bg-slate-50 text-slate-800" data-logout-redirect="/index.php">

<!-- Customer Navbar -->
<?php require __DIR__ . '/../../app/partials/navbar.php'; ?>

<main class="wrap py-8">

    <!-- Back Button -->
    <?php
    $backUrl = '/pages/order-status.php';
    $backText = 'Back to Orders';
    require __DIR__ . '/../../app/partials/back-button.php';
    ?>

    <div class="mt-6 max-w-3xl mx-auto">

        <!-- Page Header -->
        <div class="flex items-start justify-between gap-4 mb-6">
            <div>
                <h1 class="font-display text-2xl sm:text-3xl font-bold text-slate-900">Order Detail</h1>
                <p class="mt-1 text-slate-500">Booking Code: <strong class="text-slate-900 font-mono"><?= e($code) ?></strong></p>
            </div>
            <!-- Status Badge - Warna berdasarkan bookingStatus -->
            <span class="flex-shrink-0 px-3 py-1.5 rounded-full text-sm font-semibold
                <?= match ($bookingStatus) {
                    'Pending' => 'bg-amber-100 text-amber-800',
                    'Confirmed' => 'bg-blue-100 text-blue-800',
                    'Cancelled' => 'bg-red-100 text-red-800',
                    'Completed' => 'bg-green-100 text-green-800',
                    default => 'bg-slate-100 text-slate-800',
                } ?>">
                <?= e($bookingStatus) ?>
            </span>
        </div>

        <!-- Timeline Status -->
        <section class="bg-white rounded-2xl border border-slate-200 p-6 mb-6" aria-labelledby="timeline-heading">
            <h2 id="timeline-heading" class="text-lg font-semibold text-slate-900 mb-5">Order Timeline</h2>

            <div class="relative">
                <!-- Vertical line (garis penghubung timeline) -->
                <div class="absolute left-3 top-0 bottom-0 w-0.5 bg-slate-200" aria-hidden="true"></div>

                <?php foreach ($timelineSteps as $key => $step): ?>
                    <?php
                    $isCompleted = $step['completed'];
                    // Current step: payment, delivered, atau active yang belum completed
                    $isCurrent = !$isCompleted && ($key === 'payment' || $key === 'delivered' || $key === 'active');
                    // Warna dot: green (completed), amber (current), gray (pending)
                    $dotColor = $isCompleted ? '#16a34a' : ($isCurrent ? '#d97706' : '#d1d5db');
                    // Warna line: green jika completed, gray jika belum
                    $lineColor = $isCompleted ? '#16a34a' : '#d1d5db';
                    ?>
                    <div class="relative pl-10 pb-8 last:pb-0">
                        <!-- Timeline Dot -->
                        <div class="absolute left-0 top-1 flex h-6 w-6 items-center justify-center" style="z-index: 1;">
                            <div class="h-3 w-3 rounded-full border-2 border-white"
                                 style="background-color: <?= $dotColor ?>; border-color: <?= $dotColor ?>;"
                                 aria-hidden="true"></div>
                        </div>
                        <!-- Connecting Line (styled via inline style) -->
                        <div class="absolute left-2.5 top-7 bottom-0 w-0.5" style="background-color: <?= $lineColor ?>;" aria-hidden="true"></div>

                        <!-- Step Content -->
                        <div>
                            <p class="font-medium text-slate-900"><?= e($step['label']) ?></p>
                            <p class="text-sm text-slate-500 mt-0.5">
                                <?= $step['time'] ? date_wib($step['time']) : ($isCurrent ? 'In progress...' : '—') ?>
                            </p>
                            <!-- Special note untuk payment awaiting verification -->
                            <?php if ($isCurrent && $key === 'payment' && $paymentStatus === 'AwaitingVerification'): ?>
                                <p class="text-sm text-amber-600 mt-1">Waiting for admin verification</p>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>

        <!-- Informasi Customer & Booking -->
        <section class="bg-white rounded-2xl border border-slate-200 p-6 mb-6" aria-labelledby="booking-info-heading">
            <h2 id="booking-info-heading" class="text-lg font-semibold text-slate-900 mb-5">Booking Information</h2>

            <dl class="grid grid-cols-1 sm:grid-cols-2 gap-x-6 gap-y-4 text-slate-700">
                <div>
                    <dt class="text-sm font-medium text-slate-500">Customer</dt>
                    <dd class="mt-1 font-medium text-slate-900"><?= e($customer['full_name'] ?? '—') ?></dd>
                </div>
                <div>
                    <dt class="text-sm font-medium text-slate-500">Email</dt>
                    <dd class="mt-1 font-medium text-slate-900"><?= e($customer['email'] ?? '—') ?></dd>
                </div>
                <div>
                    <dt class="text-sm font-medium text-slate-500">Phone</dt>
                    <dd class="mt-1 font-medium text-slate-900"><?= e($customer['phone'] ?? '—') ?></dd>
                </div>
                <div>
                    <dt class="text-sm font-medium text-slate-500">Order Date</dt>
                    <dd class="mt-1 font-medium text-slate-900"><?= date_wib($booking['created_at'] ?? null) ?> WIB</dd>
                </div>
                <div>
                    <dt class="text-sm font-medium text-slate-500">Booking Type</dt>
                    <dd class="mt-1 font-medium text-slate-900"><?= $booking['scheduled_at'] ? 'Pre-order' : 'Rent Now' ?></dd>
                </div>
                <div>
                    <dt class="text-sm font-medium text-slate-500">Delivery Schedule</dt>
                    <dd class="mt-1 font-medium text-slate-900">
                        <?= $booking['scheduled_at']
                            ? date_wib($booking['scheduled_at']) . ' WIB'
                            : 'As soon as possible' ?>
                    </dd>
                </div>
                <div>
                    <dt class="text-sm font-medium text-slate-500">Payment Method</dt>
                    <dd class="mt-1 font-medium text-slate-900"><?= e($payment['method'] ?? '—') ?></dd>
                </div>
                <div>
                    <dt class="text-sm font-medium text-slate-500">Payment Status</dt>
                    <dd class="mt-1 font-medium
                        <?= match ($paymentStatus) {
                            'Paid' => 'text-green-700',
                            'AwaitingVerification' => 'text-amber-700',
                            'Failed' => 'text-red-700',
                            'Refunded' => 'text-blue-700',
                            default => 'text-slate-700',
                        } ?>">
                        <?= e($paymentStatus) ?>
                    </dd>
                </div>
            </dl>
        </section>

        <!-- Rental Items -->
        <section class="bg-white rounded-2xl border border-slate-200 p-6 mb-6" aria-labelledby="items-heading">
            <h2 id="items-heading" class="text-lg font-semibold text-slate-900 mb-5">Rental Items</h2>

            <?php foreach ($items as $index => $item): ?>
                <div class="flex flex-col sm:flex-row sm:items-center gap-4 p-4 rounded-lg border border-slate-100 mb-4 last:mb-0">
                    <!-- Device Image -->
                    <div class="flex-shrink-0 w-24 h-24 rounded-lg overflow-hidden bg-slate-100">
                        <?php if (!empty($item['image'])): ?>
                            <img src="<?= e($item['image']) ?>" alt="<?= e($item['device_name']) ?>" class="w-full h-full object-cover" loading="lazy">
                        <?php else: ?>
                            <div class="w-full h-full flex items-center justify-center text-slate-400">No Image</div>
                        <?php endif; ?>
                    </div>

                    <!-- Device Info -->
                    <div class="flex-1 min-w-0">
                        <p class="font-semibold text-slate-900 truncate"><?= e($item['device_name']) ?></p>
                        <p class="text-sm text-slate-500"><?= e($item['category']) ?> · <?= (int) $item['duration_days'] ?> day(s)</p>
                        <p class="text-sm text-slate-500">Rp<?= number_format((float) $item['price_per_day'], 0, ',', '.') ?> / day</p>
                    </div>

                    <!-- Subtotal -->
                    <div class="text-right sm:w-32">
                        <p class="font-bold text-slate-900"><?= money((float) $item['total_cost']) ?></p>
                    </div>
                </div>
            <?php endforeach; ?>
        </section>

        <!-- Cost Breakdown -->
        <section class="bg-white rounded-2xl border border-slate-200 p-6 mb-6" aria-labelledby="cost-heading">
            <h2 id="cost-heading" class="text-lg font-semibold text-slate-900 mb-5">Cost Breakdown</h2>

            <dl class="space-y-3 text-slate-700">
                <div class="flex justify-between">
                    <dt>Rental Subtotal</dt>
                    <dd class="font-medium"><?= money((float) $booking['rental_subtotal']) ?></dd>
                </div>
                <div class="flex justify-between">
                    <dt>Shipping Cost</dt>
                    <dd class="font-medium"><?= money((float) $booking['shipping_cost']) ?></dd>
                </div>
                <?php if (isset($booking['delivery_distance_meters']) && $booking['delivery_distance_meters'] !== null): ?>
                    <div class="flex justify-between text-slate-500 text-sm">
                        <dt>Est. Distance</dt>
                        <dd><?= number_format($booking['delivery_distance_meters'] / 1000, 2, '.', '') ?> km</dd>
                    </div>
                <?php endif; ?>
                <div class="flex justify-between border-t border-slate-200 pt-3 text-lg font-bold">
                    <dt>TOTAL</dt>
                    <dd><?= money((float) $booking['total_cost']) ?></dd>
                </div>
            </dl>
        </section>

        <!-- Payment Section (QRIS) -->
        <?php if ($payment['method'] === 'QRIS'): ?>
        <section class="bg-white rounded-2xl border border-slate-200 p-6 mb-6" aria-labelledby="payment-heading">
            <h2 id="payment-heading" class="text-lg font-semibold text-slate-900 mb-5">Payment (QRIS)</h2>

            <?php if ($paymentStatus === 'AwaitingVerification'): ?>
                <!-- Menunggu Verifikasi -->
                <div class="bg-amber-50 border border-amber-200 rounded-lg p-5">
                    <div class="flex items-start gap-3">
                        <svg class="flex-shrink-0 w-5 h-5 text-amber-600 mt-0.5" fill="currentColor" viewBox="0 0 20 20" aria-hidden="true">
                            <path fill-rule="evenodd" d="M8.257 3.099c.765-1.36 2.722-1.36 3.486 0l5.58 9.92c.75 1.334-.213 2.98-1.742 2.98H4.42c-1.53 0-2.493-1.646-1.743-2.98l5.58-9.92zM11 13a1 1 0 11-2 0 1 1 0 012 0zm-1-8a1 1 0 00-1 1v3a1 1 0 002 0V6a1 1 0 00-1-1z" clip-rule="evenodd"/>
                        </svg>
                        <div>
                            <p class="font-medium text-amber-800">Payment Proof Submitted</p>
                            <p class="text-sm text-amber-700 mt-1">Your payment proof is awaiting admin verification. This usually takes a few minutes to a few hours.</p>
                            <p class="text-sm text-amber-700 mt-2">Uploaded: <?= date_wib($payment['proof_uploaded_at'] ?? null) ?> WIB</p>
                        </div>
                    </div>
                </div>

                <!-- Preview Bukti Pembayaran -->
                <?php if (!empty($payment['proof_url'])): ?>
                    <div class="mt-5">
                        <p class="text-sm font-medium text-slate-700 mb-2">Your Payment Proof</p>
                        <div class="relative aspect-square max-w-xs rounded-lg overflow-hidden border border-slate-200">
                            <img src="<?= e($payment['proof_url']) ?>"
                                 alt="Payment proof"
                                 class="w-full h-full object-cover"
                                 loading="lazy"
                                 referrerpolicy="no-referrer">
                        </div>
                    </div>
                <?php endif; ?>

            <?php elseif ($paymentStatus === 'Paid'): ?>
                <!-- Verified / Paid -->
                <div class="bg-green-50 border border-green-200 rounded-lg p-5">
                    <div class="flex items-start gap-3">
                        <svg class="flex-shrink-0 w-5 h-5 text-green-600 mt-0.5" fill="currentColor" viewBox="0 0 20 20" aria-hidden="true">
                            <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/>
                        </svg>
                        <div>
                            <p class="font-medium text-green-800">Payment Verified</p>
                            <p class="text-sm text-green-700 mt-1">Your payment has been verified by NovaPS. Rental will be scheduled for delivery.</p>
                            <p class="text-sm text-green-700 mt-2">Verified: <?= date_wib($payment['paid_at'] ?? null) ?> WIB</p>
                        </div>
                    </div>
                </div>

                <!-- QRIS Image (untuk referensi) -->
                <div class="mt-5">
                    <p class="text-sm font-medium text-slate-700 mb-2">QRIS Code (Reference)</p>
                    <div class="relative aspect-square max-w-xs rounded-lg overflow-hidden border border-slate-200 bg-white p-2">
                        <img src="/assets/img/qris.png" alt="NovaPS QRIS" class="w-full h-full object-contain" loading="lazy">
                    </div>
                </div>

            <?php else: ?>
                <!-- Pending Payment - Tampilkan QRIS untuk dibayar -->
                <div class="space-y-5">
                    <p class="text-slate-600">Scan the QRIS code below to complete your payment. You have 5 minutes to upload the proof.</p>

                    <!-- QRIS Image -->
                    <div class="relative aspect-square max-w-xs rounded-lg overflow-hidden border border-slate-200 bg-white p-2 mx-auto">
                        <img src="/assets/img/qris.png" alt="NovaPS QRIS Payment" class="w-full h-full object-contain" loading="lazy">
                    </div>

                    <p class="text-center text-sm text-slate-500">NovaPS QRIS - Scan to Pay</p>

                    <!-- Upload Proof Form (via JS modal) -->
                    <button type="button" id="upload-proof-btn" class="btn btn-indigo w-full sm:w-auto mx-auto block py-3"
                            data-booking-code="<?= e($code) ?>"
                            data-amount="<?= (float) $booking['total_cost'] ?>">
                        Upload Payment Proof
                    </button>

                    <p class="text-center text-xs text-slate-500">After payment, upload the screenshot here for verification.</p>
                </div>
            <?php endif; ?>
        </section>
        <?php endif; ?>

        <!-- Cash Payment Section -->
        <?php if ($payment['method'] === 'Cash'): ?>
        <section class="bg-white rounded-2xl border border-slate-200 p-6 mb-6" aria-labelledby="cash-heading">
            <h2 id="cash-heading" class="text-lg font-semibold text-slate-900 mb-5">Cash Payment</h2>

            <?php if ($paymentStatus === 'Paid'): ?>
                <div class="bg-green-50 border border-green-200 rounded-lg p-5">
                    <div class="flex items-start gap-3">
                        <svg class="flex-shrink-0 w-5 h-5 text-green-600 mt-0.5" fill="currentColor" viewBox="0 0 20 20" aria-hidden="true">
                            <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/>
                        </svg>
                        <div>
                            <p class="font-medium text-green-800">Payment Completed</p>
                            <p class="text-sm text-green-700 mt-1">Cash payment received by NovaPS staff.</p>
                            <p class="text-sm text-green-700 mt-2">Confirmed: <?= date_wib($payment['paid_at'] ?? null) ?> WIB</p>
                        </div>
                    </div>
                </div>
            <?php else: ?>
                <div class="bg-blue-50 border border-blue-200 rounded-lg p-5">
                    <div class="flex items-start gap-3">
                        <svg class="flex-shrink-0 w-5 h-5 text-blue-600 mt-0.5" fill="currentColor" viewBox="0 0 20 20" aria-hidden="true">
                            <path fill-rule="evenodd" d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-7-4a1 1 0 11-2 0 1 1 0 012 0zM9 9a1 1 0 000 2v3a1 1 0 001 1h1a1 1 0 100-2v-3a1 1 0 00-1-1H9z" clip-rule="evenodd"/>
                        </svg>
                        <div>
                            <p class="font-medium text-blue-800">Pay on Delivery</p>
                            <p class="text-sm text-blue-700 mt-1">Please prepare cash payment for NovaPS staff upon delivery.</p>
                            <p class="text-sm text-blue-700 mt-2">Total: <strong><?= money((float) $booking['total_cost']) ?></strong></p>
                        </div>
                    </div>
                </div>
            <?php endif; ?>
        </section>
        <?php endif; ?>

        <!-- Delivery Information -->
        <?php if ($delivery): ?>
        <section class="bg-white rounded-2xl border border-slate-200 p-6 mb-6" aria-labelledby="delivery-heading">
            <h2 id="delivery-heading" class="text-lg font-semibold text-slate-900 mb-5">Delivery Information</h2>

            <dl class="space-y-3 text-slate-700">
                <div>
                    <dt class="text-sm font-medium text-slate-500">Address</dt>
                    <dd class="mt-1"><?= e($delivery['address']) ?></dd>
                </div>
                <?php if (!empty($delivery['notes'])): ?>
                    <div>
                        <dt class="text-sm font-medium text-slate-500">Notes</dt>
                        <dd class="mt-1"><?= e($delivery['notes']) ?></dd>
                    </div>
                <?php endif; ?>
                <div>
                    <dt class="text-sm font-medium text-slate-500">Status</dt>
                    <dd class="mt-1">
                        <span class="px-2 py-0.5 rounded text-xs font-medium
                            <?= match ($delivery['status'] ?? '') {
                                'Pending' => 'bg-amber-100 text-amber-800',
                                'OnTheWay' => 'bg-blue-100 text-blue-800',
                                'Delivered' => 'bg-green-100 text-green-800',
                                'Failed' => 'bg-red-100 text-red-800',
                                default => 'bg-slate-100 text-slate-800',
                            } ?>">
                            <?= e($delivery['status'] ?? '—') ?>
                        </span>
                    </dd>
                </div>
                <?php if (!empty($delivery['delivered_at'])): ?>
                    <div>
                        <dt class="text-sm font-medium text-slate-500">Delivered At</dt>
                        <dd class="mt-1"><?= date_wib($delivery['delivered_at']) ?> WIB</dd>
                    </div>
                <?php endif; ?>
            </dl>
        </section>
        <?php endif; ?>

        <!-- Rental Information (jika sudah delivered/active) -->
        <?php if ($rental): ?>
        <section class="bg-white rounded-2xl border border-slate-200 p-6 mb-6" aria-labelledby="rental-heading">
            <h2 id="rental-heading" class="text-lg font-semibold text-slate-900 mb-5">Rental Information</h2>

            <dl class="grid grid-cols-1 sm:grid-cols-2 gap-x-6 gap-y-4 text-slate-700">
                <div>
                    <dt class="text-sm font-medium text-slate-500">Rental Status</dt>
                    <dd class="mt-1">
                        <span class="px-2 py-0.5 rounded text-xs font-medium
                            <?= match ($rentalStatus) {
                                'Rented' => 'bg-green-100 text-green-800',
                                'Returned' => 'bg-blue-100 text-blue-800',
                                'Overdue' => 'bg-red-100 text-red-800',
                                default => 'bg-slate-100 text-slate-800',
                            } ?>">
                            <?= e($rentalStatus ?? '—') ?>
                        </span>
                    </dd>
                </div>
                <div>
                    <dt class="text-sm font-medium text-slate-500">Duration</dt>
                    <dd class="mt-1 font-medium"><?= (int) $rental['duration_days'] ?> day(s)</dd>
                </div>
                <?php if (!empty($rental['started_at'])): ?>
                    <div>
                        <dt class="text-sm font-medium text-slate-500">Started</dt>
                        <dd class="mt-1"><?= date_wib($rental['started_at']) ?> WIB</dd>
                    </div>
                <?php endif; ?>
                <?php if (!empty($rental['end_time'])): ?>
                    <div>
                        <dt class="text-sm font-medium text-slate-500">Ends</dt>
                        <dd class="mt-1"><?= date_wib($rental['end_time']) ?> WIB</dd>
                    </div>
                <?php endif; ?>
                <?php if (!empty($rental['returned_at'])): ?>
                    <div>
                        <dt class="text-sm font-medium text-slate-500">Returned</dt>
                        <dd class="mt-1"><?= date_wib($rental['returned_at']) ?> WIB</dd>
                    </div>
                <?php endif; ?>
                <?php if (($rental['late_fee'] ?? 0) > 0): ?>
                    <div class="sm:col-span-2">
                        <dt class="text-sm font-medium text-slate-500">Late Fee</dt>
                        <dd class="mt-1 font-medium text-red-600"><?= money((float) $rental['late_fee']) ?>
                            <?php if (!empty($rental['late_fee_paid_at'])): ?>
                                <span class="text-green-600 ml-2 text-sm">(Paid)</span>
                            <?php else: ?>
                                <span class="text-red-600 ml-2 text-sm">(Unpaid)</span>
                            <?php endif; ?>
                        </dd>
                    </div>
                <?php endif; ?>
            </dl>
        </section>
        <?php endif; ?>

        <!-- Refund Information -->
        <?php if ($refund): ?>
        <section class="bg-white rounded-2xl border border-slate-200 p-6 mb-6" aria-labelledby="refund-heading">
            <h2 id="refund-heading" class="text-lg font-semibold text-slate-900 mb-5">Refund</h2>

            <div class="space-y-4">
                <div class="p-4 rounded-lg
                    <?= match ($refund['status'] ?? '') {
                        'Approved' => 'bg-green-50 border border-green-200',
                        'Rejected' => 'bg-red-50 border border-red-200',
                        'Pending' => 'bg-amber-50 border border-amber-200',
                        'Processing' => 'bg-blue-50 border border-blue-200',
                        default => 'bg-slate-50 border border-slate-200',
                    } ?>">
                    <div class="flex items-center justify-between">
                        <div>
                            <p class="font-medium text-slate-900">Refund Status</p>
                            <p class="text-sm
                                <?= match ($refund['status'] ?? '') {
                                    'Approved' => 'text-green-700',
                                    'Rejected' => 'text-red-700',
                                    'Pending' => 'text-amber-700',
                                    'Processing' => 'text-blue-700',
                                    default => 'text-slate-700',
                                } ?>">
                                <?= e($refund['status'] ?? '—') ?>
                            </p>
                        </div>
                        <span class="font-bold text-slate-900"><?= money((float) ($refund['amount'] ?? 0)) ?></span>
                    </div>
                </div>

                <dl class="space-y-2 text-slate-700 text-sm">
                    <?php if (!empty($refund['reason'])): ?>
                        <div class="flex justify-between">
                            <dt class="text-slate-500">Reason</dt>
                            <dd class="font-medium"><?= e($refund['reason']) ?></dd>
                        </div>
                    <?php endif; ?>
                    <?php if (!empty($refund['requested_at'])): ?>
                        <div class="flex justify-between">
                            <dt class="text-slate-500">Requested</dt>
                            <dd class="font-medium"><?= date_wib($refund['requested_at']) ?> WIB</dd>
                        </div>
                    <?php endif; ?>
                    <?php if (!empty($refund['processed_at'])): ?>
                        <div class="flex justify-between">
                            <dt class="text-slate-500">Processed</dt>
                            <dd class="font-medium"><?= date_wib($refund['processed_at']) ?> WIB</dd>
                        </div>
                    <?php endif; ?>
                    <?php if (!empty($refund['proof_url'])): ?>
                        <div>
                            <dt class="text-slate-500">Refund Proof</dt>
                            <dd class="mt-2">
                                <a href="<?= e($refund['proof_url']) ?>" target="_blank" rel="noopener noreferrer"
                                   class="inline-block px-3 py-1.5 bg-indigo-600 text-white text-sm rounded-lg hover:bg-indigo-700">
                                    View Proof
                                </a>
                            </dd>
                        </div>
                    <?php endif; ?>
                </dl>
            </div>
        </section>
        <?php endif; ?>

        <!-- Device Information (detail device dari item pertama) -->
        <?php if (!empty($items[0]['device'])): ?>
            <?php $device = $items[0]['device']; ?>
        <section class="bg-white rounded-2xl border border-slate-200 p-6 mb-6" aria-labelledby="device-heading">
            <h2 id="device-heading" class="text-lg font-semibold text-slate-900 mb-5">Device Information</h2>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                <!-- Device Image -->
                <div>
                    <?php if (!empty($device['image'])): ?>
                        <div class="aspect-video rounded-lg overflow-hidden border border-slate-200">
                            <img src="<?= e($device['image']) ?>" alt="<?= e($device['name']) ?>" class="w-full h-full object-cover" loading="lazy">
                        </div>
                    <?php else: ?>
                        <div class="aspect-video rounded-lg border border-slate-200 bg-slate-100 flex items-center justify-center text-slate-400">
                            No Image Available
                        </div>
                    <?php endif; ?>
                </div>

                <!-- Device Specs -->
                <div class="space-y-4">
                    <div>
                        <h3 class="font-semibold text-slate-900"><?= e($device['name']) ?></h3>
                        <p class="text-sm text-slate-500"><?= e($device['category'] ?? '') ?></p>
                    </div>

                    <dl class="space-y-3 text-slate-700 text-sm">
                        <?php if (!empty($device['description'])): ?>
                            <div>
                                <dt class="text-slate-500">Description</dt>
                                <dd class="mt-1"><?= e($device['description']) ?></dd>
                            </div>
                        <?php endif; ?>
                        <?php if (!empty($device['specs'])): ?>
                            <div>
                                <dt class="text-slate-500">Specifications</dt>
                                <dd class="mt-1"><?= e($device['specs']) ?></dd>
                            </div>
                        <?php endif; ?>
                        <div>
                            <dt class="text-slate-500">Condition</dt>
                            <dd class="mt-1 font-medium"><?= e($device['condition'] ?? 'Good') ?></dd>
                        </div>
                        <div>
                            <dt class="text-slate-500">Daily Rate</dt>
                            <dd class="mt-1 font-medium"><?= money((float) ($device['price_per_day'] ?? 0)) ?></dd>
                        </div>
                    </dl>
                </div>
            </div>
        </section>
        <?php endif; ?>

        <!-- Action Buttons -->
        <div class="flex flex-wrap gap-3">
            <?php if ($canCancel): ?>
                <button type="button" id="cancel-order-btn"
                        class="btn btn-red px-5 py-2.5"
                        data-booking-code="<?= e($code) ?>">
                    Cancel Order
                </button>
            <?php endif; ?>

            <?php if ($canExtend): ?>
                <button type="button" id="extend-rental-btn"
                        class="btn btn-indigo px-5 py-2.5"
                        data-rental-id="<?= (int) $rental['rental_id'] ?>"
                        data-device="<?= e($items[0]['device_name'] ?? '') ?>"
                        data-price="<?= (float) ($items[0]['price_per_day'] ?? 0) ?>"
                        data-max-days="<?= 7 - (int) $rental['duration_days'] ?>">
                    Extend Rental
                </button>
            <?php endif; ?>

            <a href="/pages/receipt.php?order=<?= rawurlencode($code) ?>"
               class="btn btn-outline px-5 py-2.5"
               target="_blank"
               rel="noopener noreferrer">
                View Receipt
            </a>
        </div>

    </div>
</main>

<!-- Cancel Order Modal -->
<div id="cancel-modal" role="dialog" aria-modal="true" aria-labelledby="cancel-title" hidden class="fixed inset-0 z-50 bg-black/50 flex items-center justify-center p-4">
    <div class="bg-white rounded-2xl max-w-md w-full p-6">
        <h3 id="cancel-title" class="text-lg font-semibold text-slate-900 mb-2">Cancel Order</h3>
        <p class="text-slate-600 mb-5">Are you sure you want to cancel this order? This action cannot be undone.</p>
        <div class="flex justify-end gap-3">
            <button type="button" id="cancel-modal-close" class="btn btn-outline px-4">Keep Order</button>
            <button type="button" id="cancel-modal-confirm" class="btn btn-red px-4">Yes, Cancel</button>
        </div>
    </div>
</div>

</body>
</html>