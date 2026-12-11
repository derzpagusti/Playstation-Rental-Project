<?php
/**
 * @file order-detail.php
 * @description Halaman detail pesanan (Order Detail) untuk customer NovaPS PlayStation Rental.
 *              Menampilkan timeline status pesanan, detail booking, item rental, biaya, refund info, dan action buttons.
 *              Mendukung berbagai state: Pending, AwaitingVerification, Paid, Expired, Cancelled, Rejected, serta rental status (Booked, Rented, Overdue, Returned).
 *
 * Catatan: Kode asli dipertahankan 100%, hanya ditambahkan dokumentasi komentar inline.
 * @author NovaPS Team
 * @version 1.0.0
 */

declare(strict_types=1);

// Load bootstrap aplikasi (konfigurasi DB, session, helper functions, dsb.)
require_once __DIR__ . '/../../app/includes/bootstrap.php';
// Load fungsi booking (get_customer_booking, expire_unpaid_bookings, mark_overdue)
require_once __DIR__ . '/../../app/functions/bookings.php';

// Middleware: Memastikan user sudah login sebagai customer
$auth = require_customer_page();

// Header cache control: private + no-store agar halaman detail order tidak di-cache
header('Cache-Control: private, no-store');

// Variabel untuk navbar/active state
$currentPage = 'order-detail';
$showOrderButton = true;

// Ambil booking code dari query parameter ?order=XXXXXXXX
$rawCode = $_GET['order'] ?? null;

// Normalisasi: uppercase + trim, validasi format 8 karakter alphanumeric
$bookingCode = is_string($rawCode)
    ? strtoupper(trim($rawCode))
    : '';

if (!preg_match('/^[A-Z0-9]{8}$/', $bookingCode)) {
    http_response_code(400);
    exit('Invalid booking code.');
}

try {
    // Maintenance: Expire unpaid bookings & mark overdue rentals sebelum load data
    expire_unpaid_bookings($pdo);
    mark_overdue($pdo);

    // Ambil detail booking milik customer ini (authorization check di dalam fungsi)
    $booking = get_customer_booking(
        $pdo,
        (int) $auth['user_id'],
        $bookingCode
    );

    // Booking tidak ditemukan / bukan milik user ini
    if ($booking === null) {
        http_response_code(404);
        exit('Booking not found.');
    }

} catch (Throwable $e) {
    // Catch semua error (PDOException, dll), log dan tampilkan generic error
    error_log('Order Detail Error: ' . $e->getMessage());

    http_response_code(500);
    exit('Unable to load order details.');
}

// ============================================================
// Derived State Calculations (komputasi state turunan untuk UI)
// ============================================================

$status = $booking['payment']['status'];

// Array rental status dari semua item booking
$rentalStatuses = array_column(
    $booking['items'],
    'rental_status'
);

// Flag: apakah ada unit yang overdue
$hasOverdue = in_array(
    'Overdue',
    $rentalStatuses,
    true
);

// Flag: apakah ada unit yang sedang di-rent (Rented)
$hasRented = in_array(
    'Rented',
    $rentalStatuses,
    true
);

// Flag: semua unit sudah returned (semua status Returned)
$allReturned = count($rentalStatuses) > 0
    && count(array_unique($rentalStatuses)) === 1
    && $rentalStatuses[0] === 'Returned';

// Order Timeline Flags
$isQris = $booking['payment_method'] === 'QRIS';

// Terminal states: Expired, Cancelled, Rejected, atau fulfillment Cancelled
$isTerminal = in_array($status, ['Expired', 'Cancelled', 'Rejected'], true) || $booking['fulfillment_status'] === 'Cancelled';

$isPaid = $status === 'Paid';

$isShipped = $isPaid && in_array($booking['fulfillment_status'], ['Shipped', 'Complete'], true);

$isDelivered = $isPaid && $booking['fulfillment_status'] === 'Complete';

$isConfirmed = $isPaid
    && $booking['fulfillment_status'] === 'Confirmed';

$isPreOrder = $booking['scheduled_at'] !== null;

// Format scheduled delivery untuk display
$scheduledDelivery = $isPreOrder
    ? (new DateTimeImmutable($booking['scheduled_at']))
        ->setTimezone(new DateTimeZone('Asia/Jakarta'))
        ->format('d M Y, H:i') . ' WIB'
    : 'As soon as possible';

