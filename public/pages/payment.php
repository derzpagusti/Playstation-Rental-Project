<?php
/**
 * Halaman Payment Confirmation (QRIS) - NovaPS
 *
 * Menampilkan halaman pembayaran QRIS dengan countdown timer 15 menit.
 * Customer upload bukti pembayaran -> status jadi AwaitingVerification.
 *
 * Fitur utama:
 * - QRIS image display dengan amount
 * - Countdown timer real-time (15 menit dari created_at)
 * - Proof upload (JPG/PNG, max 2MB) dengan preview
 * - Order summary lengkap (items, subtotal, shipping, total)
 * - Cancel order modal dengan reason
 * - Send payment button (enabled saat proof uploaded)
 * - Auto-redirect jika status bukan Pending
 *
 * Alur:
 * 1. Bootstrap app (session, DB, helpers, auth middleware)
 * 2. require_customer_page() -> hanya customer login
 * 3. Validasi booking code (8 char uppercase alphanumeric)
 * 4. expire_unpaid_bookings() -> cleanup expired
 * 5. get_customer_booking() dengan ownership check
 * 6. Cek payment status: hanya Pending + QRIS yang bisa bayar
 * 7. Redirect ke order-detail jika sudah Paid/Expired/Cancelled
 * 8. Hitung isPayable (status Pending + QRIS + seconds_left > 0)
 * 9. Render QRIS + form upload + summary
 *
 * Keamanan:
 * - require_customer_page() memastikan hanya customer login
 * - Ownership check di get_customer_booking() (customer_id match session)
 * - Validasi format booking code (regex ^[A-Z0-9]{8}$)
 * - File upload validasi: type (JPG/PNG), size (2MB) - di JS & API
 * - Semua output di-escape via payment_escape() (XSS prevention)
 * - Cache-Control: private, no-store
 * - JSON data di script tag dengan JSON_HEX_TAG/AMP/APOS/QUOT + INVALID_UTF8_SUBSTITUTE
 * - CSRF token via session.js untuk API calls
 *
 * Database:
 * - expire_unpaid_bookings(): UPDATE bookings SET status='Expired' WHERE payment_status='Pending' AND expires_at < NOW()
 * - get_customer_booking(): Join bookings, customers, booking_items, devices, payments
 *   - Filter: booking_code + customer_id (dari session)
 *   - Return: booking_code, customer[], items[], payment{status, expires_at, seconds_left}, rental_subtotal, shipping_cost, total_cost, payment_method
 *
 * Helper Functions:
 * - payment_escape(): htmlspecialchars wrapper (ENT_QUOTES, UTF-8)
 * - payment_money(): Format Rp x.xxx (number_format 0 dec, comma dec_point, dot thousands_sep)
 *
 * Dependensi:
 * - app/includes/bootstrap.php: Inisialisasi app
 * - app/functions/bookings.php: expire_unpaid_bookings, get_customer_booking
 * - app/partials/navbar.php, back-button.php, popup-assets.php
 * - assets/css/tailwind.css: Styling
 * - assets/js/shared/session.js: Auth check & CSRF token
 * - assets/js/shared/navbar.js: Navbar interactions
 * - assets/js/payment.js: Countdown, file upload preview, send payment API, cancel modal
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
$currentPage = 'payment';
$showOrderButton = false;

// 6. Ambil & validasi booking code dari query string
// Format: 8 karakter uppercase alphanumeric (contoh: A1B2C3D4)
$rawCode = $_GET['order'] ?? null;

$bookingCode = is_string($rawCode)
    ? strtoupper(trim($rawCode))
    : '';

// Validasi format ketat - prevent injection & invalid lookup
if (!preg_match('/^[A-Z0-9]{8}$/', $bookingCode)) {
    http_response_code(400);
    exit('Invalid booking code.');
}

// 7. Expire unpaid bookings & ambil data booking dengan ownership check
try {
    // Cleanup booking yang sudah expired (otomatis update status)
    expire_unpaid_bookings($pdo);

    // Ambil booking dengan verifikasi ownership (customer_id match session)
    $booking = get_customer_booking(
        $pdo,
        (int) $auth['user_id'],  // customer_id dari session (sudah validated)
        $bookingCode
    );

    // Handle booking tidak ditemukan
    if ($booking === null) {
        http_response_code(404);
        exit('Booking not found.');
    }

} catch (Throwable $e) {
    error_log('Payment Page Error: ' . $e->getMessage());

    http_response_code(500);
    exit('Unable to load payment information.');
}

// 8. Redirect jika payment status bukan Pending (sudah Paid/Expired/Cancelled)
if ($booking['payment']['status'] !== 'Pending') {
    header('Location: /pages/order-detail.php?order=' . rawurlencode($bookingCode));
    exit;
}

// 9. Tentukan apakah bisa bayar (QRIS + Pending + ada waktu tersisa)
$isPayable =
    $booking['payment']['status'] === 'Pending'
    && $booking['payment_method'] === 'QRIS'
    && $booking['payment']['seconds_left'] !== null
    && $booking['payment']['seconds_left'] > 0;

// ==================== HELPER FUNCTIONS ====================

/**
 * Escape output untuk HTML (XSS prevention)
 * ENT_QUOTES: escape single & double quotes
 * UTF-8: encoding standar
 */
