<?php
/**
 * Halaman Order Form - NovaPS
 *
 * Halaman utama untuk customer membuat pesanan rental PlayStation.
 * Mendukung rent now (segera) dan pre-order (jadwal nanti).
 * Fitur utama:
 * - Pemilihan konsol (PS3/PS4) dengan harga & stok real-time
 * - Konfigurasi rental: quantity (1-3), durasi (1-7 hari)
 * - Keranjang belanja dengan multiple items
 * - Informasi customer (profil, alamat, status identitas)
 * - Pemilihan lokasi delivery via Leaflet map (geocoding OSM)
 * - Estimasi ongkir berbasis jarak (OSRM)
 * - Payment method: QRIS (digital) atau Cash (bayar ke staff)
 * - Validasi identitas terverifikasi sebelum checkout
 *
 * Alur:
 * 1. Bootstrap app (session, DB, helpers, auth middleware)
 * 2. Cek overdue rental -> block jika ada (redirect ke home)
 * 3. Expire unpaid bookings otomatis
 * 4. Cek unpaid booking existing -> redirect ke payment/order-detail
 * 5. Ambil profil customer & validasi eksistensi
 * 6. Ambil devices & hitung harga minimum per kategori
 * 7. Render form dengan data initial (profil, harga, shipping_enabled)
 * 8. Client-side JS handle: console selection, cart, map, validation, submit
 *
 * Keamanan:
 * - require_customer_page() memastikan hanya customer login
 * - Cek overdue rental sebelum allow order baru
 * - Identity verification required (KTP verified) sebelum checkout
 * - Delivery location required (map pin wajib)
 * - CSRF protection via session.js (token di header request)
 * - Semua output di-escape via htmlspecialchars (XSS prevention)
 * - Cache-Control: private, no-store
 * - JSON_HEX_TAG/AMP/APOS/QUOT + JSON_INVALID_UTF8_SUBSTITUTE untuk safe JSON embed
 *
 * Database:
 * - get_customer_profile(): customers table
 * - get_devices(): devices table (filter available)
 * - expire_unpaid_bookings(): bookings table update
 * - get_unpaid_booking(): bookings + payments join
 * - shipping_enabled(): config check
 * - customer_has_overdue_rental(): rentals table check
 *
 * Dependensi:
 * - app/includes/bootstrap.php: Inisialisasi app
 * - app/functions/customers.php: get_customer_profile()
 * - app/functions/devices.php: get_devices()
 * - app/functions/bookings.php: expire_unpaid_bookings, get_unpaid_booking
 * - app/functions/delivery.php: shipping_enabled()
 * - app/partials/navbar.php, back-button.php, popup-assets.php
 * - assets/css/tailwind.css: Styling
 * - assets/js/shared/session.js: Auth check & CSRF
 * - assets/js/shared/navbar.js: Navbar interactions
 * - assets/js/shared/validation.js: Form validation helpers
 * - assets/js/shared/image.js: Image upload preview
 * - assets/js/delivery-map.js: Leaflet map, geocoding, OSRM routing
 * - assets/js/order-form.js: Main form logic (cart, config, submit)
 * - Leaflet 1.9.4 (CDN): Map rendering
 *
 * @package NovaPS\Pages
 * @version 1.0
 */

declare(strict_types=1);

// 1. Load bootstrap aplikasi (config, DB connection, session, helpers, auth middleware, CORS)
require_once __DIR__ . '/../../app/includes/bootstrap.php';

// 2. Load fungsi-fungsi yang dibutuhkan
require_once __DIR__ . '/../../app/functions/customers.php';  // get_customer_profile
require_once __DIR__ . '/../../app/functions/devices.php';    // get_devices
require_once __DIR__ . '/../../app/functions/bookings.php';   // expire_unpaid_bookings, get_unpaid_booking
require_once __DIR__ . '/../../app/functions/delivery.php';   // shipping_enabled

// 3. Middleware auth: hanya customer yang login bisa akses
// Redirect ke /pages/login.php jika belum login atau role bukan customer
$auth = require_customer_page();

// 4. Cek apakah customer punya rental overdue
// Jika ya, block order baru & redirect ke home dengan flash message
if (customer_has_overdue_rental($pdo, (int) $auth['user_id'])) {
    $_SESSION['order_blocked_flash'] = true;
    header('Location: /index.php', true, 303);
    exit;
}

// 5. Security header - mencegah caching data sensitif
header('Cache-Control: private, no-store');

// 6. Variabel untuk partial navbar
$currentPage = 'order-form';
$showOrderButton = false;

try {
    // 7. Expire booking unpaid yang sudah lewat deadline (otomatis)
    expire_unpaid_bookings($pdo);

    // 8. Cek apakah customer punya booking unpaid yang masih aktif
    // Jika ya, redirect ke halaman payment (QRIS) atau order-detail (Cash)
    $unpaidBooking = get_unpaid_booking($pdo, (int) $auth['user_id']);

    if ($unpaidBooking !== null) {
        $bookingCode = rawurlencode($unpaidBooking['booking_code']);

        // Tentukan destination berdasarkan payment method
        $destination = $unpaidBooking['payment_method'] === 'Cash'
            ? '/pages/order-detail.php'
            : '/pages/payment.php';

        header('Location: ' . $destination . '?order=' . $bookingCode);
        exit;
    }

    // 9. Ambil profil customer untuk pre-fill form
    $profile = get_customer_profile($pdo, (int) $auth['user_id']);

    // Jika profil tidak ditemukan (anomali), logout & redirect login
    if ($profile === null) {
        unset($_SESSION['auth']);
        header('Location: /pages/login.php');
        exit;
    }

    // 10. Ambil daftar devices yang available untuk rental
    $devices = get_devices($pdo);

} catch (PDOException $e) {
    error_log('Order Form Error: ' . $e->getMessage());
    http_response_code(500);
    exit('Unable to load order form. Please try again later');
}

