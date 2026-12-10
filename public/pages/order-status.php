<?php
/**
 * Halaman Order Status / Riwayat Pesanan - NovaPS
 *
 * Menampilkan daftar semua booking customer dengan filtering tab-based.
 * Mendukung status: All, Not paid, Pending, Confirmed, Shipped, Complete, Canceled, Rejected.
 *
 * Fitur utama:
 * - Tab filtering berdasarkan status booking
 * - Countdown timer untuk payment pending (QRIS deadline 15 menit)
 * - Action buttons dinamis per status:
 *   - Pending: Cancel order, Pay Now (QRIS)
 *   - Paid + Returned: Order Again
 *   - Lainnya: Look Detail
 * - Cancellation modal dengan reason selection
 * - Empty state dengan CTA ke order-form
 * - Auto-expire unpaid bookings & mark overdue rentals
 *
 * Alur:
 * 1. Bootstrap app (session, DB, helpers, auth middleware)
 * 2. require_customer_page() -> hanya customer login
 * 3. expire_unpaid_bookings() -> cleanup booking expired
 * 4. mark_overdue() -> update rental status jadi Overdue
 * 5. get_customer_bookings() -> ambil semua booking customer
 * 6. Render tabs + list booking dengan helper functions
 *
 * Keamanan:
 * - require_customer_page() memastikan hanya customer login
 * - Ownership check di get_customer_bookings() (customer_id match session)
 * - Semua output di-escape via order_status_escape() (XSS prevention)
 * - Cache-Control: private, no-store
 * - Booking code validation di detail/payment pages (bukan di sini)
 * - Cancellation via API dengan CSRF token (session.js)
 *
 * Database:
 * - expire_unpaid_bookings(): UPDATE bookings SET status='Expired' WHERE payment_status='Pending' AND expires_at < NOW()
 * - mark_overdue(): UPDATE rental SET status='Overdue' WHERE end_time < NOW() AND status='Rented'
 * - get_customer_bookings(): Complex query join bookings, booking_items, devices, payments, rentals
 *   - Filter: customer_id dari session
 *   - Return: booking_code, status, payment_status, payment_method, items[], customer[], scheduled_at, created_at, total_cost, rental_statuses[], fulfillment_status, payment.seconds_left
 *
 * Helper Functions:
 * - order_status_escape(): htmlspecialchars wrapper (ENT_QUOTES, UTF-8)
 * - order_status_money(): Format Rp x.xxx (number_format 0 dec, comma dec_point, dot thousands_sep)
 * - order_status_label(): Map payment_status + rental_statuses -> display label
 *   - Pending + Cash = "Waiting Cash Verification"
 *   - Pending + QRIS = "Not Paid"
 *   - AwaitingVerification = "Waiting Verification"
 *   - Paid + rental Overdue = "Overdue"
 *   - Paid + rental Rented = "Rented"
 *   - Paid + rental Returned (all) = "Returned"
 *   - Paid + fulfillment Confirmed = "Confirmed"
 *   - Paid default = "Payment Verified"
 *   - Expired/Cancelled = "Canceled"
 *   - Rejected = "Rejected"
 * - order_status_color(): Map label -> hex color untuk badge
 *
 * Dependensi:
 * - app/includes/bootstrap.php: Inisialisasi app
 * - app/functions/bookings.php: expire_unpaid_bookings, mark_overdue, get_customer_bookings
 * - app/partials/navbar.php, back-button.php, popup-assets.php
 * - assets/css/tailwind.css: Styling
 * - assets/js/shared/session.js: Auth check & CSRF
 * - assets/js/shared/navbar.js: Navbar interactions
 * - assets/js/order-status.js: Tab filtering, countdown, cancel modal, API calls
 *
 * @package NovaPS\Pages
 * @version 1.0
 */

declare(strict_types=1);

// 1. Load bootstrap aplikasi (config, DB connection, session, helpers, auth middleware, CORS)
require_once __DIR__ . '/../../app/includes/bootstrap.php';

// 2. Load fungsi booking yang dibutuhkan
require_once __DIR__ . '/../../app/functions/bookings.php';

// 3. Middleware auth: hanya customer yang login bisa akses halaman ini
// Redirect ke /pages/login.php jika belum login atau role bukan customer
$auth = require_customer_page();

// 4. Security header - mencegah caching data sensitif
header('Cache-Control: private, no-store');

// 5. Variabel untuk partial navbar
$currentPage = 'order-status';
$showOrderButton = true;

