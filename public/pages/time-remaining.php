<?php
/**
 * Halaman Time Remaining Status - NovaPS
 *
 * Menampilkan dashboard rental aktif customer dengan countdown timer real-time.
 * Mendukung tab filtering: All, 4 Hours, 1 Hour, Overdue, Returned.
 * Fitur rental extension (perpanjangan) dengan payment QRIS 5 menit.
 *
 * Fitur utama:
 * - Tab filtering berdasarkan status rental (time remaining)
 * - Real-time countdown timer per rental (via JS + server timestamp)
 * - Progress bar visual untuk rental time remaining
 * - Late fee display (Rp10.000/jam keterlambatan)
 * - Extension system:
 *   - Request extension (max total 7 hari)
 *   - Payment QRIS dengan 5 menit deadline
 *   - Upload bukti pembayaran
 *   - History extension dengan status & payment proof
 * - Action buttons dinamis per status:
 *   - Rented + not overdue + < 7 days: Extend Rental
 *   - PendingPayment extension: Complete Extend Payment
 *   - AwaitingVerification: Show status badge
 *   - Returned: Order Again
 *   - All: Look Detail
 * - Empty state dengan CTA ke order-status atau order-form
 *
 * Alur:
 * 1. Bootstrap app (session, DB, helpers, auth middleware)
 * 2. require_customer_page() -> hanya customer login
 * 3. expire_unpaid_bookings() -> cleanup booking expired
 * 4. mark_overdue() -> update rental status jadi Overdue
 * 5. get_customer_rentals() -> ambil rental aktif + history customer
 * 6. Expire extension pending payment > 5 menit (UPDATE rental_extension)
 * 7. Fetch extension history (semua rental_extension customer)
 * 8. Categorize active extensions (PendingPayment, AwaitingVerification)
 * 9. Cek hasAnyOrders untuk empty state CTA
 * 10. Generate server timestamp untuk sync countdown client-side
 * 11. Render tabs + rental cards dengan helper functions
 *
 * Keamanan:
 * - require_customer_page() memastikan hanya customer login
 * - Ownership check di get_customer_rentals() & extension queries (customer_id match session)
 * - Semua output di-escape via rental_escape() (XSS prevention)
 * - Cache-Control: private, no-store
 * - Extension payment proof akses via API terpisah (extension-proof.php) dengan auth
 * - File upload validasi: type (JPG/PNG), size (2MB) - di JS & API
 * - CSRF token via session.js untuk API calls
 *
 * Database:
 * - expire_unpaid_bookings(): UPDATE bookings SET status='Expired' WHERE payment_status='Pending' AND expires_at < NOW()
 * - mark_overdue(): UPDATE rental SET status='Overdue' WHERE end_time < NOW() AND status='Rented'
 * - get_customer_rentals(): Complex query join rentals, bookings, booking_items, devices, customers, payments
 *   - Filter: customer_id dari session
 *   - Return: rental_id, booking_code, device_name, category, duration_days, address, rental_status, end_time, end_timestamp, total_cost, price_per_day, late_fee, late_fee_paid_at, returned_at, returned_late
 * - Extension expire query: UPDATE rental_extension SET status='Expired' FROM rental JOIN booking WHERE b.customer_id = ? AND e.status='PendingPayment' AND e.created_at + 5min <= NOW()
 * - Extension history query: SELECT dari rental_extension JOIN rental JOIN booking WHERE b.customer_id = ? ORDER BY created_at DESC
 *   - Return: extension_id, rental_id, extra_days, status, created_at, reviewed_at, has_proof
 *
 * Helper Functions:
 * - rental_escape(): htmlspecialchars wrapper (ENT_QUOTES, UTF-8) dengan null coalescing
 * - rental_money(): Format Rp x.xxx (number_format 0 dec, comma dec_point, dot thousands_sep)
 * - rental_date(): Format tanggal ke Asia/Jakarta (WIB), return '—' jika null
 *
 * Tab Logic (data-status di rental card):
 * - 'all': semua rental
 * - '4-hours': remaining <= 14400 detik (4 jam) & not returned & not overdue
 * - '1-hour': remaining <= 3600 detik (1 jam) & not returned & not overdue
 * - 'overdue': status Overdue ATAU remaining === 0
 * - 'returned': status Returned
 *
 * Color Logic untuk countdown & progress bar:
 * - Returned: Green (#16a34a)
 * - Overdue: Red (#dc2626)
 * - <= 1 jam: Orange (#f97316)
 * - <= 4 jam: Amber (#d97706)
 * - Normal: Green (#16a34a)
 *
 * Extension Status Mapping:
 * - PendingPayment -> 'Waiting for Payment' (class 'pending')
 * - AwaitingVerification -> 'Awaiting Verification' (class 'review')
 * - Approved -> 'Approved' (class 'approved')
 * - Rejected -> 'Rejected' (class 'rejected')
 * - Expired -> 'Expired' (class 'expired')
 *
 * Dependensi:
 * - app/includes/bootstrap.php: Inisialisasi app
 * - app/functions/bookings.php: expire_unpaid_bookings, mark_overdue, get_customer_rentals
 * - app/partials/navbar.php, back-button.php, popup-assets.php
 * - assets/css/tailwind.css: Styling
 * - assets/js/shared/session.js: Auth check & CSRF
 * - assets/js/shared/navbar.js: Navbar interactions
 * - assets/js/time-remaining.js: Tab filtering, countdown sync, progress bar update
 * - assets/js/customer-extend.js: Extension modal, payment flow, file upload
 *
 * @package NovaPS\Pages
 * @version 1.0
 */