// Proof submitted: QRIS dan (proof uploaded ATAU status sudah AwaitingVerification/Paid/Rejected)
$proofSubmitted = $isQris && ($booking['payment']['proof_uploaded'] || in_array($status, ['AwaitingVerification', 'Paid', 'Rejected'], true));

// Butuh bantuan payment: terminal state DAN QRIS
$needsPaymentAssistance =
    $isTerminal && $isQris;

// Refund info dari payment data
$refundStatus = $booking['payment']['refund_status'] ?? 'NotRequired';

$refundAmount =
    $booking['payment']['refund_amount'] ?? null;

// Label refund status untuk display
$refundLabel = match ($refundStatus) {
    'UnderReview' => 'Under Review',
    'Pending' => 'Pending Refund',
    'Refunded' => 'Refunded',
    default => 'Not Required'
};

// Pesan refund untuk user
$refundMessage = match ($refundStatus) {
    'UnderReview' =>
        'Our admin needs to confirm whether your payment was received. Please contact us if you have already transferred your payment.',

    'Pending' =>
        'Your payment has been confirmed. Please contact our admin to arrange your manual refund.',

    'Refunded' =>
        'Your refund has been processed manually by our admin.',

    default =>
        'No refund is currently recorded as required. If you believe you have transferred a payment, please contact our admin.'
};

// Tone/warna badge refund
$refundTone = match ($refundStatus) {
    'Refunded' => 'bg-green-100 text-green-800',
    'Pending', 'UnderReview' => 'bg-amber-100 text-amber-800',
    default => 'bg-slate-100 text-slate-600'
};

// Pesan support WhatsApp berdasarkan konteks
$supportMessage = $needsPaymentAssistance
    ? 'Halo admin NovaPS, saya membutuhkan bantuan terkait pembayaran atau pengembalian dana untuk pesanan ' . $bookingCode . '.'
    : 'Halo admin NovaPS, saya membutuhkan bantuan terkait pesanan ' . $bookingCode . '.';

$orderSupportUrl = admin_whatsapp_url(
    $supportMessage
);

// Hitung jumlah unit returned
$returnedCount = count(array_filter($rentalStatuses, static fn(string $value): bool => $value === 'Returned'));

$totalItems = count($rentalStatuses);

// Cari last returned_at (terakhir dikembalikan) jika all returned
$lastReturnedAt = null;

if ($allReturned) {
    foreach ($booking['items'] as $item) {
        if ($item['returned_at'] === null) {
            continue;
        }

        $returnedAt = new DateTimeImmutable($item['returned_at']);

        if ($lastReturnedAt === null || $returnedAt > $lastReturnedAt) {
            $lastReturnedAt = $returnedAt;
        }

    }
}

// ============================================================
// Build Timeline Steps
// ============================================================

$timeline = [];

// Helper closure untuk add step ke timeline array
$addStep = static function(string $title, string $description, string $state, ?string $time = null) use (&$timeline): void {
    $timeline[] = [
        'title' => $title,
        'description' => $description,
        'state' => $state,  // 'done', 'active', 'pending', 'failed'
        'time' => $time
    ];
};

// Step 1: Order Placed (selalu done)
$addStep('Order Placed', 'Your booking has been created', 'done', $booking['created_at']);

// Step 2: Payment Submitted (hanya QRIS, dan bukan terminal tanpa proof)
if ($isQris && (!$isTerminal || $proofSubmitted)) {
    $addStep('Payment Submitted', $proofSubmitted ? 'Your payment proof has been received.' : 'Upload your QRIS payment proof.', $proofSubmitted ? 'done' : 'active');
}