function payment_escape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

/**
 * Format uang Indonesia (Rp x.xxx)
 * number_format: decimal=0, dec_point=',', thousands_sep='.'
 */
function payment_money(float $amount): string
{
    return 'Rp' . number_format($amount, 0, ',', '.');
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title>Payment Confirmation - NovaPS</title>
    <link rel="icon" type="image/svg+xml" href="/assets/img/favicon.svg">
    <!-- Preconnect Google Fonts untuk performa -->
    <link rel="preconnect" href="https://fonts.googleapis.com" />
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&family=Poppins:wght@600;700&display=swap" rel="stylesheet"/>
    <!-- Tailwind CSS via asset() helper untuk cache busting -->
    <link rel="stylesheet" href="<?= asset('/assets/css/tailwind.css') ?>" />
    <!-- Session JS: cek login status, inject CSRF token ke header -->
    <script src="/assets/js/shared/session.js" data-require-login="/pages/login.php"></script>

    <!-- SweetAlert2 Assets untuk popup/confirm -->
    <?php require __DIR__ . '/../../app/partials/popup-assets.php'; ?>

    <!-- Shared JS modules (defer = load after HTML parse) -->
    <script src="<?= asset('/assets/js/shared/navbar.js') ?>" defer></script>
    <!-- Custom JS untuk payment: countdown, file upload preview, send payment API, cancel modal -->
    <script src="<?= asset('/assets/js/payment.js') ?>" defer></script>
</head>
<body
    class="min-h-screen bg-slate-50 text-slate-800"
    data-logout-redirect="/index.php"
>
    <!-- Navbar customer -->
    <?php require __DIR__ . '/../../app/partials/navbar.php'; ?>

    <main class="mx-auto w-4xl max-w-[calc(100%-2rem)] pt-5 pb-16">

        <!-- Back button ke order-status -->
        <?php require __DIR__ . '/../../app/partials/back-button.php'; ?>

        <h1
            class="my-6 text-center font-display text-[32px] font-bold text-black"
        >
            Payment Confirmation
        </h1>

        <div class="grid items-start gap-6 md:grid-cols-[412px_1fr]">
            <!-- Left Column: QRIS & Upload -->
            <section
                class="rounded-lg border border-slate-200 bg-white p-6 text-center"
            >
                <h2 class="font-display text-base font-bold text-black">Scan Qris</h2>

                <!-- Countdown Timer (15 menit) -->
                <p
                    id="countdown"
                    aria-live="off"
                    class="mt-5 font-display text-5xl font-bold text-black transition-colors duration-300"
                >
                    <?php
                        $seconds = $booking['payment']['seconds_left'] ?? 0;
                        echo $booking['payment']['expires_at'] === null
                            ? '--;--'
                            : sprintf('%02d:%02d', intdiv($seconds, 60), $seconds % 60);
                    ?>
                </p>

                <!-- Payment Status Label -->
                <p id="payment-status" class="mt-2 text-sm text-slate-500">
                    <?= payment_escape($booking['payment']['status']) ?>
                </p>

                <p class="mt-1 text-[11px] text-slate-400">
                    Please pay before time runs out
                </p>

                <!-- QRIS Image & Amount (hanya jika payable) -->
                <?php if ($isPayable): ?>
                <img
                    src="/assets/img/qris.png"
                    alt="QRIS payment code"
                    width="284"
                    height="480"
                    class="mx-auto mt-6 w-71.25 max-w-full"
                />
                <p
                    id="amount"
                    class="mt-4 font-display text-2xl font-bold text-black"
                > <?= payment_money($booking['total_cost']) ?></p>
                <p class="mx-auto mt-1 max-w-65 text-[11px] text-slate-400">
                    Open your e-wallet or banking app, scan the code, and then pay the
                    total amount.
                </p>
                <?php endif; ?>

                <!-- Proof of Payment Upload -->
                <div data-field class="group/field mt-5 text-left">
                    <label for="proof" class="mb-0.5 block text-base"
                        >Proof of Payment</label
                    >
                    <label
                        for="proof"
                        data-upload
                        class="group/upload relative grid h-24 cursor-pointer place-items-center overflow-hidden rounded-lg border-[1.5px] border-dashed border-slate-300 bg-white text-slate-300 transition-all duration-150 hover:border-indigo-500 hover:bg-indigo-50 hover:text-indigo-500 focus-within:ring-[3px] focus-within:ring-indigo-500/20 group-data-invalid/field:border-red-600 data-has-image:h-64"
                    >
                        <!-- Upload Icon (hidden jika ada image) -->
                        <svg
                            class="group-data-has-image/upload:hidden"
                            width="28"
                            height="28"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="1.5"
                            stroke-linecap="round"
                            stroke-linejoin="round"
                            aria-hidden="true"
                        >
                            <rect x="3" y="4" width="18" height="16" rx="2" />
                            <circle cx="9" cy="10" r="1.5" />
                            <path d="m21 16-5-5-9 9" />
                        </svg>
                        <!-- Image Preview (hidden by default) -->
                        <img
                            alt="Proof of payment preview"
                            class="hidden size-full object-contain group-data-has-image/upload:block"
                        />
                        <!-- Hidden File Input -->
                        <input
                            type="file"
                            id="proof"
                            name="payment_proof"
                            accept="image/jpeg,image/png"
                            <?= !$isPayable ? 'disabled' : '' ?>
                            class="absolute inset-0 cursor-pointer opacity-0"
                        />
                    </label>
                    <p class="mt-0.5 text-[10px] text-slate-400">
                        Upload JPG or PNG, maximum 2 MB.
                    </p>
                    <p
                        data-error
                        role="alert"
                        class="mt-0.5 text-[11px] text-red-600 empty:hidden"
                    ></p>
                </div>
            </section>

            <!-- Right Column: Order Summary -->
            <section class="rounded-lg border border-slate-200 bg-white p-6">
                <h2 class="font-display text-base font-bold text-black mb-3">
                    Order Summary
                </h2>
                <div id="summary-rows">

                    <!-- Booking Code -->
                    <div class="flex justify-between gap-4 py-0.5 text-base">
                        <span>Booking Code</span>
                        <span class="text-right">
                            <?= payment_escape($booking['booking_code']) ?>
                        </span>
                    </div>

                    <!-- Customer Name -->
                    <div class="flex justify-between gap-4 py-0.5 text-base">
                        <span>Customer</span>
                        <span class="text-right wrap-break-word">
                            <?= payment_escape($booking['customer']['full_name']) ?>
                        </span>
                    </div>

                    <!-- Address -->
                    <div class="flex justify-between gap-4 py-0.5 text-base">
                        <span>Address</span>
                        <span class="text-right wrap-break-word">
                            <?= payment_escape($booking['customer']['address']) ?>
                        </span>
                    </div>

                    <!-- Items Loop -->
                    <?php foreach ($booking['items'] as $index => $item): ?>

                        <div class="my-1.5 border-t border-slate-300"></div>

                        <!-- Unit Category -->
                        <div class="flex justify-between gap-4 py-0.5 text-base">
                            <span>Unit #<?= $index + 1 ?></span>
                            <span class="text-right">
                                <?= payment_escape($item['category']) ?>
                            </span>
                        </div>

                        <!-- Duration -->
                        <div class="flex justify-between gap-4 py-0.5 text-base">
                            <span>Duration</span>
                            <span>
                                <?= $item['duration_days'] ?>
                                <?= $item['duration_days'] === 1 ? 'day' : 'days' ?>
                            </span>
                        </div>

                        <!-- Price -->
                        <div class="flex justify-between gap-4 py-0.5 text-base">
                            <span>Price</span>
                            <span>
                                <?= payment_money($item['total_cost']) ?>
                            </span>
                        </div>

                    <?php endforeach; ?>

                    <div class="my-1.5 border-t border-slate-300"></div>

                    <!-- Rental Subtotal -->
                    <div class="flex justify-between gap-4 py-0.5 text-base">
                        <span>Rental Subtotal</span>

                        <span>
                            <?= payment_money($booking['rental_subtotal']) ?>
                        </span>
                    </div>

                    <!-- Shipping Cost -->
                    <div class="flex justify-between gap-4 py-0.5 text-base">
                        <span>Shipping Cost</span>

                        <span>
                            <?= payment_money($booking['shipping_cost']) ?>
                        </span>
                    </div>

                    <div class="my-1.5 border-t border-slate-300"></div>

                    <!-- Total Payment -->
                    <div class="flex justify-between gap-4 pt-1.5 font-display font-bold text-black">
                        <span>Total Payment</span>
                        <span>
                            <?= payment_money($booking['total_cost']) ?>
                        </span>
                    </div>

                </div>
            </section>
        </div>

        <!-- Action Buttons -->
        <div class="mt-6 flex items-center justify-between">
            <button
                type="button"
                id="cancel-btn"
                class="btn border-2 border-red-600 bg-white px-6.25 py-2.5 text-base font-semibold text-red-600 hover:bg-red-600 hover:text-white"
            >
                Cancel Order
            </button>
            <button
                type="button"
                id="send-btn"
                disabled
                class="btn btn-indigo px-6 py-2.5 text-base font-semibold"
            >
                Send payment
            </button>
        </div>
    </main>

    <!-- Cancel Reason Modal (hidden by default, shown via JS) -->
    <div
        id="cancelModal"
        role="dialog"
        aria-modal="true"
        aria-labelledby="cancelTitle"
        aria-hidden="true"
        class="group invisible fixed inset-0 z-50 grid place-items-center bg-slate-950/60 p-6 opacity-0 transition-all duration-200 data-open:visible data-open:opacity-100"
    >
        <div
            class="w-full max-w-105 translate-y-4 scale-95 rounded-xl bg-white px-7 pb-7 pt-8 transition-transform duration-300 ease-[cubic-bezier(.2,.9,.3,1.2)] group-data-open:translate-y-0 group-data-open:scale-100"
        >
            <h2 id="cancelTitle" class="font-display text-2xl font-bold">
                Cancel this order?
            </h2>
            <p class="mt-1 text-slate-500">
                Please tell us why you want to cancel. The unit will go back to stock.
            </p>
            <!-- Quick Reason Buttons -->
            <div class="mt-4 flex flex-wrap gap-2">
                <button
                    type="button"
                    data-reason="Changed my mind"
                    class="cursor-pointer rounded-full border border-slate-300 px-3 py-1 text-xs text-slate-600 transition-all duration-150 hover:-translate-y-0.5 hover:border-indigo-500 hover:text-indigo-600 active:scale-95"
                >
                    Changed my mind
                </button>
                <button
                    type="button"
                    data-reason="Wrong unit or duration"
                    class="cursor-pointer rounded-full border border-slate-300 px-3 py-1 text-xs text-slate-600 transition-all duration-150 hover:-translate-y-0.5 hover:border-indigo-500 hover:text-indigo-600 active:scale-95"
                >
                    Wrong unit or duration
                </button>
                <button
                    type="button"
                    data-reason="Payment problem"
                    class="cursor-pointer rounded-full border border-slate-300 px-3 py-1 text-xs text-slate-600 transition-all duration-150 hover:-translate-y-0.5 hover:border-indigo-500 hover:text-indigo-600 active:scale-95"
                >
                    Payment problem
                </button>
            </div>
            <!-- Custom Reason Textarea -->
            <div data-field class="group/field mt-3">
                <label for="reason" class="mb-0.5 block text-base">Reason</label>
                <textarea
                    id="reason"
                    rows="3"
                    maxlength="200"
                    placeholder="Write your reason here"
                    class="field-input h-auto resize-none py-2"
                ></textarea>
                <p
                    data-error
                    role="alert"
                    class="mt-0.5 text-[11px] text-red-600 empty:hidden"
                ></p>
            </div>
            <!-- Modal Actions -->
            <div class="mt-5 flex gap-3">
                <button
                    type="button"
                    data-close
                    class="btn btn-ghost flex-1 px-0 py-2.75 text-base"
                >
                    Keep order
                </button>
                <button
                    type="button"
                    id="confirm-cancel"
                    class="btn flex-1 bg-red-600 px-0 py-2.75 text-base text-white"
                >
                    Cancel order
                </button>
            </div>
        </div>
    </div>

    <!-- Initial Data untuk JavaScript (JSON dengan safe encoding) -->
    <!-- JSON_HEX_TAG: escape < > -->
    <!-- JSON_HEX_AMP: escape & -->
    <!-- JSON_HEX_APOS: escape ' -->
    <!-- JSON_HEX_QUOT: escape " -->
    <!-- JSON_INVALID_UTF8_SUBSTITUTE: replace invalid UTF-8 -->
    <script type="application/json" id="initial-payment-data">
        <?= json_encode(
            [
                'booking_code' => $booking['booking_code'],
                'payment' => $booking['payment'],
                'is_payable' => $isPayable
            ],
            JSON_HEX_TAG |
            JSON_HEX_AMP |
            JSON_HEX_APOS |
            JSON_HEX_QUOT |
            JSON_INVALID_UTF8_SUBSTITUTE
        ) ?>
    </script>
</body>
</html>