declare(strict_types=1);

// 1. Load bootstrap aplikasi (config, DB connection, session, helpers, auth middleware, CORS)
require_once __DIR__ . '/../../app/includes/bootstrap.php';

// 2. Load fungsi booking/rental yang dibutuhkan
require_once __DIR__ . '/../../app/functions/bookings.php';

// 3. Middleware auth: hanya customer yang login bisa akses halaman ini
// Redirect ke /pages/login.php jika belum login atau role bukan customer
$auth = require_customer_page();

// 4. Security header - mencegah caching data sensitif
header('Cache-Control: private, no-store');

// 5. Variabel untuk partial navbar
$currentPage = 'time-remaining';
$showOrderButton = true;

try {
    // 6. Expire booking unpaid yang sudah lewat deadline (otomatis cleanup)
    expire_unpaid_bookings($pdo);

    // 7. Mark rental overdue (update status rental jadi Overdue jika lewat end_time)
    mark_overdue($pdo);

    // 8. Ambil rental customer (include booking info, device, payment, late fee)
    $rentals = get_customer_rentals(
        $pdo,
        (int) $auth['user_id']  // customer_id dari session (sudah validated)
    );

    // 9. Expire extension pending payment yang sudah lewat 5 menit
    // UPDATE rental_extension SET status='Expired' WHERE status='PendingPayment' AND created_at + 5min <= NOW()
    $expireExtensions = $pdo->prepare(
        "UPDATE rental_extension e
        SET status = 'Expired'
        FROM rental r
        JOIN booking b
        ON b.booking_id = r.booking_id
        WHERE e.rental_id = r.rental_id
        AND b.customer_id = :customer_id
        AND e.status = 'PendingPayment'
        AND e.created_at + INTERVAL '5 minutes'
            <= clock_timestamp()"
    );

    $expireExtensions->execute([
        'customer_id' => (int) $auth['user_id']
    ]);

    // 10. Ambil seluruh riwayat extension (termasuk yang sudah lama/approved/rejected/expired)
    $extensionStmt = $pdo->prepare(
        "SELECT
            e.extension_id,
            e.rental_id,
            e.extra_days,
            e.status,
            e.created_at,
            e.reviewed_at,
            (e.payment_proof_url IS NOT NULL) AS has_proof
        FROM rental_extension e
        JOIN rental r
        ON r.rental_id = e.rental_id
        JOIN booking b
        ON b.booking_id = r.booking_id
        WHERE b.customer_id = :customer_id
        ORDER BY e.created_at DESC, e.extension_id DESC"
    );

    $extensionStmt->execute([
        'customer_id' => (int) $auth['user_id']
    ]);

    // 11. Categorize extensions: active (untuk UI buttons) & history (untuk display)
    $activeExtensions = [];
    $extensionHistory = [];

    foreach ($extensionStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $rentalId = (int) $row['rental_id'];

        // Normalisasi nilai boolean dari PostgreSQL (bisa true/1/'1'/'t'/'true')
        $row['has_proof'] = in_array(
            $row['has_proof'],
            [true, 1, '1', 't', 'true'],
            true
        );

        // Simpan ke history per rental_id
        $extensionHistory[$rentalId][] = $row;

        // Track active extension (PendingPayment atau AwaitingVerification) untuk UI buttons
        // Hanya ambil yang pertama (terbaru karena ORDER BY created_at DESC)
        if (!isset($activeExtensions[$rentalId]) && in_array($row['status'], ['PendingPayment', 'AwaitingVerification'], true)) {
            $activeExtensions[$rentalId] = $row;
        }
    }

    // 12. Cek apakah customer punya order pernah (untuk empty state CTA)
    $hasAnyOrders = !empty(
        get_customer_bookings($pdo, (int) $auth['user_id'])
    );

    // 13. Server timestamp untuk sync countdown client-side
    // Digunakan oleh time-remaining.js untuk menghitung remaining time real-time
    $serverTimestamp = time();

} catch (Throwable $e) {
    error_log(
        'Time Remaining SSR Error: ' . $e->getMessage()
    );

    http_response_code(500);
    exit('Unable to load rental information.');
}