// Terminal booking states (Expired, Cancelled, Rejected)
if ($isTerminal) {
    $terminalTitle = match ($status) {
        'Expired' => 'Payment Expired',
        'Rejected' => 'Order Rejected',
        default => 'Order Cancelled'
    };

    $terminalDescription = match ($status) {
        'Expired' => 'The payment deadline has expired.',
        'Rejected' => 'Your payment was rejected',
        default => 'This booking has been cancelled'
    };

    $addStep($terminalTitle, $terminalDescription, 'failed', $booking['cancelled_at']);

} else {
    // Non-terminal: Payment Verification
    $addStep(
        'Payment Verified',
        $isPaid
            ? 'Your payment has been confirmed.'
            : ($isQris
                ? 'Waiting for admin verification.'
                : 'Waiting for cash payment confirmation.'),
        $isPaid
            ? 'done'
            : ((!$isQris || $proofSubmitted)
                ? 'active'
                : 'pending'),
        $isPaid
            ? $booking['payment']['verified_at']
            : null
    );

    /* Waiting for dispatch */

    $addStep(
        'Waiting for Dispatch',

        $isShipped
            ? 'Your order has been dispatched.'
            : (
                $isPreOrder
                    ? 'Scheduled delivery: ' . $scheduledDelivery
                    : 'Your order is waiting to be dispatched.'
            ),

        $isShipped
            ? 'done'
            : ($isConfirmed ? 'active' : 'pending')
    );

    /* Delivery */

    $addStep(
        'On Delivery',

        $isDelivered
            ? 'Your PlayStation has been delivered.'
            : (
                $isShipped
                    ? 'Your PlayStation is on its way.'
                    : 'Waiting for order dispatch.'
            ),

        $isDelivered
            ? 'done'
            : ($isShipped ? 'active' : 'pending'),

        $isShipped
            ? $booking['shipped_at']
            : null
    );

    /* Rental activation */

    $addStep(
        'Rental Started',
        $isDelivered
            ? 'Your rental period has started.'
            : 'Waiting for delivery confirmation.',
        $isDelivered ? 'done' : 'pending',
        $isDelivered
            ? $booking['completed_at']
            : null
    );

    /* Rental completion */

    $returnDescription = match (true) {
        $allReturned =>
            'All rental units have been returned.',

        $hasOverdue =>
            'One or more units are overdue.',

        $returnedCount > 0 =>
            $returnedCount . ' of ' . $totalItems .
            ' units have been returned.',

        $isDelivered =>
            'Return your units before the deadline.',

        default =>
            'Waiting for rental completion.'
    };

    $addStep(
        'Rental Completed',
        $returnDescription,
        match (true) {
            $allReturned => 'done',
            $hasOverdue => 'failed',
            $isDelivered => 'active',
            default => 'pending'
        },
        $allReturned
            ? $lastReturnedAt?->format(DATE_ATOM)
            : null
    );
}

// ============================================================
// View State Configuration (badge, title, subtitle, dll per status)
// ============================================================

$view = match (true) {
    $status === 'Expired' => [
        'title' => 'Order Canceled',
        'subtitle' => 'The payment deadline has expired.',
        'reason' => 'Payment time expired',
        'note' => 'You can place a new order anytime.',
        'tone' => 'text-red-500',
        'glyph' => 'cross'
    ],

    $status === 'Cancelled' => [
        'title' => 'Order Canceled',
        'subtitle' => 'This order has been canceled.',
        'reason' => $booking['cancel_reason'] ?? '',
        'note' => 'You can place a new order anytime.',
        'tone' => 'text-red-500',
        'glyph' => 'cross'
    ],

    $status === 'Rejected' => [
        'title' => 'Order Rejected',
        'subtitle' => 'Your order could not be processed.',
        'reason' => $booking['cancel_reason'] ?? '',
        'note' => 'Please review the rejection reason and contact our admin for assistance.',
        'tone' => 'text-red-500',
        'glyph' => 'cross'
    ],

    $status === 'AwaitingVerification' => [
        'title' => 'Waiting for Verification',
        'subtitle' => 'Your payment proof was received and is awaiting admin verification.',
        'reason' => '',
        'note' => 'Your rental is not active yet.',
        'tone' => 'text-amber-500',
        'glyph' => 'clock'
    ],

    $status === 'Pending' &&
    $booking['payment_method'] === 'Cash' => [
        'title' => 'Waiting for Payment',
        'subtitle' => 'Waiting for cash payment confirmation.',
        'reason' => '',
        'note' => 'Your rental is not active yet.',
        'tone' => 'text-amber-500',
        'glyph' => 'clock'
    ],

    $status === 'Pending' => [
        'title' => 'Waiting for Payment',
        'subtitle' => 'Please complete your payment before the deadline.',
        'reason' => '',
        'note' => 'Your rental is not active yet.',
        'tone' => 'text-amber-500',
        'glyph' => 'clock'
    ],

    $isConfirmed => [
        'title' => 'Booking Confirmed',

        'subtitle' => $isPreOrder
            ? 'Your reservation has been confirmed.'
            : 'Your payment has been verified.',

        'reason' => '',

        'note' => $isPreOrder
            ? 'Scheduled delivery: ' . $scheduledDelivery
            : 'Your order is waiting to be dispatched.',

        'tone' => 'text-green-500',
        'glyph' => 'check'
    ],

    $status === 'Paid' && $booking['fulfillment_status'] === 'Shipped' => [
        'title' => 'On Delivery',
        'subtitle' => 'Your PlayStation is on its way',
        'reason' => '',
        'note' => 'Your rental starts after delivery confirmation',
        'tone' => 'text-green-500',
        'glyph' => 'check'
    ],

    $status === 'Paid' && $hasOverdue => [
        'title' => 'Rental Overdue',
        'subtitle' => 'One or more rental units have passed their return deadline.',
        'reason' => '',
        'note' => 'Please return overdue units. A late fee of Rp10.000 per unit applies for every completed hour of delay.',
        'tone' => 'text-red-500',
        'glyph' => 'clock'
    ],

    $status === 'Paid' && $hasRented => [
        'title' => 'Rental in Progress',
        'subtitle' => 'Your payment is verified and your rental is active.',
        'reason' => '',
        'note' => 'Check Time Remaining for your rental countdown.',
        'tone' => 'text-green-500',
        'glyph' => 'check'
    ],

    $status === 'Paid' && $allReturned => [
        'title' => 'Rental Completed',
        'subtitle' => 'All rental units have been returned.',
        'reason' => '',
        'note' => 'Thank you for renting with NovaPS!',
        'tone' => 'text-green-500',
        'glyph' => 'check'
    ],

    $status === 'Paid' => [
        'title' => 'Payment Verified',
        'subtitle' => 'Your payment has been verified.',
        'reason' => '',
        'note' => 'Please check the rental status below.',
        'tone' => 'text-green-500',
        'glyph' => 'check'
    ],

    default => [
        'title' => 'Order Status',
        'subtitle' => 'Please check your order information.',
        'reason' => '',
        'note' => '',
        'tone' => 'text-amber-500',
        'glyph' => 'clock'
    ]
};