// 11. Hitung harga minimum per kategori (PS3 & PS4)
// Array key: category (ps3/ps4), value: harga terendah per hari
$prices = [
    'ps3' => null,
    'ps4' => null,
];

foreach ($devices as $device) {
    $category = strtolower($device['category']);
    $price = $device['price_per_day'];

    // Skip kategori yang tidak dikenali
    if (!array_key_exists($category, $prices)) {
        continue;
    }

    // Simpan harga minimum
    if ($prices[$category] === null || $price < $prices[$category]) {
        $prices[$category] = $price;
    }
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title>Order Form - NovaPS</title>
    <link rel="icon" type="image/svg+xml" href="/assets/img/favicon.svg">
    <!-- Preconnect Google Fonts untuk performa -->
    <link rel="preconnect" href="https://fonts.googleapis.com" />
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&family=Poppins:wght@600;700&display=swap" rel="stylesheet"/>
    <!-- Leaflet CSS untuk map delivery -->
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
    <!-- Tailwind CSS via asset() helper untuk cache busting -->
    <link rel="stylesheet" href="<?= asset('/assets/css/tailwind.css') ?>" />
    <!-- Session JS: cek login status, inject CSRF token ke header -->
    <script src="/assets/js/shared/session.js" data-require-login="/pages/login.php"></script>

    <!-- SweetAlert2 Assets untuk popup/confirm -->
    <?php require __DIR__ . '/../../app/partials/popup-assets.php'; ?>

    <!-- Shared JS modules (defer = load after HTML parse) -->
    <script src="<?= asset('/assets/js/shared/navbar.js') ?>" defer></script>
    <script src="/assets/js/shared/validation.js" defer></script>
    <script src="/assets/js/shared/image.js" defer></script>
    <!-- Leaflet JS untuk map -->
    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" defer></script>
    <!-- Custom JS untuk delivery map (geocoding OSM, routing OSRM) -->
    <script src="<?= asset('/assets/js/delivery-map.js') ?>" defer></script>
    <!-- Main order form logic -->
    <script src="<?= asset('/assets/js/order-form.js') ?>" defer></script>
</head>
<body
    class="min-h-screen bg-slate-50 text-slate-800"
    data-logout-redirect="/index.php"
>

<!-- Navbar customer -->
<?php require __DIR__ . '/../../app/partials/navbar.php'; ?>

<main class="novaps-order-page mx-auto w-280 max-w-[calc(100%-2rem)] pt-5 pb-16">

    <!-- Back button ke home -->
    <?php require __DIR__ . '/../../app/partials/back-button.php'; ?>

    <h1
        class="my-6 text-center font-display text-[32px] font-bold text-black"
    >
        Order Form
    </h1>

    <!-- Main form (submit via JS ke API endpoint) -->
    <form id="order-form" method="post" novalidate>

    <!-- ==================== SECTION 1: RENTAL DETAILS ==================== -->
    <section class="novaps-rental-section border border-slate-200 bg-white">

        <h2 class="font-display font-bold text-black">
            Rental Details
        </h2>

        <p class="mb-4.5 text-sm leading-[1.6] text-slate-500">
            Choose your PlayStation console, configure your rental,
            and add it to your order.
        </p>

        <?php
            // Hitung range tanggal untuk pre-order (hari ini s/d +30 hari)
            // Timezone Asia/Jakarta (WIB)
            $scheduleNow = new DateTimeImmutable(
                'now',
                new DateTimeZone('Asia/Jakarta')
            );

            $minimumScheduleDate = $scheduleNow
                ->format('Y-m-d');

            $maximumScheduleDate = $scheduleNow
                ->modify('+30 days')
                ->format('Y-m-d');
        ?>

        <!-- Rental Schedule: Rent Now vs Pre-order -->
        <fieldset class="novaps-schedule-section">

            <legend class="novaps-rental-heading">
                Rent Now / Pre-order
            </legend>

            <div class="novaps-schedule-fields">

                <div class="novaps-schedule-header">

                    <div class="novaps-schedule-heading">

                        <svg
                            width="20"
                            height="20"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="1.8"
                            stroke-linecap="round"
                            stroke-linejoin="round"
                            aria-hidden="true"
                        >
                            <rect
                                x="3"
                                y="5"
                                width="18"
                                height="16"
                                rx="2"
                            />
                            <path d="M16 3v4M8 3v4M3 10h18"/>
                        </svg>

                        <strong>Rental Schedule</strong>

                    </div>

                    <!-- Mode indicator: Rent Now / Pre-order (diupdate via JS) -->
                    <span
                        id="schedule-mode"
                        class="novaps-schedule-mode"
                        data-mode="now"
                    >
                        Rent Now
                    </span>

                </div>

                <div class="novaps-schedule-grid">

                    <!-- Delivery Date Input -->
                    <div>

                        <label
                            for="scheduled-date"
                            class="novaps-config-label"
                        >
                            Delivery Date
                        </label>

                        <input
                            type="date"
                            id="scheduled-date"
                            class="novaps-schedule-input"
                            min="<?= $minimumScheduleDate ?>"
                            max="<?= $maximumScheduleDate ?>"
                            value="<?= $minimumScheduleDate ?>"
                            required
                        />

                    </div>

                    <!-- Delivery Time Select (hidden untuk Rent Now) -->
                    <div
                        id="schedule-time-field"
                        hidden
                    >

                        <label
                            for="scheduled-time"
                            class="novaps-config-label"
                        >
                            Delivery Time (WIB)
                        </label>

                        <select
                            id="scheduled-time"
                            class="novaps-schedule-input"
                            disabled
                        >

                            <option value="">
                                Select time
                            </option>

                            <?php
                                // Generate time slots 10:00 - 22:00 interval 30 menit
                                // 600 = 10*60, 1320 = 22*60
                                for (
                                    $minutes = 600;
                                    $minutes <= 1320;
                                    $minutes += 30
                                ): ?>
                                    <?php
                                        $time = sprintf(
                                            '%02d:%02d',
                                            intdiv($minutes, 60),
                                            $minutes % 60
                                        );
                                    ?>

                                    <option value="<?= $time ?>">
                                        <?= $time ?> WIB
                                    </option>

                            <?php endfor; ?>

                        </select>

                    </div>

                </div>

                <!-- Hint text (diupdate via JS berdasarkan mode) -->
                <p
                    id="schedule-hint"
                    class="novaps-schedule-hint"
                    aria-live="polite"
                >
                    Same-day rental. Your order will be delivered
                    as soon as possible.
                </p>

            </div>

        </fieldset>

        <!-- Grid 2 kolom: Left (Console + Config) | Right (Cart + Notes) -->
        <div class="mb-4 grid grid-cols-[minmax(0,1.15fr)_minmax(0,1fr)] items-start gap-6 max-[850px]:grid-cols-1 max-[850px]:gap-4">

            <!-- LEFT COLUMN -->
            <div class="flex min-w-0 flex-col gap-4 max-[640px]:gap-3">

                <!-- Console Selection: PS3 / PS4 -->
                <div class="novaps-rental-group">

                    <h3 class="novaps-rental-heading">
                        Choose Your Console
                    </h3>

                    <div class="grid grid-cols-2 gap-3 max-[640px]:gap-2.5 max-[360px]:grid-cols-1">

                        <?php foreach (['ps3', 'ps4'] as $category): ?>

                            <button
                                type="button"
                                class="novaps-console-card"
                                data-console="<?= $category ?>"
                                aria-pressed="false"
                            >
                                <div class="flex w-full items-center justify-between">

                                    <div class="novaps-console-icon">
                                        <svg
                                            width="32"
                                            height="32"
                                            viewBox="0 0 24 24"
                                            fill="none"
                                            stroke="currentColor"
                                            stroke-width="1.6"
                                            stroke-linecap="round"
                                            stroke-linejoin="round"
                                            aria-hidden="true"
                                        >
                                            <path d="M6 8h12a4 4 0 0 1 4 4v3a3 3 0 0 1-5 2l-2-2H9l-2 2a3 3 0 0 1-5-2v-3a4 4 0 0 1 4-4Z"/>
                                            <path d="M6 11v4M4 13h4"/>
                                            <path d="M16 12h.01M19 14h.01"/>
                                        </svg>
                                    </div>

                                    <span
                                        class="novaps-console-indicator"
                                        aria-hidden="true"
                                    ></span>

                                </div>

                                <strong class="novaps-console-name">
                                    PlayStation <?= $category === 'ps3' ? '3' : '4' ?>
                                </strong>

                                <div class="novaps-console-pricing">

                                    <small>Starting from</small>

                                    <div>
                                        <strong data-price="<?= $category ?>">
                                            <?= $prices[$category] !== null
                                                ? 'Rp' . number_format(
                                                    $prices[$category],
                                                    0,
                                                    ',',
                                                    '.'
                                                )
                                                : '—' ?>
                                        </strong>

                                        <span>/day</span>
                                    </div>

                                </div>

                                <!-- Stock status (diupdate via JS real-time) -->
                                <span
                                    class="novaps-console-stock"
                                    data-stock="<?= $category ?>"
                                >
                                    Checking availability...
                                </span>

                            </button>

                        <?php endforeach; ?>

                    </div>

                </div>

                <!-- Rental Configuration (quantity, duration, subtotal) -->
                <div class="novaps-rental-config">

                    <div class="mb-3.5">

                        <div>
                            <h3 class="novaps-rental-heading mb-1">
                                Configure Rental
                            </h3>

                            <p
                                id="selected-console"
                                class="novaps-rental-muted"
                            >
                                Select a console to continue
                            </p>
                        </div>

                    </div>

                    <div class="mb-2 grid grid-cols-2 gap-3 max-[640px]:gap-2.5 max-[360px]:grid-cols-1">

                        <!-- Quantity Control (1-3) -->
                        <div>

                            <label
                                for="rental-quantity"
                                class="novaps-config-label"
                            >
                                Quantity
                            </label>

                            <div class="novaps-quantity-control">

                                <button
                                    type="button"
                                    id="quantity-minus"
                                    aria-label="Decrease quantity"
                                    disabled
                                >
                                    −
                                </button>

                                <input
                                    id="rental-quantity"
                                    type="text"
                                    value="1"
                                    readonly
                                />

                                <button
                                    type="button"
                                    id="quantity-plus"
                                    aria-label="Increase quantity"
                                    disabled
                                >
                                    +
                                </button>

                            </div>

                        </div>

                        <!-- Duration Select (1-7 hari) -->
                        <div>

                            <label
                                for="rental-duration"
                                class="novaps-config-label"
                            >
                                Rental Duration
                            </label>

                            <select
                                id="rental-duration"
                                class="novaps-duration-select"
                            >
                                <?php for ($day = 1; $day <= 7; $day++): ?>

                                    <option value="<?= $day ?>">
                                        <?= $day ?> <?= $day === 1 ? 'day' : 'days' ?>
                                    </option>

                                <?php endfor; ?>
                            </select>

                        </div>

                    </div>

                    <p
                        id="rental-config-hint"
                        class="novaps-rental-muted"
                        aria-live="polite"
                    >
                        Choose an available console.
                    </p>

                    <!-- Subtotal Display -->
                    <div class="novaps-config-subtotal">

                        <span>Subtotal</span>

                        <strong id="rental-subtotal">
                            Rp0
                        </strong>

                    </div>

                    <!-- Add to Cart Button -->
                    <button
                        type="button"
                        id="add-to-order"
                        class="novaps-add-order"
                        disabled
                    >
                        <span aria-hidden="true">+</span>
                        Add to Order
                    </button>

                </div>

            </div>
            <!-- End Rental Left -->

            <!-- RIGHT COLUMN: Cart + Notes -->
            <div class="novaps-rental-right min-w-0 rounded-xl border border-slate-200 bg-slate-50 p-4.5 max-[850px]:p-4">

                <!-- Shopping Cart -->
                <div class="novaps-rental-group">

                    <div class="novaps-cart-header">

                        <h3 class="novaps-rental-heading m-0">
                            Your Order
                        </h3>

                        <span id="cart-count" class="rounded-md bg-indigo-50 px-2.5 py-1.25 text-xs font-medium text-indigo-700">
                            0 units
                        </span>

                    </div>

                    <div class="novaps-cart-schedule">
                        <span>Delivery Schedule</span>
                        <strong id="cart-schedule">Rent Now</strong>
                    </div>

                    <div
                        id="rental-cart"
                        class="grid gap-2"
                    ></div>

                    <!-- Empty Cart State -->
                    <div
                        id="cart-empty"
                        class="novaps-cart-empty"
                    >
                        <svg
                            width="36"
                            height="36"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="1.5"
                            stroke-linecap="round"
                            stroke-linejoin="round"
                            aria-hidden="true"
                        >
                            <path d="M6 7h12l2 14H4L6 7Z"/>
                            <path d="M9 9V5a3 3 0 0 1 6 0v4"/>
                        </svg>

                        <strong>Your order is empty</strong>

                        <p>
                            Select a console above and add it to your order.
                        </p>

                    </div>

                    <!-- Cart Total (hidden saat empty) -->
                    <div
                        class="novaps-cart-total"
                        id="cart-total-wrap"
                        hidden
                    >
                        <span>Rental Subtotal</span>

                        <strong id="cart-total">
                            Rp0
                        </strong>
                    </div>

                </div>

                <!-- Additional Notes (Optional) -->
                <div class="novaps-rental-group">

                    <label
                        for="notes"
                        class="novaps-config-label"
                    >
                        Additional Notes
                        <span class="text-xs font-normal text-slate-400">(Optional)</span>
                    </label>

                    <textarea
                        id="notes"
                        name="notes"
                        rows="3"
                        maxlength="300"
                        placeholder="Any additional requests?"
                        class="field-input h-auto min-h-18 resize-none py-2"
                    ></textarea>

                </div>

            </div>

        </div>

        <!-- Info Box -->
        <div class="novaps-rental-info">

            <svg
                width="18"
                height="18"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="1.8"
                aria-hidden="true"
            >
                <circle cx="12" cy="12" r="9"/>
                <path d="M12 8v4l3 2"/>
            </svg>

            <p>
                Rental duration starts when the device is received.
                All times use WIB (UTC+7).
            </p>

        </div>

    </section>

    <!-- ==================== SECTION 2: CUSTOMER INFORMATION ==================== -->
    <section class="novaps-customer-section mt-6 border border-slate-200 bg-white">

        <h2 class="font-display font-bold text-black">
            Customer Information
        </h2>

        <p class="mb-5 text-sm leading-[1.6] text-slate-500">
            Review your personal information and confirm
            your delivery destination.
        </p>

        <?php
            // 12. Siapkan data customer untuk display
            $customerName = trim((string) ($profile['full_name'] ?? ''));

            // Generate initials (max 2 kata pertama)
            $nameParts = preg_split(
                '/\s+/u',
                $customerName,
                -1,
                PREG_SPLIT_NO_EMPTY
            ) ?: [];

            $initials = '';

            foreach (array_slice($nameParts, 0, 2) as $part) {
                $initials .= mb_strtoupper(
                    mb_substr($part, 0, 1, 'UTF-8'),
                    'UTF-8'
                );
            }

            $initials = $initials !== '' ? $initials : 'U';

            // Cek status identitas (KTP)
            $identityUploaded = !empty($profile['identity_doc_uploaded']);

            $identityType = (string) ($profile['identity_doc_type'] ?? '');

            // Verified = uploaded + has type + status verified
            $identityReady = $identityUploaded && $identityType !== '' && $profile['identity_status'] === 'Verified';

            // Tentukan state & label untuk UI
            if (!$identityUploaded || $identityType === '') {
                $identityState = 'required';
                $identityLabel = 'Not Uploaded';

                $identityMessage = 'Upload your identity document in My Profile before checkout.';

            } elseif($identityReady) {
                $identityState = 'verified';
                $identityLabel = 'Verified';

                $identityMessage = 'Your identity has been verified';

            } elseif ($profile['identity_status'] === 'Rejected') {
                $identityState = 'rejected';
                $identityLabel = 'Rejected';

                $identityMessage = 'Your identity was rejected. Please review the rejection reason and update your identity in My Profile.';

            } else {
                $identityState = 'pending';
                $identityLabel = 'Pending Verification';

                $identityMessage = 'Please wait for admin verification before placing an order.';
            }
        ?>

        <div class="grid grid-cols-[minmax(0,1fr)_minmax(0,1.15fr)] items-start gap-6 max-[850px]:grid-cols-1 max-[850px]:gap-4">

            <!-- LEFT COLUMN: Personal Info + Delivery Address Form -->
            <div class="flex min-w-0 flex-col gap-5 max-[640px]:gap-4">

                <!-- Personal Information -->
                <div class="novaps-customer-group">

                    <div class="mb-3 flex flex-wrap items-center justify-between gap-2.5">

                        <h3 class="novaps-customer-heading m-0">
                            Personal Information
                        </h3>

                        <a
                            href="/pages/account.php"
                            class="novaps-edit-profile"
                        >
                            <svg
                                width="14"
                                height="14"
                                viewBox="0 0 24 24"
                                fill="none"
                                stroke="currentColor"
                                stroke-width="1.8"
                                stroke-linecap="round"
                                stroke-linejoin="round"
                                aria-hidden="true"
                            >
                                <path d="m16 3 5 5L8 21H3v-5Z"/>
                                <path d="m13 6 5 5"/>
                            </svg>

                            Edit Profile
                        </a>

                    </div>

                    <div class="rounded-xl border border-slate-200 bg-white p-4 max-[640px]:p-3.5">

                        <!-- Profile Header: Avatar + Name -->
                        <div class="flex items-center gap-3 border-b border-slate-200 pb-3.5">

                            <div
                                class="grid size-12 shrink-0 place-items-center rounded-full bg-indigo-50 font-display text-[17px] font-bold text-indigo-600 max-[640px]:size-10.5 max-[640px]:text-[15px]"
                                aria-hidden="true"
                            >
                                <?= htmlspecialchars(
                                    $initials,
                                    ENT_QUOTES,
                                    'UTF-8'
                                ) ?>
                            </div>

                            <div class="min-w-0 flex-1">

                                <strong class="block wrap-anywhere text-base font-semibold text-slate-900 max-[640px]:text-sm">
                                    <?= htmlspecialchars(
                                        $customerName ?: '-',
                                        ENT_QUOTES,
                                        'UTF-8'
                                    ) ?>
                                </strong>

                                <span class="mt-0.75 block text-xs text-slate-500">NovaPS Customer</span>

                            </div>

                        </div>

                        <!-- Contact Information -->
                        <div class="grid gap-3 py-3.5">

                            <!-- Phone -->
                            <div class="novaps-profile-contact-item">

                                <svg
                                    width="18"
                                    height="18"
                                    viewBox="0 0 24 24"
                                    fill="none"
                                    stroke="currentColor"
                                    stroke-width="1.7"
                                    stroke-linecap="round"
                                    stroke-linejoin="round"
                                    aria-hidden="true"
                                >
                                    <path d="M22 16.92v3a2 2 0 0 1-2.18 2
                                        19.79 19.79 0 0 1-8.63-3.07
                                        19.5 19.5 0 0 1-6-6
                                        19.79 19.79 0 0 1-3.07-8.67
                                        A2 2 0 0 1 4.11 2h3
                                        a2 2 0 0 1 2 1.72
                                        12.84 12.84 0 0 0 .7 2.81
                                        2 2 0 0 1-.45 2.11L8.09 9.91
                                        a16 16 0 0 0 6 6l1.27-1.27
                                        a2 2 0 0 1 2.11-.45
                                        12.84 12.84 0 0 0 2.81.7
                                        A2 2 0 0 1 22 16.92Z"/>
                                </svg>

                                <div>
                                    <span>Phone Number (WA)</span>

                                    <strong>
                                        <?= htmlspecialchars(
                                            $profile['phone'] ?: '-',
                                            ENT_QUOTES,
                                            'UTF-8'
                                        ) ?>
                                    </strong>
                                </div>

                            </div>

                            <!-- Email -->
                            <div class="novaps-profile-contact-item">

                                <svg
                                    width="18"
                                    height="18"
                                    viewBox="0 0 24 24"
                                    fill="none"
                                    stroke="currentColor"
                                    stroke-width="1.7"
                                    stroke-linecap="round"
                                    stroke-linejoin="round"
                                    aria-hidden="true"
                                >
                                    <rect
                                        x="2"
                                        y="4"
                                        width="20"
                                        height="16"
                                        rx="2"
                                    />
                                    <path d="m2 6 10 7L22 6"/>
                                </svg>

                                <div>
                                    <span>Email Address</span>

                                    <strong>
                                        <?= htmlspecialchars(
                                            $profile['email'] ?: '-',
                                            ENT_QUOTES,
                                            'UTF-8'
                                        ) ?>
                                    </strong>
                                </div>

                            </div>

                        </div>

                        <!-- Identity Status Summary -->
                        <div
                            class="novaps-identity-summary"
                            data-state="<?= $identityState ?>"
                        >

                            <div class="novaps-identity-icon">

                                <svg
                                    width="21"
                                    height="21"
                                    viewBox="0 0 24 24"
                                    fill="none"
                                    stroke="currentColor"
                                    stroke-width="1.8"
                                    stroke-linecap="round"
                                    stroke-linejoin="round"
                                    aria-hidden="true"
                                >
                                    <path d="M12 22S4 18 4 11V5l8-3 8 3v6c0 7-8 11-8 11Z"/>

                                    <?php if ($identityState === 'verified'): ?>

                                        <path d="m9 12 2 2 4-4"/>

                                    <?php elseif ($identityState === 'pending'): ?>

                                        <path d="M12 8v4l2 2"/>

                                    <?php else: ?>

                                        <path d="M12 8v4M12 16h.01"/>

                                    <?php endif; ?>

                                </svg>

                            </div>

                            <div class="novaps-identity-content">

                                <strong>Identity Document</strong>

                                <div class="novaps-identity-meta">

                                    <?php if ($identityType !== ''): ?>

                                        <span>
                                            <?= htmlspecialchars(
                                                $identityType,
                                                ENT_QUOTES,
                                                'UTF-8'
                                            ) ?>
                                        </span>

                                    <?php endif; ?>

                                    <span class="novaps-identity-badge">
                                        <?= htmlspecialchars(
                                            $identityLabel,
                                            ENT_QUOTES,
                                            'UTF-8'
                                        ) ?>
                                    </span>

                                </div>

                                <p>
                                    <?= htmlspecialchars(
                                        $identityMessage,
                                        ENT_QUOTES,
                                        'UTF-8'
                                    ) ?>
                                </p>

                                <?php if (!$identityReady): ?>

                                    <a
                                        href="/pages/account.php"
                                        class="mt-2 inline-flex text-xs font-semibold text-indigo-700 hover:underline"
                                    >
                                        <?= $identityState === 'pending'
                                            ? 'View Identity Status'
                                            : 'Update Identity Document' ?>
                                    </a>

                                <?php endif; ?>

                            </div>

                        </div>

                    </div>

                </div>

                <!-- Delivery Address Form -->
                <div class="novaps-customer-group">

                    <h3 class="novaps-customer-heading">
                        Delivery Address
                    </h3>

                    <div class="grid gap-3">

                        <!-- Address Textarea -->
                        <div data-field>

                            <label
                                for="address"
                                id="delivery-address-label"
                                class="novaps-customer-label"
                            >
                                Address
                            </label>

                            <textarea
                                id="address"
                                name="address"
                                autocomplete="street-address"
                                maxlength="1000"
                                rows="2"
                                placeholder="Enter your delivery address"
                                class="novaps-customer-input"
                            ><?= htmlspecialchars(
                                $profile['address'] ?? '',
                                ENT_QUOTES,
                                'UTF-8'
                            ) ?></textarea>

                            <p
                                id="delivery-address-hint"
                                class="novaps-customer-hint"
                                role="status"
                                aria-live="polite"
                            >
                                Select a location on the map to detect your
                                address, or enter it manually.
                            </p>

                        </div>

                        <!-- Landmark (Optional) -->
                        <div data-field>

                            <label
                                for="landmark"
                                id="landmark-label"
                                class="novaps-customer-label"
                            >
                                Landmark
                                <span>(Optional)</span>
                            </label>

                            <input
                                type="text"
                                id="landmark"
                                name="landmark"
                                maxlength="300"
                                class="novaps-customer-input"
                                placeholder="e.g. Black gate, near the entrance"
                            />

                            <p
                                id="landmark-hint"
                                class="novaps-customer-hint"
                            >
                                Help our staff find your location more easily.
                            </p>

                        </div>

                    </div>

                </div>

            </div>
            <!-- End Left Column -->

            <!-- RIGHT COLUMN: Map & Delivery Estimate -->
            <div class="min-w-0 rounded-xl border border-slate-200 bg-slate-50 p-4.5 max-[850px]:p-4 max-[640px]:p-3.5">

                <div class="mb-3 flex flex-wrap items-center justify-between gap-2.5">

                    <h3 class="novaps-customer-heading m-0">
                        Delivery Location
                    </h3>

                    <span class="rounded-[5px] bg-red-100 px-2 py-1 text-[11px] font-semibold text-red-700">
                        Required
                    </span>

                </div>

                <p class="mb-3 text-xs leading-[1.6] text-slate-500">
                    Click the map, move the pin, or use your
                    current location to set the delivery destination.
                </p>

                <!-- Leaflet Map Container -->
                <div
                    id="delivery-map"
                    class="z-0 h-85 min-h-85 w-full
                          rounded-[10px] border border-slate-300
                          bg-slate-200
                          max-[850px]:h-75 max-[850px]:min-h-75
                          max-[640px]:h-65 max-[640px]:min-h-65"
                    aria-label="Delivery location map"
                ></div>

                <!-- Map Actions -->
                <div class="mt-3 grid grid-cols-[minmax(0,1fr)_auto] gap-2 max-[360px]:grid-cols-1">

                    <!-- Use Current Location Button -->
                    <button
                        type="button"
                        id="use-current-location"
                        class="novaps-map-locate"
                    >
                        <svg
                            width="18"
                            height="18"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="1.7"
                            stroke-linecap="round"
                            stroke-linejoin="round"
                            aria-hidden="true"
                        >
                            <circle cx="12" cy="12" r="7"/>
                            <circle cx="12" cy="12" r="2"/>
                            <path d="M12 2v3M12 19v3M2 12h3M19 12h3"/>
                        </svg>

                        Use My Location
                    </button>

                    <!-- Clear Pin Button -->
                    <button
                        type="button"
                        id="clear-delivery-pin"
                        class="novaps-map-clear"
                    >
                        <svg
                            width="16"
                            height="16"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="1.7"
                            stroke-linecap="round"
                            stroke-linejoin="round"
                            aria-hidden="true"
                        >
                            <path d="M18 6 6 18M6 6l12 12"/>
                        </svg>

                        Clear Pin
                    </button>

                </div>

                <!-- Location Status Card -->
                <div
                    id="delivery-status-card"
                    class="novaps-location-status"
                    data-state="required"
                >

                    <div class="novaps-location-status-icon">

                        <svg
                            width="20"
                            height="20"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="1.7"
                            stroke-linecap="round"
                            stroke-linejoin="round"
                            aria-hidden="true"
                        >
                            <path d="M20 10c0 5-8 11-8 11S4 15 4 10a8 8 0 1 1 16 0Z"/>
                            <circle cx="12" cy="10" r="2.5"/>
                        </svg>

                    </div>

                    <div class="novaps-location-status-content">

                        <strong id="delivery-status-title">
                            Location Required
                        </strong>

                        <p
                            id="delivery-location-status"
                            role="status"
                            aria-live="polite"
                        >
                            Please select your delivery location.
                        </p>

                        <p
                            id="delivery-coordinates"
                            hidden
                        ></p>

                    </div>

                </div>

                <!-- Hidden Coordinates Inputs (dikirim ke server) -->
                <input
                    type="hidden"
                    id="delivery-latitude"
                    name="delivery_latitude"
                />

                <input
                    type="hidden"
                    id="delivery-longitude"
                    name="delivery_longitude"
                />

                <!-- Delivery Estimate (Distance, Duration, Shipping Cost) -->
                <div class="mt-4 rounded-xl border border-slate-200 bg-white p-4">

                    <div class="mb-3 flex items-center justify-between gap-2">

                        <strong class="text-sm text-slate-900">
                            Delivery Estimate
                        </strong>

                        <span
                            id="delivery-quote-state"
                            class="text-xs text-slate-500"
                            role="status"
                            aria-live="polite"
                        >
                            Select a location
                        </span>

                    </div>

                    <div class="grid grid-cols-2 gap-3">

                        <div class="rounded-lg bg-slate-50 p-3">

                            <p class="text-xs text-slate-500">
                                Estimated Distance
                            </p>

                            <strong
                                id="delivery-distance"
                                class="mt-1 block text-lg text-slate-900"
                            >
                                —
                            </strong>

                        </div>

                        <div class="rounded-lg bg-slate-50 p-3">

                            <p class="text-xs text-slate-500">
                                Estimated Travel
                            </p>

                            <strong
                                id="delivery-duration"
                                class="mt-1 block text-lg text-slate-900"
                            >
                                —
                            </strong>

                        </div>

                    </div>

                    <div class="mt-3 flex items-center justify-between
                                gap-3 border-t border-slate-200 pt-3">

                        <div>

                            <p class="text-sm font-medium text-slate-700">
                                Shipping Estimate
                            </p>

                            <p
                                id="delivery-rate"
                                class="mt-1 text-xs text-slate-500"
                            >
                                Select your destination
                            </p>

                        </div>

                        <strong
                            id="delivery-shipping-cost"
                            class="text-xl font-bold text-indigo-600"
                        >
                            —
                        </strong>

                    </div>

                    <p
                        id="delivery-estimate-hint"
                        class="mt-3 text-xs leading-relaxed text-slate-500"
                    >
                        Delivery distance is estimated using a correction factor.
                        Travel time is approximate and excludes traffic conditions.
                    </p>

                    <button
                        type="button"
                        id="retry-delivery-quote"
                        class="mt-3 rounded-lg border border-slate-300
                            px-3 py-2 text-xs font-medium text-slate-700
                            hover:bg-slate-50"
                        hidden
                    >
                        Retry Calculation
                    </button>

                </div>

                <!-- Delivery Info Note -->
                <div class="novaps-delivery-info">

                    <svg
                        width="17"
                        height="17"
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke="currentColor"
                        stroke-width="1.7"
                        aria-hidden="true"
                    >
                        <circle cx="12" cy="12" r="9"/>
                        <path d="M12 11v5M12 8h.01"/>
                    </svg>

                    <p>
                        Your selected location applies only to this order.
                        Your saved profile address will not be changed.
                    </p>

                </div>

            </div>
            <!-- End Right Column -->

        </div>

    </section>

    <!-- ==================== SECTION 3: PAYMENT & CHECKOUT ==================== -->
    <section class="novaps-checkout-section mt-6 border border-slate-200 bg-white">

        <h2 class="font-display font-bold text-black">
            Payment &amp; Checkout
        </h2>

        <p class="mb-5 text-sm leading-[1.6] text-slate-500">
            Choose your preferred payment method and review
            your order before checkout.
        </p>

        <div class="grid grid-cols-[minmax(0,1fr)_minmax(0,1.15fr)] items-start gap-6 max-[850px]:grid-cols-1 max-[850px]:gap-4">

            <!-- LEFT COLUMN: Payment Method -->
            <div class="min-w-0">

                <fieldset class="min-w-0 border-0 p-0">

                    <legend class="novaps-checkout-heading">
                        Payment Method
                    </legend>

                    <div class="grid gap-3">

                        <!-- QRIS Radio -->
                        <label class="novaps-payment-card">

                            <input
                                type="radio"
                                name="payment_method"
                                value="QRIS"
                                checked
                                required
                            />

                            <div class="flex items-center gap-3">

                                <div class="novaps-payment-icon">

                                    <svg
                                        width="24"
                                        height="24"
                                        viewBox="0 0 24 24"
                                        fill="none"
                                        stroke="currentColor"
                                        stroke-width="1.7"
                                        stroke-linecap="round"
                                        stroke-linejoin="round"
                                        aria-hidden="true"
                                    >
                                        <rect x="3" y="3" width="6" height="6" rx="1"/>
                                        <rect x="15" y="3" width="6" height="6" rx="1"/>
                                        <rect x="3" y="15" width="6" height="6" rx="1"/>
                                        <path d="M15 15h3v3h3v3h-6v-6Z"/>
                                        <path d="M12 3v3M3 12h3M12 12h3M12 18v3M18 12h3"/>
                                    </svg>

                                </div>

                                <div class="novaps-payment-name">
                                    <strong>QRIS</strong>
                                    <span>Digital Payment</span>
                                </div>

                                <span
                                    class="novaps-payment-indicator"
                                    aria-hidden="true"
                                ></span>

                            </div>

                            <p>
                                Scan the QR code and upload your
                                payment proof for verification.
                            </p>

                        </label>

                        <!-- Cash Radio -->
                        <label class="novaps-payment-card">

                            <input
                                type="radio"
                                name="payment_method"
                                value="Cash"
                                required
                            />

                            <div class="flex items-center gap-3">

                                <div class="novaps-payment-icon">

                                    <svg
                                        width="24"
                                        height="24"
                                        viewBox="0 0 24 24"
                                        fill="none"
                                        stroke="currentColor"
                                        stroke-width="1.7"
                                        stroke-linecap="round"
                                        stroke-linejoin="round"
                                        aria-hidden="true"
                                    >
                                        <rect x="2" y="5" width="20" height="14" rx="2"/>
                                        <circle cx="12" cy="12" r="3"/>
                                        <path d="M6 12h.01M18 12h.01"/>
                                    </svg>

                                </div>

                                <div class="novaps-payment-name">
                                    <strong>Cash</strong>
                                    <span>Cash Payment</span>
                                </div>

                                <span
                                    class="novaps-payment-indicator"
                                    aria-hidden="true"
                                ></span>

                            </div>

                            <p>
                                Pay directly to NovaPS staff.
                                Your order requires payment confirmation.
                            </p>

                        </label>

                    </div>

                </fieldset>

                <!-- Dynamic Payment Instructions (diupdate via JS) -->
                <div class="novaps-payment-instructions">

                    <div class="novaps-payment-instructions-icon">

                        <svg
                            width="20"
                            height="20"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="1.7"
                            aria-hidden="true"
                        >
                            <circle cx="12" cy="12" r="9"/>
                            <path d="M12 11v5M12 8h.01"/>
                        </svg>

                    </div>

                    <div>

                        <strong>Payment Instructions</strong>

                        <p id="payment-instructions" aria-live="polite">
                            You will be redirected to the QRIS payment
                            page after checkout. Upload your payment
                            proof before the payment deadline.
                        </p>

                    </div>

                </div>

            </div>
            <!-- End Left Column -->

            <!-- RIGHT COLUMN: Order Summary -->
            <div
                id="summary"
                class="min-w-0 rounded-xl border border-slate-200 bg-slate-50 p-5 max-[640px]:p-3.5"
            >

                <div class="flex items-center justify-between gap-2.5 border-b border-slate-200 pb-3.5">

                    <h3 class="novaps-checkout-heading m-0">
                        Order Summary
                    </h3>

                    <span id="summary-count" class="rounded-[5px] bg-indigo-100 px-2 py-1 text-[11px] font-semibold text-indigo-700">
                        0 units
                    </span>

                </div>

                <!-- Empty State -->
                <div
                    id="summary-empty"
                    class="novaps-summary-empty"
                >

                    <svg
                        width="30"
                        height="30"
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke="currentColor"
                        stroke-width="1.5"
                        stroke-linecap="round"
                        stroke-linejoin="round"
                        aria-hidden="true"
                    >
                        <path d="M6 7h12l2 14H4L6 7Z"/>
                        <path d="M9 9V5a3 3 0 0 1 6 0v4"/>
                    </svg>

                    <strong>No rental units selected</strong>

                    <p>
                        Add a PlayStation console to your order.
                    </p>

                </div>

                <!-- Rental Items Rows (diisi via JS) -->
                <div
                    id="summary-rows"
                    class="grid"
                ></div>

                <!-- Price Breakdown -->
                <div class="grid gap-2.5 py-3.5">

                    <div class="novaps-summary-line">
                        <span>Delivery Schedule</span>

                        <strong id="summary-schedule">
                            Rent Now
                        </strong>
                    </div>

                    <div class="novaps-summary-line">
                        <span>Rental Subtotal</span>

                        <strong id="summary-subtotal">
                            Rp0
                        </strong>
                    </div>

                    <div class="novaps-summary-line">

                        <span>Shipping Cost</span>

                        <strong id="summary-shipping-cost">
                            —
                        </strong>

                    </div>

                    <div class="novaps-summary-line">

                        <span>Payment Method</span>

                        <strong id="summary-payment-method">
                            QRIS
                        </strong>

                    </div>

                </div>

                <!-- Total Rental Cost -->
                <div class="novaps-summary-total">

                    <div>
                        <span>Total Payment</span>

                        <small id="summary-total-hint">
                            Rental and shipping costs.
                        </small>

                    </div>

                    <strong id="summary-total">
                        Rp0
                    </strong>

                </div>

                <!-- Checkout Requirements Checklist -->
                <div class="my-4 grid gap-2">

                    <div
                        class="novaps-checkout-check"
                        id="check-rental"
                        data-ready="false"
                    >
                        <span
                            class="novaps-check-symbol"
                            aria-hidden="true"
                        ></span>

                        <span>
                            <span>Rental units selected</span>
                            <small class="novaps-check-state">
                                Required
                            </small>
                        </span>
                    </div>

                    <div
                        class="novaps-checkout-check"
                        id="check-identity"
                        data-ready="false"
                    >
                        <span
                            class="novaps-check-symbol"
                            aria-hidden="true"
                        ></span>

                        <span>
                            <span>Identity verified</span>
                            <small class="novaps-check-state">
                                Required
                            </small>
                        </span>
                    </div>

                    <div
                        class="novaps-checkout-check"
                        id="check-delivery"
                        data-ready="false"
                    >
                        <span
                            class="novaps-check-symbol"
                            aria-hidden="true"
                        ></span>

                        <span>
                            <span>Delivery information completed</span>
                            <small class="novaps-check-state">
                                Required
                            </small>
                        </span>
                    </div>

                </div>

                <!-- Error Message Container -->
                <p
                    id="form-error"
                    class="novaps-checkout-error"
                    role="alert"
                ></p>

                <!-- Checkout Button -->
                <button
                    type="submit"
                    id="checkout"
                    class="novaps-checkout-button"
                    disabled
                >
                    Proceed to Payment
                </button>

                <p
                    id="checkout-hint"
                    class="novaps-checkout-hint"
                    aria-live="polite"
                ></p>

            </div>
            <!-- End Right Column -->

        </div>

    </section>

    </form>
</main>

<!-- Initial Data untuk JavaScript (JSON embedded safely) -->
<script type="application/json" id="initial-order-data">
    <?= json_encode(
        [
            'customer' => $profile,
            'prices' => $prices,
            'shipping_enabled' => shipping_enabled(),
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