// ==================== HELPER FUNCTIONS ====================

/**
 * Escape output untuk HTML (XSS prevention)
 * ENT_QUOTES: escape single & double quotes
 * UTF-8: encoding standar
 * Null coalescing: handle null values safely
 */
function rental_escape(mixed $value): string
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
function rental_money(float $amount): string
{
    return 'Rp' . number_format($amount, 0, ',', '.');
}

/**
 * Format tanggal ke timezone Asia/Jakarta (WIB)
 * Return '—' jika null
 */
function rental_date(?string $value): string
{
    if ($value === null) {
        return '—';
    }

    return (new DateTimeImmutable($value))
        ->setTimezone(new DateTimeZone('Asia/Jakarta'))
        ->format('d M Y, H:i');
}

// 14. Definisi tabs untuk filtering (key => label display)
// Logic filtering di time-remaining.js berdasarkan data-status & data-end
$tabs = [
    'all' => 'All',
    '4-hours' => '4 Hours',
    '1-hour' => '1 Hour',
    'overdue' => 'Overdue',
    'returned' => 'Returned',
];
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport"
          content="width=device-width, initial-scale=1">

    <title>Time Remaining Status - NovaPS</title>
    <link rel="icon" type="image/svg+xml" href="/assets/img/favicon.svg">
    <!-- Preconnect Google Fonts untuk performa -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&family=Poppins:wght@600;700&display=swap" rel="stylesheet">
    <!-- Tailwind CSS via asset() helper untuk cache busting -->
    <link rel="stylesheet" href="<?= asset('/assets/css/tailwind.css') ?>">
    <!-- Session JS: cek login status, inject CSRF token ke header -->
    <script src="/assets/js/shared/session.js" data-require-login="/pages/login.php"></script>

    <!-- SweetAlert2 Assets untuk popup/confirm -->
    <?php require __DIR__ . '/../../app/partials/popup-assets.php'; ?>

    <!-- Shared JS modules (defer = load after HTML parse) -->
    <script src="<?= asset('/assets/js/shared/navbar.js') ?>" defer></script>
    <!-- Custom JS untuk time-remaining: tab filtering, countdown sync, progress bar update -->
    <script src="<?= asset('/assets/js/time-remaining.js') ?>" defer></script>
    <!-- Custom JS untuk customer extension: modal, payment flow, file upload -->
    <script src="<?= asset('/assets/js/customer-extend.js') ?>" defer></script>