try {
    // 6. Expire booking unpaid yang sudah lewat deadline (otomatis cleanup)
    expire_unpaid_bookings($pdo);

    // 7. Mark rental overdue (update status rental jadi Overdue jika lewat end_time)
    mark_overdue($pdo);

    // 8. Ambil semua booking customer (include items, payment, rental statuses)
    $bookings = get_customer_bookings(
        $pdo,
        (int) $auth['user_id']  // customer_id dari session (sudah validated)
    );

} catch (Throwable $e) {
    error_log('Order Status Page Error: ' . $e->getMessage());

    http_response_code(500);
    exit('Unable to load order history.');
}

// ==================== HELPER FUNCTIONS ====================

/**
 * Escape output untuk HTML (XSS prevention)
 * ENT_QUOTES: escape single & double quotes
 * UTF-8: encoding standar
 */
function order_status_escape(mixed $value): string
{
    return htmlspecialchars(
        (string) ($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

/**
 * Format uang Indonesia (Rp x.xxx)
 * number_format: decimal=0, dec_point=',', thousands_sep='.'
 */
function order_status_money(float $amount): string
{
    return 'Rp' . number_format($amount, 0, ',', '.');
}

/**
 * Generate label status display berdasarkan payment_status & rental_statuses
 * Logic kompleks untuk mapping internal status -> user-friendly label
 */
function order_status_label(array $booking): string
{
    return match ($booking['payment_status']) {
        'Pending' => $booking['payment_method'] === 'Cash'
            ? 'Waiting Cash Verification'
            : 'Not Paid',
        'AwaitingVerification' => 'Waiting Verification',
        'Paid' => match (true) {
            in_array('Overdue', $booking['rental_statuses'], true)
                => 'Overdue',
            in_array('Rented', $booking['rental_statuses'], true)
                => 'Rented',
            count($booking['rental_statuses']) > 0
            && count(array_unique($booking['rental_statuses'])) === 1
            && $booking['rental_statuses'][0] === 'Returned'
                => 'Returned',
            $booking['fulfillment_status'] === 'Confirmed' => 'Confirmed',
            default => 'Payment Verified'
        },
        'Expired', 'Cancelled' => 'Canceled',
        'Rejected' => 'Rejected',
        default => $booking['payment_status']
    };
}

/**
 * Generate warna badge berdasarkan label status
 * Mengembalikan hex color code
 */
function order_status_color(array $booking): string
{
    $label = order_status_label($booking);

    return match ($label) {
        'Overdue' => '#dc2626',              // Red-600
        'Rented', 'Returned', 'Payment Verified' => '#16a34a',  // Green-600
        'Waiting Cash Verification' => '#d97706',  // Amber-600
        'Not Paid' => '#d97706',             // Amber-600
        'Waiting Verification', 'Confirmed' => '#6366f1',       // Indigo-600
        'Canceled', 'Rejected' => '#dc2626', // Red-600
        default => '#64748b'                 // Slate-500
    };
}

// 9. Definisi tabs untuk filtering (key => label display)
$tabs = [
    'all' => 'All',
    'not-paid' => 'Not paid',
    'pending' => 'Pending',
    'confirmed' => 'Confirmed',
    'shipped' => 'Shipped',
    'complete' => 'Complete',
    'canceled' => 'Canceled',
    'rejected' => 'Rejected'
];
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Order Status - NovaPS</title>
    <link rel="icon" type="image/svg+xml" href="/assets/img/favicon.svg">
    <!-- Preconnect Google Fonts untuk performa -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&family=Poppins:wght@600;700&display=swap" rel="stylesheet">
    <!-- Tailwind CSS via asset() helper untuk cache busting -->
    <link rel="stylesheet" href="<?= asset('/assets/css/tailwind.css') ?>">
    <!-- Session JS: cek login status, inject CSRF token ke header -->
    <script src="/assets/js/shared/session.js" data-require-login="/pages/login.php"></script>

    <!-- Inline style untuk [hidden] attribute support -->
    <style>
        [hidden] {
            display: none !important;
        }
    </style>

    <!-- SweetAlert2 Assets untuk popup/confirm -->
    <?php require __DIR__ . '/../../app/partials/popup-assets.php'; ?>

    <!-- Shared JS modules (defer = load after HTML parse) -->
    <script src="<?= asset('/assets/js/shared/navbar.js') ?>" defer></script>
    <!-- Custom JS untuk order status: tab filtering, countdown, cancel modal -->
    <script src="<?= asset('/assets/js/order-status.js') ?>" defer></script>
</head>

<body
    class="min-h-screen bg-slate-50 text-slate-800"
    data-logout-redirect="/index.php"
>
    <!-- Navbar customer -->
    <?php require __DIR__ . '/../../app/partials/navbar.php'; ?>

    <!-- Tab Navigation Section -->
    <section class="bg-white">
        <div class="wrap pt-5">

            <!-- Back button ke home -->
            <?php require __DIR__ . '/../../app/partials/back-button.php'; ?>

            <h1 class="mt-4 mb-5 font-display text-[32px] font-bold text-black">
                Order Status
            </h1>

            <!-- Tab List (role=tablist untuk accessibility) -->
            <div
                id="tabs"
                role="tablist"
                aria-label="Order Status"
                class="-mx-3 flex justify-between gap-2 overflow-x-auto"
            >
                <?php foreach ($tabs as $key => $label): ?>
                    <button
                        type="button"
                        role="tab"
                        data-tab="<?= order_status_escape($key) ?>"
                        aria-selected="<?= $key === 'all' ? 'true' : 'false' ?>"
                        tabindex="<?= $key === 'all' ? '0' : '-1' ?>"
                        class="tab"
                    >
                        <?= order_status_escape($label) ?>
                    </button>
                <?php endforeach; ?>
            </div>

        </div>
    </section>

    <main class="wrap py-8">

        <!-- Order List Grid -->
        <ul id="order-list" class="grid gap-5">

            <?php foreach ($bookings as $booking): ?>

                <?php
                // Extract common data untuk readability
                $code = $booking['booking_code'];
                $status = $booking['payment_status'];

                // URL untuk detail & payment
                $detailUrl =
                    '/pages/order-detail.php?order=' .
                    rawurlencode($code);

                $paymentUrl =
                    '/pages/payment.php?order=' .
                    rawurlencode($code);

                // Unit names untuk display (category: ps3/ps4)
                $unitNames = array_map(
                    static fn(array $item): string =>
                        $item['category'],
                    $booking['items']
                );

                // Unit descriptions: "PS4 Pro (3 day(s))"
                $unitDescriptions = array_map(
                    static fn(array $item): string =>
                        $item['device_name'] .
                        ' (' . $item['duration_days'] .
                        ' day(s))',
                    $booking['items']
                );
                ?>

                <li
                    data-order-card
                    data-status="<?= order_status_escape($booking['status']) ?>"
                    class="rounded-lg border border-slate-200 bg-white p-6"
                >
                    <div
                        class="flex flex-wrap items-start justify-between gap-x-4 gap-y-1"
                    >
                        <!-- Left: Order Info -->
                        <div class="min-w-0">

                            <!-- Unit names: "PS3 + PS4" -->
                            <p class="font-semibold text-black">
                                <?= order_status_escape(
                                    implode(' + ', $unitNames)
                                ) ?>
                            </p>

                            <!-- Unit descriptions + address -->
                            <p class="text-[13px] wrap-break-word text-slate-500">
                                <?= order_status_escape(
                                    implode(', ', $unitDescriptions)
                                ) ?>
                                · <?= order_status_escape($booking['address']) ?>
                            </p>

                            <!-- Schedule: Pre-order dengan tanggal atau Rent Now -->
                            <p class="text-[13px] font-medium text-indigo-600">
                                <?php if ($booking['scheduled_at'] !== null): ?>

                                    Pre-order ·
                                    <?= order_status_escape(
                                        (new DateTimeImmutable(
                                            $booking['scheduled_at']
                                        ))
                                        ->setTimezone(
                                            new DateTimeZone('Asia/Jakarta')
                                        )
                                        ->format('d M Y, H:i')
                                    ) ?> WIB

                                <?php else: ?>

                                    Rent Now

                                <?php endif; ?>
                            </p>

                            <!-- Order created date -->
                            <p class="text-[13px] text-slate-500">
                                <?= order_status_escape(
                                    (new DateTimeImmutable(
                                        $booking['created_at']
                                    ))
                                    ->setTimezone(
                                        new DateTimeZone('Asia/Jakarta')
                                    )
                                    ->format('d M Y, H:i')
                                ) ?>
                            </p>

                            <!-- Total cost -->
                            <p class="text-[13px] text-slate-500">
                                <?= order_status_money(
                                    $booking['total_cost']
                                ) ?>
                            </p>

                            <!-- Booking code (small) -->
                            <p class="text-xs text-slate-400">
                                <?= order_status_escape($code) ?>
                            </p>

                        </div>

                        <!-- Right: Countdown + Status Badge -->
                        <p class="flex items-center gap-3 text-[15px]">

                            <!-- Countdown timer untuk QRIS pending (15 menit) -->
                            <?php if (
                                $status === 'Pending' &&
                                $booking['payment']['seconds_left'] !== null
                            ): ?>

                                <span
                                    data-countdown
                                    data-seconds="<?= (int) $booking['payment']['seconds_left'] ?>"
                                    class="text-black tabular-nums"
                                ></span>

                            <?php endif; ?>

                            <!-- Status badge dengan warna dinamis -->
                            <span
                                style="color: <?= order_status_color($booking) ?>;"
                                class="font-medium"
                            >
                                <?= order_status_escape(
                                    order_status_label($booking)
                                ) ?>
                            </span>
                        </p>
                    </div>

                    <!-- Action Buttons -->
                    <div class="mt-3 flex flex-wrap justify-end gap-2">

                        <!-- Look Detail (selalu ada) -->
                        <a
                            href="<?= order_status_escape($detailUrl) ?>"
                            class="btn px-3 py-1 text-sm font-medium border-slate-800 bg-white text-slate-800 hover:bg-slate-800 hover:text-white"
                        >
                            Look Detail
                        </a>

                        <?php if ($status === 'Pending'): ?>

                            <!-- Cancel Order Button (trigger modal) -->
                            <button
                                type="button"
                                data-cancel-order
                                data-booking-code="<?= order_status_escape($code) ?>"
                                class="btn px-3 py-1 text-sm font-medium border-red-600 bg-white text-red-600 hover:bg-red-600 hover:text-white"
                            >
                                Cancel
                            </button>

                            <!-- Pay Now (hanya QRIS) -->
                            <?php if ($booking['payment_method'] === 'QRIS'): ?>
                                <a
                                    href="<?= order_status_escape($paymentUrl) ?>"
                                    class="btn btn-indigo px-3 py-1 text-sm font-medium"
                                >
                                    Pay Now
                                </a>
                            <?php endif; ?>

                        <?php elseif (
                            $status === 'Paid' &&
                            count($booking['rental_statuses']) > 0 &&
                            count(array_unique($booking['rental_statuses'])) === 1 &&
                            $booking['rental_statuses'][0] === 'Returned'
                        ): ?>

                            <!-- Order Again (jika semua unit returned) -->
                            <a
                                href="/pages/order-form.php"
                                class="btn btn-indigo px-3 py-1 text-sm font-medium"
                            >
                                Order Again
                            </a>

                        <?php endif; ?>

                    </div>
                </li>

            <?php endforeach; ?>

        </ul>

        <!-- Empty State (hidden jika ada booking) -->
        <div
            id="empty-state"
            class="flex flex-col items-center gap-4 pt-25 text-center"
            <?= count($bookings) > 0 ? 'hidden' : '' ?>
        >
            <p
                id="empty-message"
                aria-live="polite"
                class="text-2xl text-slate-500"
            >
                You haven't ordered anything yet
            </p>

            <a
                id="empty-cta"
                href="/pages/order-form.php"
                class="btn btn-indigo px-6.25 font-semibold"
            >
                Order Now
            </a>
        </div>

    </main>

    <!-- Cancellation Modal (hidden by default, shown via JS) -->
    <div
        id="cancelModal"
        role="dialog"
        aria-modal="true"
        aria-labelledby="cancelTitle"
        aria-hidden="true"
        class="group invisible fixed inset-0 z-50 grid place-items-center bg-slate-950/60 p-6 opacity-0 transition-all duration-200 data-open:visible data-open:opacity-100"
    >
        <div
            class="w-full max-w-105 rounded-xl bg-white px-7 pb-7 pt-8"
        >
            <h2 id="cancelTitle"
                class="font-display text-2xl font-bold">
                Cancel this order?
            </h2>

            <p class="mt-1 text-slate-500">
                Please provide a reason for cancellation.
                The reserved units will be released.
            </p>

            <!-- Quick Reason Buttons -->
            <div class="mt-4 flex flex-wrap gap-2">
                <?php foreach ([
                    'Changed my mind',
                    'Wrong unit or duration',
                    'Payment problem'
                ] as $reason): ?>
                    <button
                        type="button"
                        data-reason="<?= order_status_escape($reason) ?>"
                        class="cursor-pointer rounded-full border border-slate-300 px-3 py-1 text-xs text-slate-600"
                    >
                        <?= order_status_escape($reason) ?>
                    </button>
                <?php endforeach; ?>
            </div>

            <!-- Custom Reason Textarea -->
            <label
                for="cancelReason"
                class="mt-3 mb-0.5 block text-base"
            >
                Reason
            </label>

            <textarea
                id="cancelReason"
                rows="3"
                maxlength="200"
                placeholder="Write your reason here"
                class="field-input h-auto resize-none py-2"
            ></textarea>

            <p
                id="cancelError"
                role="alert"
                class="mt-1 text-sm text-red-600"
            ></p>

            <!-- Modal Actions -->
            <div class="mt-5 flex gap-3">
                <button
                    type="button"
                    id="keepOrder"
                    class="btn btn-ghost flex-1 px-0 py-2.75 text-base"
                >
                    Keep order
                </button>

                <button
                    type="button"
                    id="confirmCancel"
                    class="btn flex-1 bg-red-600 px-0 py-2.75 text-base text-white"
                >
                    Cancel order
                </button>
            </div>
        </div>
    </div>
</body>
</html>