/**
 * Helper: Escape HTML untuk output aman (XSS prevention)
 * @param string $value
 * @return string
 */
function detail_escape(string $value): string
{
    return htmlspecialchars(
        $value,
        ENT_QUOTES,
        'UTF-8'
    );
}

/**
 * Helper: Format uang (Rupiah) tanpa desimal
 * @param float $amount
 * @return string
 */
function detail_money(float $amount): string
{
    return 'Rp' . number_format($amount, 0, ',', '.');
}

/**
 * Helper: Format tanggal untuk timeline (WIB timezone)
 * @param ?string $value
 * @return string
 */
function detail_timeline_date(?string $value): string
{
    if ($value === null) {
        return '';
    }

    return (new DateTimeImmutable($value))
        ->setTimezone(
            new DateTimeZone('Asia/Jakarta')
        )
        ->format('d M Y, H:i') . ' WIB';
}

?>

<!doctype html>
<html lang="en">
  <head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title>Order Detail - NovaPS</title>
    <link rel="icon" type="image/svg+xml" href="/assets/img/favicon.svg">
    <link rel="preconnect" href="https://fonts.googleapis.com" />
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&family=Poppins:wght@600;700&display=swap" rel="stylesheet"/>
    <link rel="stylesheet" href="<?= asset('/assets/css/tailwind.css') ?>" />
    <script src="/assets/js/shared/session.js" data-require-login="/pages/login.php"></script>

    <?php require __DIR__ . '/../../app/partials/popup-assets.php'; ?>

    <script src="<?= asset('/assets/js/shared/navbar.js') ?>" defer></script>
  </head>
  <body
    class="min-h-screen bg-slate-50 text-slate-800"
    data-logout-redirect="/index.php"
  >
    <?php require __DIR__ . '/../../app/partials/navbar.php'; ?>
    <main class="mx-auto w-160 max-w-[calc(100%-2rem)] pt-6 pb-16">

      <?php require __DIR__ . '/../../app/partials/back-button.php'; ?>

      <section class="rounded-lg border border-slate-200 bg-white p-6">
        <!-- Status Badge SVG (circle dengan glyph cross/check/clock) -->
        <svg
          id="badge"
          viewBox="0 0 100 100"
          aria-hidden="true"
          class="mx-auto size-32.5 transition-colors duration-300 <?= $view['tone'] ?>"
        >
          <path
            d="M95.2 50.0 L94.9 51.8 L94.1 53.5 L92.9 55.1 L91.5 56.6 L90.0 58.0 L88.6 59.3 L87.6 60.6 L86.9 62.0 L86.6 63.5 L86.7 65.2 L87.0 67.1 L87.4 69.1 L87.7 71.1 L87.7 73.1 L87.4 75.0 L86.6 76.6 L85.3 77.8 L83.7 78.7 L81.7 79.3 L79.7 79.7 L77.7 79.9 L75.8 80.2 L74.2 80.7 L72.8 81.4 L71.7 82.5 L70.8 83.9 L69.9 85.6 L69.1 87.4 L68.1 89.3 L66.9 90.9 L65.6 92.2 L64.0 93.0 L62.2 93.3 L60.3 93.0 L58.4 92.4 L56.6 91.5 L54.8 90.5 L53.1 89.6 L51.5 89.0 L50.0 88.8 L48.5 89.0 L46.9 89.6 L45.2 90.5 L43.4 91.5 L41.6 92.4 L39.7 93.0 L37.8 93.3 L36.0 93.0 L34.4 92.2 L33.1 90.9 L31.9 89.3 L30.9 87.4 L30.1 85.6 L29.2 83.9 L28.3 82.5 L27.2 81.4 L25.8 80.7 L24.2 80.2 L22.3 79.9 L20.3 79.7 L18.3 79.3 L16.3 78.7 L14.7 77.8 L13.4 76.6 L12.6 75.0 L12.3 73.1 L12.3 71.1 L12.6 69.1 L13.0 67.1 L13.3 65.2 L13.4 63.5 L13.1 62.0 L12.4 60.6 L11.4 59.3 L10.0 58.0 L8.5 56.6 L7.1 55.1 L5.9 53.5 L5.1 51.8 L4.8 50.0 L5.1 48.2 L5.9 46.5 L7.1 44.9 L8.5 43.4 L10.0 42.0 L11.4 40.7 L12.4 39.4 L13.1 38.0 L13.4 36.5 L13.3 34.8 L13.0 32.9 L12.6 30.9 L12.3 28.9 L12.3 26.9 L12.6 25.0 L13.4 23.4 L14.7 22.2 L16.3 21.3 L18.3 20.7 L20.3 20.3 L22.3 20.1 L24.2 19.8 L25.8 19.3 L27.2 18.6 L28.3 17.5 L29.2 16.1 L30.1 14.4 L30.9 12.6 L31.9 10.7 L33.1 9.1 L34.4 7.8 L36.0 7.0 L37.8 6.7 L39.7 7.0 L41.6 7.6 L43.4 8.5 L45.2 9.5 L46.9 10.4 L48.5 11.0 L50.0 11.2 L51.5 11.0 L53.1 10.4 L54.8 9.5 L56.6 8.5 L58.4 7.6 L60.3 7.0 L62.2 6.7 L64.0 7.0 L65.6 7.8 L66.9 9.1 L68.1 10.7 L69.1 12.6 L69.9 14.4 L70.8 16.1 L71.7 17.5 L72.8 18.6 L74.2 19.3 L75.8 19.8 L77.7 20.1 L79.7 20.3 L81.7 20.7 L83.7 21.3 L85.3 22.2 L86.6 23.4 L87.4 25.0 L87.7 26.9 L87.7 28.9 L87.4 30.9 L87.0 32.9 L86.7 34.8 L86.6 36.5 L86.9 38.0 L87.6 39.4 L88.6 40.7 L90.0 42.0 L91.5 43.4 L92.9 44.9 L94.1 46.5 L94.9 48.2Z"
            fill="currentColor"
            fill-opacity=".12"
            stroke="currentColor"
            stroke-width="1"
          />
          <g
            id="glyph"
            fill="none"
            stroke="currentColor"
            stroke-width="2.4"
            stroke-linecap="round"
            stroke-linejoin="round"
          ><?php if ($view['glyph'] === 'cross'): ?>
                <path d="M36 36l28 28M64 36l-28 28"/>
            <?php elseif ($view['glyph'] === 'check'): ?>
                <path d="M30 52l14 14 27-30"/>
            <?php else: ?>
                <circle cx="50" cy="50" r="17"/>
                <path d="M50 40v11l8 5"/>
            <?php endif; ?>
        </g>
        </svg>
        <h1
          id="title"
          class="mt-2 text-center font-display text-[32px] font-bold text-black"
        ><?= detail_escape($view['title']) ?></h1>
        <p
          id="subtitle"
          class="mx-auto mt-2 max-w-sm text-center text-slate-500"
        ><?= detail_escape($view['subtitle']) ?></p>
        <div id="pay-box" hidden class="mt-4 text-center">
          <p id="countdown" class="font-display text-4xl font-bold text-black">
            05:00
          </p>
          <p id="pay-box-label" class="text-[11px] text-slate-400">
            Time left to pay
          </p>
        </div>

        <!-- Order Timeline -->
        <section
            class="order-timeline"
            aria-labelledby="timeline-title"
        >
            <div class="timeline-header">
                <h2 id="timeline-title">
                    Order Progress
                </h2>

                <span class="timeline-method">
                    <?= detail_escape(
                        $booking['payment_method']
                    ) ?>
                </span>
            </div>

            <ol class="timeline-list">

                <?php foreach ($timeline as $step): ?>

                    <li
                        class="timeline-step is-<?= detail_escape(
                            $step['state']
                        ) ?>"
                        <?= $step['state'] === 'active'
                            ? 'aria-current="step"'
                            : '' ?>
                    >
                        <div
                            class="timeline-marker"
                            aria-hidden="true"
                        >
                            <svg
                                width="18"
                                height="18"
                                viewBox="0 0 24 24"
                                fill="none"
                                stroke="currentColor"
                                stroke-width="2"
                                stroke-linecap="round"
                                stroke-linejoin="round"
                            >

                                <?php if ($step['state'] === 'done'): ?>

                                    <path d="m5 12 4 4L19 6"/>

                                <?php elseif ($step['state'] === 'failed'): ?>

                                    <path d="M12 8v4"/>
                                    <path d="M12 16h.01"/>

                                <?php elseif ($step['state'] === 'active'): ?>

                                    <circle cx="12" cy="12" r="9"/>
                                    <path d="M12 7v5l3 2"/>

                                <?php else: ?>

                                    <circle cx="12" cy="12" r="4"/>

                                <?php endif; ?>

                            </svg>
                        </div>

                        <div class="timeline-content">

                            <div class="timeline-title">
                                <?= detail_escape($step['title']) ?>
                            </div>

                            <p class="timeline-description">
                                <?= detail_escape(
                                    $step['description']
                                ) ?>
                            </p>

                            <?php if ($step['time'] !== null): ?>

                                <time
                                    class="timeline-date"
                                    datetime="<?= detail_escape(
                                        (new DateTimeImmutable(
                                            $step['time']
                                        ))->format(DATE_ATOM)
                                    ) ?>"
                                >
                                    <?= detail_escape(
                                        detail_timeline_date(
                                            $step['time']
                                        )
                                    ) ?>
                                </time>

                            <?php endif; ?>

                        </div>
                    </li>

                <?php endforeach; ?>

            </ol>
        </section>

        <!-- Order Details Rows -->
        <div id="rows" class="mt-4 border-t border-slate-300 pt-1.5">

            <?php
            $rows = [
                'Order ID' => $booking['booking_code'],
                'Payment Status' => $status,
                'Customer' => $booking['customer']['full_name'],
                'Address' => $booking['customer']['address'],
                'Order Date' => (new DateTimeImmutable(
                    $booking['created_at']
                ))
                    ->setTimezone(new DateTimeZone('Asia/Jakarta'))
                    ->format('d M Y, H:i') . ' WIB',
                'Booking Type' => $isPreOrder
                    ? 'Pre-order'
                    : 'Rent Now',
                'Delivery Schedule' => $scheduledDelivery
            ];

            if ($view['reason'] !== '') {
                $rows['Reason'] = $view['reason'];
            }
            ?>

            <?php foreach ($rows as $label => $value): ?>

                <div class="flex justify-between gap-4 py-0.5 text-base">
                    <span><?= detail_escape($label) ?></span>
                    <span class="text-right wrap-break-word">
                        <?= detail_escape((string) $value) ?>
                    </span>
                </div>

            <?php endforeach; ?>

            <!-- Items Loop -->
            <?php foreach ($booking['items'] as $index => $item): ?>

                <div class="my-1.5 border-t border-slate-300"></div>

                <div class="flex justify-between gap-4 py-0.5">
                    <span>Unit #<?= $index + 1 ?></span>
                    <span><?= detail_escape($item['category']) ?></span>
                </div>

                <div class="flex justify-between gap-4 py-0.5">
                    <span>Duration</span>
                    <span><?= $item['duration_days'] ?> day(s)</span>
                </div>

                <div class="flex justify-between gap-4 py-0.5">
                    <span>Price</span>
                    <span><?= detail_money($item['total_cost']) ?></span>
                </div>

                <?php
                $rentalStatus = $item['rental_status'];

                // Warna berdasarkan rental status
                $rentalColor = match ($rentalStatus) {
                    'Rented' => '#16a34a',
                    'Overdue' => '#dc2626',
                    'Returned' => '#16a34a',
                    'Cancelled' => '#dc2626',
                    default => '#d97706'
                };

                // Helper format rental date
                $formatRentalDate = static function (
                    ?string $value
                ): string {
                    if ($value === null) {
                        return '—';
                    }

                    return (new DateTimeImmutable($value))
                        ->setTimezone(new DateTimeZone('Asia/Jakarta'))
                        ->format('d M Y, H:i');
                };
                ?>

                <div class="flex justify-between gap-4 py-0.5">
                    <span>Rental Status</span>

                    <span
                        class="font-semibold"
                        style="color: <?= $rentalColor ?>;"
                    >
                        <?= detail_escape($rentalStatus) ?>
                    </span>
                </div>

                <?php if ($rentalStatus !== 'Cancelled'): ?>

                    <div class="flex justify-between gap-4 py-0.5">

                        <span>
                            <?= $rentalStatus === 'Booked'
                                ? 'Expected Start'
                                : 'Rental Start' ?>
                        </span>

                        <span class="text-right">

                            <?php if (
                                $rentalStatus === 'Booked' &&
                                !$isPreOrder
                            ): ?>

                                Upon delivery

                            <?php else: ?>

                                <?= detail_escape(
                                    $formatRentalDate($item['start_time'])
                                ) ?> WIB

                            <?php endif; ?>

                        </span>

                    </div>

                    <div class="flex justify-between gap-4 py-0.5">

                        <span>
                            <?= $rentalStatus === 'Booked'
                                ? 'Expected Return'
                                : 'Return Deadline' ?>
                        </span>

                        <span class="text-right">

                            <?php if (
                                $rentalStatus === 'Booked' &&
                                !$isPreOrder
                            ): ?>

                                <?= (int) $item['duration_days'] ?>
                                day(s) after delivery

                            <?php else: ?>

                                <?= detail_escape(
                                    $formatRentalDate($item['end_time'])
                                ) ?> WIB

                            <?php endif; ?>

                        </span>

                    </div>

                <?php endif; ?>

                <?php if ($item['returned_at'] !== null): ?>
                    <div class="flex justify-between gap-4 py-0.5">
                        <span>Returned At</span>
                        <span class="text-right">
                            <?= detail_escape(
                                $formatRentalDate($item['returned_at'])
                            ) ?>
                        </span>
                    </div>
                <?php endif; ?>

                <?php if ($item['late_fee'] > 0): ?>
                    <div class="flex justify-between gap-4 py-1 text-sm">
                        <span class="font-semibold text-red-600">
                            Late Fee
                        </span>

                        <span class="font-semibold text-red-600">
                            <?= detail_money($item['late_fee']) ?>
                        </span>
                    </div>

                    <div class="flex justify-between gap-4 py-1 text-sm">
                        <span>Late Fee Status</span>

                        <span>
                            <?= $item['late_fee_paid_at'] !== null
                                ? 'Paid'
                                : 'Unpaid' ?>
                        </span>
                    </div>
                <?php endif; ?>

            <?php endforeach; ?>

            <div class="my-1.5 border-t border-slate-300"></div>

            <div class="flex justify-between gap-4 py-0.5">
                <span>Rental Subtotal</span>

                <span>
                    <?= detail_money($booking['rental_subtotal']) ?>
                </span>
            </div>

            <div class="flex justify-between gap-4 py-0.5">
                <span>Shipping Cost</span>

                <span>
                    <?= detail_money($booking['shipping_cost']) ?>
                </span>
            </div>

            <?php if ($booking['delivery_distance_meters'] !== null): ?>

                <div class="flex justify-between gap-4 py-1 text-sm text-slate-500">

                    <span>Estimated Delivery Distance</span>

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

            <div class="my-1.5 border-t border-slate-300"></div>

            <div class="flex justify-between gap-4 pt-1.5 font-display font-bold">

                <span>Total Payment</span>

                <span>
                    <?= detail_money($booking['total_cost']) ?>
                </span>

            </div>

        </div>

        <p
          id="note"
          class="mx-auto mt-8 max-w-xs text-center text-slate-500"
        ><?= detail_escape($view['note']) ?></p>

        <!-- Refund Information Section (hanya jika needsPaymentAssistance) -->
        <?php if ($needsPaymentAssistance): ?>

            <section class="mx-auto mt-5 max-w-lg space-y-3 rounded-lg border border-slate-200 bg-white p-4 text-left">

                <h3 class="font-semibold">
                    Refund Information
                </h3>

                <div class="flex items-center justify-between gap-3">

                    <span class="text-sm text-slate-500">
                        Refund Status
                    </span>

                    <span class="rounded-full px-3 py-1 text-xs font-semibold <?= detail_escape($refundTone) ?>">

                        <?= detail_escape($refundLabel) ?>

                    </span>

                </div>

                <?php if ($refundAmount !== null): ?>

                    <div class="flex items-center justify-between gap-3">

                        <span class="text-sm text-slate-500">
                            Refund Amount
                        </span>

                        <strong>
                            <?= detail_money($refundAmount) ?>
                        </strong>

                    </div>

                <?php endif; ?>

                <?php if (
                    $refundStatus === 'Refunded' &&
                    !empty($booking['payment']['refunded_at'])
                ): ?>

                    <div class="flex items-center justify-between gap-3">

                        <span class="text-sm text-slate-500">
                            Refunded At
                        </span>

                        <span class="text-sm">

                            <?= detail_escape(
                                (new DateTimeImmutable(
                                    $booking['payment']['refunded_at']
                                ))
                                    ->setTimezone(
                                        new DateTimeZone('Asia/Jakarta')
                                    )
                                    ->format('d M Y, H:i') . ' WIB'
                            ) ?>

                        </span>

                    </div>

                <?php endif; ?>

                <p class="text-sm leading-relaxed text-slate-600">

                    <?= detail_escape($refundMessage) ?>

                </p>

                <?php if (!empty($booking['payment']['refund_note'])): ?>

                    <div class="rounded-md bg-slate-50 p-3">

                        <p class="mb-1 text-xs font-semibold text-slate-500">
                            Admin Note
                        </p>

                        <p class="wrap-anywhere text-sm text-slate-700">

                            <?= detail_escape(
                                $booking['payment']['refund_note']
                            ) ?>

                        </p>

                    </div>

                <?php endif; ?>

            </section>

        <?php endif; ?>

        <!-- Action Buttons -->
        <div class="mt-4 flex flex-wrap justify-center gap-4 sm:gap-6">

            <?php if ($orderSupportUrl !== null): ?>

                <a
                    href="<?= detail_escape($orderSupportUrl) ?>"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="btn inline-flex items-center justify-center gap-2 bg-green-600 px-6 py-2.5 text-base font-semibold text-white hover:bg-green-700"
                >
                    Contact Admin via WhatsApp
                </a>

            <?php else: ?>

                <p class="w-full text-center text-sm text-slate-500">
                    WhatsApp support is currently unavailable.
                </p>

            <?php endif; ?>

            <?php
                // Print Receipt button: Cash (Pending/Paid) atau QRIS (AwaitingVerification/Paid)
                if (($booking['payment_method'] === 'Cash' && in_array($status, ['Pending', 'Paid'], true))
                        ||
                    ($booking['payment_method'] === 'QRIS'
                && in_array($status, ['AwaitingVerification', 'Paid'], true))

            ):?>

                <a href="/pages/receipt.php?order=<?= rawurlencode($bookingCode) ?>" class="btn btn-indigo px-6 py-2.5 text-base font-semibold">
                    Print Receipt
                </a>
            <?php endif; ?>

            <a href="/index.php"
            class="btn border-2 border-slate-400 bg-white px-6 py-2.5 text-base font-semibold text-slate-500">
                Back to the home page
            </a>

            <a href="/pages/order-status.php" class="btn border-2 border-slate-400 bg-white px-6 py-2.5 text-base font-semibold text-slate-500">
                Order Status
            </a>

            <?php if ($status === 'Paid' && ($hasRented || $hasOverdue)): ?>
                <a href="/pages/time-remaining.php" class="btn btn-indigo px-6 py-2.5 text-base font-semibold">
                    Time Remaining
                </a>
            <?php endif; ?>

            <?php if (in_array($status, ['Expired', 'Cancelled', 'Rejected'], true)): ?>

                <a href="/pages/order-form.php"
                class="btn btn-indigo px-6 py-2.5 text-base font-semibold">
                    Order Again
                </a>

            <?php elseif ($status === 'Pending' && $booking['payment_method'] === 'QRIS'): ?>

                <a href="/pages/payment.php?order=<?= rawurlencode($bookingCode) ?>"
                class="btn btn-indigo px-6 py-2.5 text-base font-semibold">
                    Pay Now
                </a>

            <?php endif; ?>

        </div>
      </section>
    </main>
  </body>
</html>