</head>

<body
    class="min-h-screen bg-slate-50 text-slate-800"
    data-logout-redirect="/index.php"
    <!-- Server timestamp untuk sync countdown client-side -->
    data-server-timestamp="<?= $serverTimestamp ?>"
>

<!-- Navbar customer -->
<?php require __DIR__ . '/../../app/partials/navbar.php'; ?>

<!-- Tab Navigation Section -->
<section class="bg-white">
    <div class="wrap pt-5">

        <!-- Back button ke home -->
        <?php require __DIR__ . '/../../app/partials/back-button.php'; ?>

        <h1
            class="mt-4 mb-5 font-display text-[32px] font-bold text-black"
        >
            Time Remaining Status
        </h1>

        <!-- Tab List (role=tablist untuk accessibility) -->
        <div
            id="tabs"
            role="tablist"
            aria-label="Time Remaining Status"
            class="-mx-3 flex justify-between gap-2 overflow-x-auto"
        >
            <?php foreach ($tabs as $key => $label): ?>
                <button
                    type="button"
                    role="tab"
                    data-tab="<?= rental_escape($key) ?>"
                    aria-selected="<?= $key === 'all' ? 'true' : 'false' ?>"
                    tabindex="<?= $key === 'all' ? '0' : '-1' ?>"
                    class="tab"
                >
                    <?= rental_escape($label) ?>
                </button>
            <?php endforeach; ?>
        </div>

    </div>
</section>

<main class="wrap py-8">

    <!-- Rental List Grid -->
    <ul id="rental-list" class="grid gap-5">

        <?php foreach ($rentals as $rental): ?>

            <?php
            // Extract common data untuk readability
            $status = $rental['rental_status'];
            $returned = $status === 'Returned';

            // URL untuk detail order
            $detailUrl =
                '/pages/order-detail.php?order=' .
                rawurlencode($rental['booking_code']);

            // Hitung remaining seconds dari server timestamp
            $remaining = max(
                0,
                $rental['end_timestamp'] - $serverTimestamp
            );

            // Total durasi rental dalam detik (duration_days * 86400)
            $totalSeconds = (int) $rental['duration_days'] * 86400;

            // Persentase progress bar (0-100%)
            $remainingPercent = $totalSeconds > 0 ? max(0, min(100, ($remaining / $totalSeconds) * 100)) : 0;

            // Cek overdue: not returned DAN (status Overdue ATAU remaining === 0)
            $overdue = !$returned &&
                ($status === 'Overdue' || $remaining === 0);

            // Tentukan warna awal berdasarkan status & remaining time
            // Returned: Green, Overdue: Red, <=1hr: Orange, <=4hr: Amber, Normal: Green
            $initialColor = $returned
                ? '#16a34a'
                : ($overdue
                    ? '#dc2626'
                    : ($remaining <= 3600
                        ? '#f97316'
                        : ($remaining <= 14400
                            ? '#d97706'
                            : '#16a34a')));
            ?>

            <li
                data-rental-card
                data-status="<?= rental_escape($status) ?>"
                data-end="<?= (int) $rental['end_timestamp'] ?>"
                data-duration="<?= $totalSeconds ?>"
                class="rounded-lg border border-slate-200 bg-white p-6"
            >
                <div
                    class="flex flex-wrap items-start justify-between gap-x-4 gap-y-1"
                >
                    <!-- Left: Rental Info -->
                    <div class="min-w-0">

                        <!-- Device Name -->
                        <p class="font-semibold text-black">
                            <?= rental_escape($rental['device_name']) ?>
                        </p>

                        <!-- Category + Duration + Address -->
                        <p class="text-[13px] wrap-break-word text-slate-500">
                            <?= rental_escape($rental['category']) ?>
                            (<?= $rental['duration_days'] ?> day(s))
                            · <?= rental_escape($rental['address']) ?>
                        </p>

                        <!-- Return Date / Returned Date -->
                        <p class="text-[13px] text-slate-500">
                            <?php if ($returned): ?>
                                Returned:
                                <?= rental_date($rental['returned_at']) ?>
                            <?php else: ?>
                                Return before:
                                <?= rental_date($rental['end_time']) ?>
                            <?php endif; ?>
                        </p>

                        <!-- Total Cost -->
                        <p class="text-[13px] text-slate-500">
                            Total <?= rental_money($rental['total_cost']) ?>
                        </p>

                        <!-- Late Fee Section (hidden jika <= 0) -->
                        <div
                            class="mt-2"
                            data-late-fee
                            <?= $rental['late_fee'] <= 0 ? 'hidden' : '' ?>
                        >
                            <p class="text-sm font-semibold text-red-600">
                                Late Fee:
                                <span data-late-fee-amount>
                                    <?= rental_money($rental['late_fee']) ?>
                                </span>
                            </p>

                            <?php if ($rental['late_fee_paid_at'] !== null): ?>

                                <p class="text-xs text-green-600">
                                    Late fee paid
                                </p>

                            <?php else: ?>

                                <p class="text-xs text-red-500">
                                    Late fee unpaid
                                </p>

                            <?php endif; ?>

                            <p class="mt-1 text-xs text-slate-500">
                                Rp10.000 per completed hour of delay.
                            </p>
                        </div>

                        <!-- Booking Code (small) -->
                        <p class="text-[12px] text-slate-400">
                            Booking:
                            <?= rental_escape($rental['booking_code']) ?>
                        </p>

                    </div>

                    <!-- Right: Countdown Clock / Status Badge -->
                    <div class="text-right">
                        <?php if ($returned): ?>
                            <!-- Returned Status -->
                            <span class="font-medium text-green-600">
                                Returned
                            </span>

                            <?php if ($rental['returned_late']): ?>
                                <p class="text-xs text-red-600">
                                    Returned late
                                </p>
                            <?php endif; ?>

                        <?php else: ?>
                            <!-- Live Countdown Clock (di-update oleh time-remaining.js) -->
                            <span
                                data-rental-clock
                                class="inline-block rounded-md px-2.5 py-0.5 text-[15px] text-white tabular-nums"
                                style="background-color: <?= $initialColor ?>;"
                            >
                                <?php if ($overdue): ?>
                                    <!-- Overdue: tampilkan negative time (sudah lewat) -->
                                    -<?= sprintf('%02d:%02d:%02d',
                                            intdiv(max(0, $serverTimestamp - $rental['end_timestamp']), 3600),
                                            intdiv(max(0, $serverTimestamp - $rental['end_timestamp']) % 3600, 60),
                                            max(0, $serverTimestamp - $rental['end_timestamp']) % 60
                                    )?>
                                <?php else: ?>
                                    Calculating...
                                <?php endif; ?>
                            </span>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Progress Bar (hanya untuk rental aktif, bukan returned) -->
                <?php if (!$returned): ?>
                    <div
                        class="rental-progress <?= $overdue ? 'is-overdue' : '' ?>"
                        data-rental-progress
                    >
                        <div class="rental-progress-header">

                            <span>Rental Time Remaining</span>

                            <span
                                data-progress-percent
                                class="rental-progress-percent"
                                style="color: <?= $initialColor ?>;"
                            >
                                <?= $overdue ? 0 : (int) ceil($remainingPercent) ?>%
                            </span>

                        </div>

                        <div
                            class="rental-progress-track"
                            data-progress-track
                            role="progressbar"
                            aria-label="Rental time remaining"
                            aria-valuemin="0"
                            aria-valuemax="100"
                            aria-valuenow="<?= $overdue ? 0 : (int) ceil($remainingPercent) ?>"
                        >
                            <div
                                class="rental-progress-fill"
                                data-progress-fill
                                style="
                                    width: <?= $overdue ? 0 : round($remainingPercent, 4) ?>%;
                                    background-color: <?= $initialColor ?>;"
                            ></div>
                        </div>

                        <div class="rental-progress-footer">

                            <span data-progress-message>
                                <?= $overdue
                                    ? 'Return deadline exceeded'
                                    : 'Rental in progress' ?>
                            </span>

                            <span>
                                <?= (int) $rental['duration_days'] ?> day(s) total
                            </span>

                        </div>
                    </div>

                <?php endif; ?>

                <!-- Action Buttons -->
                <div class="mt-3 flex flex-wrap justify-end gap-2">

                    <?php
                        // Cek active extension untuk rental ini
                        $extension = $activeExtensions[(int) $rental['rental_id']] ?? null;

                        // Bisa extend jika: status Rented + not overdue + total duration < 7 hari
                        $canExtend = $status === 'Rented'
                            && !$overdue
                            && $rental['duration_days'] < 7;
                    ?>

                    <?php if ($extension !== null): ?>
                        <!-- Ada active extension (PendingPayment atau AwaitingVerification) -->
                        <?php if ($extension['status'] === 'PendingPayment'): ?>
                            <!-- Butuh bayar extension (QRIS 5 menit) -->
                            <button
                                type="button"
                                class="btn btn-indigo px-3 py-1 text-sm font-medium"
                                data-extend-open
                                data-extension-id="<?= (int) $extension['extension_id'] ?>"
                                data-extra-days="<?= (int) $extension['extra_days'] ?>"
                                data-created-at="<?= rental_escape((new DateTimeImmutable($extension['created_at']))->format(DATE_ATOM)) ?>"
                                data-rental-id="<?= (int) $rental['rental_id'] ?>"
                                data-device="<?= rental_escape($rental['device_name']) ?>"
                                data-price="<?= rental_escape($rental['price_per_day']) ?>"
                                data-max-days="<?= 7 - (int) $rental['duration_days'] ?>"
                            >Complete Extend Payment
                            </button>
                        <?php else: ?>
                            <!-- AwaitingVerification: tunjukkan status badge -->
                            <span class="text-sm font-semibold text-amber-700">
                                Extend Awaiting Verification
                            </span>
                        <?php endif; ?>

                    <?php elseif ($canExtend): ?>
                        <!-- Bisa request extend baru -->
                        <button
                            type="button"
                            class="btn btn-indigo px-3 py-1 text-sm font-medium"
                            data-extend-open
                            data-rental-id="<?= (int) $rental['rental_id'] ?>"
                            data-device="<?= rental_escape($rental['device_name']) ?>"
                            data-price="<?= rental_escape($rental['price_per_day']) ?>"
                            data-max-days="<?= 7 - (int) $rental['duration_days'] ?>"
                        >Extend Rental
                        </button>
                    <?php endif; ?>

                    <!-- Look Detail (selalu ada) -->
                    <a
                        href="<?= rental_escape($detailUrl) ?>"
                        class="btn px-3 py-1 text-sm font-medium border-slate-800 bg-white text-slate-800 hover:bg-slate-800 hover:text-white"
                    >
                        Look Detail
                    </a>

                    <?php if ($returned): ?>
                        <!-- Order Again (jika returned) -->
                        <a
                            href="/pages/order-form.php?unit=<?= rawurlencode(
                                strtolower($rental['category'])
                            ) ?>"
                            class="btn btn-indigo px-3 py-1 text-sm font-medium"
                        >
                            Order Again
                        </a>
                    <?php endif; ?>
                </div>

                <!-- Extension History Section (collapsible details) -->
                <?php
                $history = $extensionHistory[
                    (int) $rental['rental_id']
                ] ?? [];

                // Mapping extension status -> label display
                $extensionLabels = [
                    'PendingPayment' => 'Waiting for Payment',
                    'AwaitingVerification' => 'Awaiting Verification',
                    'Approved' => 'Approved',
                    'Rejected' => 'Rejected',
                    'Expired' => 'Expired'
                ];

                // Mapping extension status -> CSS class untuk badge
                $extensionClasses = [
                    'PendingPayment' => 'pending',
                    'AwaitingVerification' => 'review',
                    'Approved' => 'approved',
                    'Rejected' => 'rejected',
                    'Expired' => 'expired'
                ];
                ?>

                <?php if ($history !== []): ?>
                    <details class="extension-history">
                        <summary class="extension-history-toggle">
                            <span>
                                Extend History
                                <span class="extension-history-count">
                                    <?= count($history) ?>
                                </span>
                            </span>
                            <span class="extension-history-chevron"
                                aria-hidden="true">⌄</span>
                        </summary>

                        <div class="extension-history-list">
                            <?php foreach ($history as $item): ?>
                                <?php
                                $extensionId = (int) $item['extension_id'];
                                $extensionStatus = (string) $item['status'];

                                $statusLabel =
                                    $extensionLabels[$extensionStatus]
                                    ?? $extensionStatus;

                                $statusClass =
                                    $extensionClasses[$extensionStatus]
                                    ?? 'pending';
                                ?>

                                <article class="extension-history-item">
                                    <div class="extension-history-top">
                                        <div>
                                            <p class="extension-history-days">
                                                +<?= (int) $item['extra_days'] ?>
                                                day(s)
                                            </p>

                                            <p class="extension-history-date">
                                                Requested:
                                                <?= rental_escape(
                                                    rental_date($item['created_at'])
                                                ) ?>
                                            </p>
                                        </div>

                                        <span class="extension-history-status <?= rental_escape($statusClass) ?>">
                                            <?= rental_escape($statusLabel) ?>
                                        </span>
                                    </div>

                                    <?php if ($item['reviewed_at'] !== null): ?>
                                        <p class="extension-history-date">
                                            Reviewed:
                                            <?= rental_escape(
                                                rental_date($item['reviewed_at'])
                                            ) ?>
                                        </p>
                                    <?php endif; ?>

                                    <!-- Status Message berdasarkan extension status -->
                                    <?php if ($extensionStatus === 'Approved'): ?>
                                        <p class="extension-history-message">
                                            Rental extension approved.
                                            Your rental duration has been updated.
                                        </p>
                                    <?php elseif ($extensionStatus === 'Rejected'): ?>
                                        <p class="extension-history-message">
                                            This extension request was rejected
                                            by admin.
                                        </p>
                                    <?php elseif ($extensionStatus === 'Expired'): ?>
                                        <p class="extension-history-message">
                                            Payment deadline expired.
                                            No extra rental duration was added.
                                        </p>
                                    <?php elseif ($extensionStatus === 'PendingPayment'): ?>
                                        <p class="extension-history-message">
                                            Complete payment before the
                                            five-minute deadline.
                                        </p>
                                    <?php else: ?>
                                        <p class="extension-history-message">
                                            Your payment proof is waiting
                                            for admin verification.
                                        </p>
                                    <?php endif; ?>

                                    <!-- Payment Proof (jika ada) -->
                                    <?php if ($item['has_proof']): ?>
                                        <details class="extension-proof-details">
                                            <summary class="extension-proof-toggle">
                                                View Payment Proof
                                            </summary>

                                            <div class="extension-proof-content">
                                                <img
                                                    src="/api/rentals/extension-proof.php?extension_id=<?= $extensionId ?>"
                                                    alt="Payment proof for extension #<?= $extensionId ?>"
                                                    class="extension-proof-image"
                                                    loading="lazy"
                                                    referrerpolicy="no-referrer"
                                                >

                                                <a
                                                    href="/api/rentals/extension-proof.php?extension_id=<?= $extensionId ?>"
                                                    target="_blank"
                                                    rel="noopener noreferrer"
                                                    class="extension-proof-link"
                                                >
                                                    Open full image
                                                </a>
                                            </div>
                                        </details>
                                    <?php else: ?>
                                        <p class="extension-history-no-proof">
                                            No payment proof uploaded.
                                        </p>
                                    <?php endif; ?>
                                </article>
                            <?php endforeach; ?>
                        </div>
                    </details>
                <?php endif; ?>

            </li>

        <?php endforeach; ?>

    </ul>

    <!-- Empty State (hidden jika ada rental) -->
    <div
        id="empty-state"
        class="flex flex-col items-center gap-4 pt-25 text-center"
        <?= count($rentals) > 0 ? 'hidden' : '' ?>
    >
        <p
            id="empty-message"
            aria-live="polite"
            class="mx-auto max-w-md text-2xl text-slate-500"
        >
            <?php if ($hasAnyOrders): ?>
                No rental in progress.
                The countdown appears once your rental is active.
            <?php else: ?>
                You haven’t ordered anything yet
            <?php endif; ?>
        </p>

        <a
            id="empty-cta"
            href="<?= $hasAnyOrders
                ? '/pages/order-status.php'
                : '/pages/order-form.php' ?>"
            class="btn btn-indigo px-6.25 font-semibold"
        >
            <?= $hasAnyOrders ? 'Order Status' : 'Order Now' ?>
        </a>
    </div>

</main>

<!-- Extend Rental Modal (hidden by default, shown via customer-extend.js) -->
<div id="extend-modal"
     role="dialog"
     aria-modal="true"
     aria-labelledby="extend-title"
     hidden
     class="extend-modal-overlay">

    <div class="extend-modal-card">

        <div class="extend-modal-header">
            <h2 id="extend-title" class="extend-modal-title">
                Extend Rental
            </h2>

            <button id="extend-close"
                    type="button"
                    class="extend-modal-close">
                ✕
            </button>
        </div>

        <p id="extend-device" class="extend-device-name"></p>

        <!-- Form Request Extension (step 1: pilih durasi) -->
        <form id="extend-request-form">
            <div class="extend-field">
                <label for="extend-days">Extra Duration</label>

                <select id="extend-days"></select>
            </div>

            <p id="extend-price" class="extend-price"></p>

            <p class="extend-note">
                Maximum rental duration is 7 days in total.
            </p>

            <div class="extend-action">
                <button id="extend-request-submit"
                        type="submit"
                        class="btn btn-indigo py-3">
                    Continue to Payment
                </button>
            </div>
        </form>

        <!-- Form Payment Extension (step 2: QRIS + upload bukti) -->
        <form id="extend-payment-form"
            hidden
            enctype="multipart/form-data">

            <div class="extend-payment-summary">
                <p class="extend-payment-label">
                    Scan QRIS to complete payment
                </p>

                <img
                    src="/assets/img/qris.png"
                    alt="NovaPS QRIS payment"
                    class="extend-qris"
                >

                <p id="extend-payment-amount"
                class="extend-payment-amount"></p>

                <p id="extend-payment-timer"
                class="extend-payment-timer"
                aria-live="off"></p>
            </div>

            <div class="extend-field">
                <label for="extend-proof">
                    Payment Proof
                </label>

                <label for="extend-proof"
                    class="extend-upload-area">
                    <span class="extend-upload-icon" aria-hidden="true">
                        ↑
                    </span>

                    <span class="extend-upload-title">
                        Choose Payment Screenshot
                    </span>

                    <span class="extend-upload-hint">
                        JPG or PNG, maximum 2 MB
                    </span>
                </label>

                <input
                    id="extend-proof"
                    type="file"
                    accept="image/jpeg,image/png"
                    required
                    class="extend-file-input"
                >
            </div>

            <div id="extend-preview-wrapper"
                class="extend-preview-wrapper"
                hidden>

                <div class="extend-preview-header">
                    <span>Image Preview</span>

                    <button
                        id="extend-remove-proof"
                        type="button"
                        class="extend-remove-proof">
                        Remove
                    </button>
                </div>

                <img
                    id="extend-preview-image"
                    alt="Selected payment proof preview"
                    class="extend-preview-image"
                >

                <p id="extend-file-name"
                class="extend-file-name"></p>
            </div>

            <div class="extend-action">
                <button
                    id="extend-upload-submit"
                    type="submit"
                    class="btn btn-indigo py-3">
                    Submit Payment Proof
                </button>
            </div>
        </form>

        <p id="extend-error"
           role="alert"
           class="extend-error"></p>
    </div>
</div>
</body>
</html>