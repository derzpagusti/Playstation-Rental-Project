<?php
/**
 * @file create.php
 * @description Customer API - Create Booking (Pre-order / Instant)
 *
 * Endpoint untuk customer membuat booking baru (sewa PlayStation).
 * Mendukung pre-order (scheduled_at future) dan instant (scheduled_at = now).
 *
 * METHOD: POST
 * AUTH: Customer session
 * CONTENT-TYPE: application/json
 *
 * REQUEST BODY:
 * {
 *   "delivery_mode": "map",                          // wajib, hanya 'map'
 *   "delivery_address": "Jl. Contoh No. 123",        // optional, custom address
 *   "delivery_landmark": "Depan toko ABC",           // optional, landmark
 *   "delivery_latitude": -7.12345,                   // wajib, koordinat map
 *   "delivery_longitude": 112.12345,                 // wajib, koordinat map
 *   "scheduled_at": "2024-01-20T10:00:00+07:00",     // optional, pre-order time
 *   "payment_method": "QRIS" | "Cash",               // wajib
 *   "items": [                                       // wajib, min 1 item
 *     {
 *       "device_id": 1,
 *       "duration_days": 3,                          // 1-7 hari
 *       "expected_price_per_day": 150000.00          // price customer agreed
 *     }
 *   ],
 *   "additional_notes": "Catatan tambahan",          // optional, max 300 char
 *   "expected_shipping_cost": 15000                  // wajib jika shipping enabled
 * }
 *
 * RESPONSE SUCCESS (201):
 * {
 *   "success": true,
 *   "data": {
 *     "booking_code": "BK-20240115-001",
 *     "address_snapshot": "...",
 *     "delivery_mode": "map",
 *     "delivery_landmark": "...",
 *     "delivery_latitude": -7.12345,
 *     "delivery_longitude": 112.12345,
 *     "scheduled_at": "2024-01-20T10:00:00+07:00",
 *     "start_time": "2024-01-15T10:00:00+07:00",
 *     "payment_method": "QRIS",
 *     "rental_subtotal": 450000,
 *     "shipping_cost": 15000,
 *     "delivery_distance_meters": 5000,
 *     "delivery_duration_seconds": 600,
 *     "total_cost": 465000,
 *     "items": [...],
 *     "payment": { "status": "Pending", "expires_at": "...", "seconds_left": 300 }
 *   }
 * }
 *
 * BUSINESS RULES:
 * 1. Delivery mode wajib 'map' (koordinat dari peta)
 * 2. Koordinat valid: delivery_coordinates_valid() check
 * 3. Pre-order (scheduled_at future) hanya QRIS, tidak Cash
 * 4. Duration per device: 1-7 hari (max 7 hari total per rental)
 * 5. Price validation: expected_price_per_day harus match DB price_per_day
 * 6. No duplicate device_id dalam satu booking
 * 7. Device status != Maintenance
 * 8. Device not held by previous renter (overdue check)
 * 9. Slot available: slot_is_free() check (no schedule conflict)
 * 10. Customer profile complete: full_name, phone, address
 * 11. Identity verified: identity_status = 'Verified'
 * 12. No unpaid late fee
 * 13. No overdue rental
 * 14. No existing unpaid booking
 * 15. Max active bookings limit (env BOOKING_MAX_ACTIVE, default 2)
 * 16. Shipping cost validation: expected_shipping_cost must match calculated
 *
 * LOCK ORDER (DEADLOCK PREVENTION):
 * 1. users (customer) FOR UPDATE
 * 2. device (sorted by device_id ASC) FOR UPDATE via lock_device()
 *    - urutkan device_id naik sebelum loop untuk deadlock prevention
 *
 * SCHEDULE CONFLICT CHECK (slot_is_free):
 * Cek device tidak double-booked di range [start_time, end_time).
 * Consider: Shipped+Paid, Delayed+Confirmed+Paid, Overdue, Normal overlap.
 *
 * PAYMENT WINDOW:
 * - QRIS: PAYMENT_WINDOW_MINUTES (env, default 5 menit)
 * - Cash: NULL (no expiry, bayar saat delivery)
 *
 * ERROR CODES:
 * - 400 INVALID_JSON
 * - 401 UNAUTHORIZED
 * - 403 FORBIDDEN (role, identity not verified)
 * - 404 NOT_FOUND (device)
 * - 405 METHOD_NOT_ALLOWED
 * - 409 INVALID_PAYMENT_METHOD (pre-order != QRIS)
 * - 409 DEVICE_MAINTENANCE
 * - 409 DEVICE_OVERDUE
 * - 409 SLOT_TAKEN (schedule conflict)
 * - 409 PRICE_CHANGED
 * - 409 UNPAID_BOOKING_EXISTS
 * - 409 CUSTOMER_HAS_OVERDUE_RENTAL
 * - 409 UNPAID_LATE_FEE
 * - 409 BOOKING_LIMIT_REACHED
 * - 409 SHIPPING_COST_CHANGED
 * - 422 VALIDATION_ERROR (all input validation)
 * - 429 BOOKING_LIMIT_REACHED (active booking limit)
 * - 500 SERVER_ERROR
 * - 503 DELIVERY_QUOTE_UNAVAILABLE
 *
 * @author NovaPS Team
 * @version 1.0.0
 */

declare(strict_types=1);

/**
 * BOOTSTRAP & FUNCTIONS
 * =====================
 * Memuat:
 * - bootstrap.php: Database ($pdo), helpers (require_login, read_json_body, json_response, json_error, env)
 * - functions/bookings.php: get_unpaid_booking(), expire_unpaid_bookings(), customer_order_block_reason(), validate_scheduled_at()
 * - functions/delivery.php: shipping_enabled(), delivery_coordinates_valid(), get_delivery_quote()
 * - Session start
 */
require __DIR__ . '/../../../app/includes/bootstrap.php';
require_once __DIR__ . '/../../../app/functions/bookings.php';
require_once __DIR__ . '/../../../app/functions/delivery.php';

/**
 * VALIDASI HTTP METHOD
 * ====================
 * Hanya POST allowed untuk create booking.
 */
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('METHOD_NOT_ALLOWED', 'Metode HTTP tidak diizinkan. Gunakan metode POST', 405);
}

/**
 * AUTENTIKASI CUSTOMER
 * ====================
 * require_login(['customer']):
 * 1. Validasi session aktif
 * 2. Cek role = 'customer'
 * 3. Cross-check role dengan database (prevent session tampering)
 * 4. Return $auth array dengan user_id
 */
$auth = require_login(['customer']);

/**
 * VALIDASI CUSTOMER_ID
 * ====================
 * filter_var dengan FILTER_VALIDATE_INT + min_range=1
 * Pastikan user_id valid positive integer.
 */
$customerId = filter_var(
    $auth['user_id'] ?? null,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);

if ($customerId === false || $customerId === null) {
    json_error('UNAUTHORIZED', 'Sesi pelanggan tidak valid', 401);
}

/**
 * READ JSON INPUT
 * ===============
 */
$input = read_json_body();

/* =========================================
   1. VALIDASI DELIVERY MODE & ADDRESS
   ========================================= */

/**
 * DELIVERY MODE
 * =============
 * Hanya support 'map' (koordinat dari peta).
 * Frontend wajib kirim delivery_latitude & delivery_longitude.
 */
$deliveryMode = $input['delivery_mode'] ?? 'map';

if ($deliveryMode !== 'map') {
    json_error('VALIDATION_ERROR', 'Metode lokasi pengiriman tidak valid. Harus menggunakan peta.', 422);
}

/**
 * CUSTOM DELIVERY ADDRESS (OPTIONAL)
 * ==================================
 * array_key_exists() untuk detect apakah field dikirim (vs tidak dikirim).
 * Jika dikirim: validasi string, trim, max 1000 char.
 * Jika tidak dikirim: gunakan address dari profil customer.
 */
$hasCustomAddress = array_key_exists('delivery_address', $input);
$deliveryAddress = $input['delivery_address'] ?? null;

if ($hasCustomAddress && !is_string($deliveryAddress)) {
    json_error('VALIDATION_ERROR', 'Alamat pengiriman harus berupa teks', 422);
}

if ($hasCustomAddress) {
    $deliveryAddress = trim($deliveryAddress);

    if (mb_strlen($deliveryAddress) > 1000) {
        json_error('VALIDATION_ERROR', 'Alamat pengiriman maksimal 1000 karakter', 422);
    }
}

/**
 * CUSTOM DELIVERY LANDMARK (OPTIONAL)
 * ===================================
 * Patokan tambahan untuk kurir.
 * Max 300 karakter.
 */
$hasCustomLandmark = array_key_exists('delivery_landmark', $input);
$deliveryLandmark = $input['delivery_landmark'] ?? null;

if ($hasCustomLandmark && !is_string($deliveryLandmark)) {
    json_error('VALIDATION_ERROR', 'Patokan tambahan harus berupa teks', 422);
}

if ($hasCustomLandmark) {
    $deliveryLandmark = trim($deliveryLandmark);

    if (mb_strlen($deliveryLandmark) > 300) {
        json_error('VALIDATION_ERROR', 'Patokan tambahan maksimal 300 karakter', 422);
    }
}

/**
 * DELIVERY COORDINATES (WAJIB)
 * ============================
 * Latitude & longitude dari map picker frontend.
 * Validasi: delivery_coordinates_valid() dari functions/delivery.php
 * - Lat: -90 to 90
 * - Lng: -180 to 180
 * - Bukan (0, 0)
 * - Within service area radius (config)
 */
$latitude = $input['delivery_latitude'] ?? null;
$longitude = $input['delivery_longitude'] ?? null;

if ($latitude === null || $longitude === null) {
    json_error(
        'DELIVERY_LOCATION_REQUIRED',
        'Pilih titik lokasi pengiriman pada peta',
        422
    );
}

if (!delivery_coordinates_valid($latitude, $longitude)) {
    json_error(
        'VALIDATION_ERROR',
        'Koordinat lokasi pengiriman tidak valid',
        422
    );
}

$hasCoordinates = true; // Selalu true karena mode map wajib

/* =========================================
   2. VALIDASI SCHEDULED_AT (PRE-ORDER)
   ========================================= */

/**
 * VALIDASI START_TIME
 * ===================
 * validate_scheduled_at() dari functions/bookings.php:
 * - Parse ISO 8601 string
 * - Jika null: return null (instant booking = now)
 * - Jika past: max 5 menit tolerance (clock drift)
 * - Return DateTimeImmutable (Asia/Jakarta timezone)
 *
 * Timezone: Asia/Jakarta (WIB)
 */
$timeZone = new DateTimeZone('Asia/Jakarta');

$scheduledAt = validate_scheduled_at($input['scheduled_at'] ?? null);

$startDt = $scheduledAt ?? new DateTimeImmutable('now', $timeZone);

/* =========================================
   3. VALIDASI PAYMENT METHOD
   ========================================= */

/**
 * PAYMENT METHOD
 * ==============
 * Allowed: 'QRIS', 'Cash' (Transfer Bank removed)
 *
 * PRE-ORDER RULE:
 * Jika scheduled_at != null (pre-order) -> HARUS QRIS
 * Cash hanya untuk instant booking (bayar saat delivery)
 */
$paymentMethod = $input['payment_method'] ?? '';
$allowedMethods = ['QRIS', 'Cash'];

if (!is_string($paymentMethod) || !in_array($paymentMethod, $allowedMethods, true)) {
    json_error('VALIDATION_ERROR', 'Metode pembayaran harus salah satu dari QRIS atau Cash', 422);
}

// Pre-order hanya support QRIS
if ($scheduledAt !== null && $paymentMethod !== 'QRIS') {
    json_error('INVALID_PAYMENT_METHOD', 'Pre-order hanya mendukung pembayaran QRIS', 422);
}

/* =========================================
   4. VALIDASI ITEMS (DEVICES TO RENT)
   ========================================= */

/**
 * RAW ITEMS VALIDATION
 * ====================
 * - Harus array list (indexed array, bukan associative)
 * - Minimal 1 item
 */
$rawItems = $input['items'] ?? null;

if (!is_array($rawItems) || !array_is_list($rawItems) || count($rawItems) < 1) {
    json_error('VALIDATION_ERROR', 'Minimal 1 perangkat dalam satu booking', 422);
}

/**
 * PER-ITEM VALIDATION & NORMALIZATION
 * ===================================
 * Loop setiap item, validasi, build $validatedItems array.
 */
$validatedItems = [];
$deviceIds = [];

foreach ($rawItems as $index => $item) {

    /**
     * ITEM HARUS OBJECT (ASSOCIATIVE ARRAY)
     * =====================================
     * array_is_list($item) = true untuk indexed array
     * Kita butuh associative array (object JSON)
     */
    if (!is_array($item) || array_is_list($item)) {
        json_error(
            'VALIDATION_ERROR',
            "Item pada indeks ke-{$index} harus berupa objek",
            422
        );
    }

    /**
     * DEVICE_ID
     * =========
     * Integer >= 1
     */
    $deviceId = $item['device_id'] ?? null;

    if (!is_int($deviceId) || $deviceId < 1) {
        json_error(
            'VALIDATION_ERROR',
            'device_id pada setiap item harus berupa bilangan bulat minimal 1',
            422
        );
    }

    /**
     * LEGACY FIELD CHECKS
     * ===================
     * duration_hours: deprecated, gunakan duration_days
     * package_id: deprecated, sistem tidak pakai paket lagi
     */
    if (array_key_exists('duration_hours', $item)) {
        json_error(
            'VALIDATION_ERROR',
            'Gunakan duration_days untuk durasi sewa harian',
            422
        );
    }

    if (array_key_exists('package_id', $item)) {
        json_error('VALIDATION_ERROR', 'Sistem tidak lagi menggunakan paket rental', 422);
    }

    /**
     * DURATION_DAYS
     * =============
     * Integer 1-7 hari (max 7 hari per rental)
     */
    $durationDays = $item['duration_days'] ?? null;

    if (!is_int($durationDays) || $durationDays < 1 || $durationDays > 7) {
        json_error('VALIDATION_ERROR', "Durasi untuk device ID {$deviceId} harus 1-7 hari", 422);
    }

    /**
     * EXPECTED_PRICE_PER_DAY
     * ======================
     * Harga yang disetujui customer (dari UI).
     * Validasi:
     * - Numeric (int atau float)
     * - Finite (bukan NaN/Infinity)
     * - > 0
     * - <= 99,999,999.99 (NUMERIC(10,2) max)
     * - Max 2 decimal places (presisi Rupiah)
     */
    $expectedPrice = $item['expected_price_per_day'] ?? null;

    if (
        (!is_int($expectedPrice) && !is_float($expectedPrice)) ||
        !is_finite((float) $expectedPrice) ||
        $expectedPrice <= 0 ||
        $expectedPrice > 99999999.99
    ) {
        json_error('VALIDATION_ERROR', "Harga untuk device ID {$deviceId} tidak valid", 422);
    }

    // Cek presisi 2 desimal (NUMERIC(10,2))
    if (round((float) $expectedPrice, 2) !== (float) $expectedPrice) {
        json_error('VALIDATION_ERROR', 'Harga perangkat maksimal memiliki dua angka desimal', 422);
    }

    /**
     * COLLECT FOR LATER
     * =================
     */
    $deviceIds[] = $deviceId;

    $validatedItems[] = [
        'device_id' => $deviceId,
        'duration_days' => $durationDays,
        'expected_price_per_day' => (float) $expectedPrice
    ];
}

/**
 * DUPLICATE DEVICE_ID CHECK
 * =========================
 * Tidak boleh ada device_id ganda dalam satu booking.
 * array_unique() remove duplicates, compare count.
 */
if (count($deviceIds) !== count(array_unique($deviceIds))) {
    json_error('VALIDATION_ERROR', 'Tidak boleh ada device_id yang duplikat dalam satu pesanan', 422);
}

/**
 * SORT BY DEVICE_ID ASC (DEADLOCK PREVENTION)
 * ===========================================
 * Urutkan item menurut device_id naik SEBELUM loop insert rental.
 * Alasan: lock_device() lock row device dengan FOR UPDATE.
 * Jika transaksi paralel lock device beda urutan -> deadlock.
 * Sorting konsisten = deadlock prevention.
 */
usort($validatedItems, fn(array $a, array $b): int => $a['device_id'] <=> $b['device_id']);

/* =========================================
   5. PREPARE DATABASE FORMATS
   ========================================= */

/**
 * START TIME FOR DB
 * =================
 * Format: 'Y-m-d H:i:sP' (ISO 8601 dengan timezone offset)
 * Contoh: 2024-01-15 10:00:00+07:00
 */
$startTimedb = $startDt->format('Y-m-d H:i:sP');

/**
 * MAX ACTIVE BOOKINGS LIMIT
 * =========================
 * Dari env BOOKING_MAX_ACTIVE (default 2).
 * Filter false/empty -> fallback 2.
 */
$maxActiveBookings = (int) (env('BOOKING_MAX_ACTIVE', 2) ?: 2);

/* =========================================
   6. DELIVERY QUOTE VALIDATION
   ========================================= */

/**
 * SHIPPING COST CALCULATION
 * =========================
 * Hanya jika shipping_enabled() = true (config).
 *
 * Frontend HARUS kirim expected_shipping_cost (dari quote sebelumnya).
 * Backend recalculate quote & bandingkan.
 * Jika beda -> 409 SHIPPING_COST_CHANGED dengan quote terbaru.
 */
$shippingCost = 0;
$deliveryDistanceMeters = null;
$deliveryDurationSeconds = null;

if (shipping_enabled()) {

    $expectedShippingCost = $input['expected_shipping_cost'] ?? null;

    if (!is_int($expectedShippingCost) || $expectedShippingCost < 0) {
        json_error('SHIPPING_QUOTE_REQUIRED', 'Please calculate the shipping cost before checkout.', 422);
    }

    try {
        /**
         * GET DELIVERY QUOTE
         * ==================
         * get_delivery_quote(lat, lng) dari functions/delivery.php:
         * - Haversine distance dari warehouse
         * - Check service area radius
         * - Calculate shipping cost by tier
         * - Estimate duration
         * Return: ['shipping_cost', 'distance_meters', 'duration_seconds', 'within_radius']
         */
        $deliveryQuote = get_delivery_quote(
            (float) $latitude,
            (float) $longitude
        );

    } catch (Throwable $e) {
        error_log('Checkout Delivery Quote Error: ' . $e->getMessage());
        json_error('DELIVERY_QUOTE_UNAVAILABLE', 'Unable to calculate shipping cost.', 503);
    }

    $shippingCost = $deliveryQuote['shipping_cost'];
    $deliveryDistanceMeters = $deliveryQuote['distance_meters'];
    $deliveryDurationSeconds = $deliveryQuote['duration_seconds'];

    /**
     * VALIDATE SHIPPING COST MATCH
     * ============================
     * Frontend quote harus match backend calculation (prevent tampering).
     */
    if ($expectedShippingCost !== $shippingCost) {
        json_response([
            'success' => false,
            'code' => 'SHIPPING_COST_CHANGED',
            'message' => 'Shipping cost has changed. Please review your order total.',
            'data' => $deliveryQuote
        ], 409);
    }
}

/* =========================================
   7. DATABASE TRANSACTION
   ========================================= */

try {

    /**
     * EXPIRE UNPAID BOOKINGS (CLEANUP)
     * ================================
     * expire_unpaid_bookings() dari functions/bookings.php:
     * - Update booking: payment Expired -> booking Cancelled
     * - Release device slots (rental status -> Cancelled)
     * - Hanya untuk booking lama yang belum bayar
     */
    expire_unpaid_bookings($pdo);

    /**
     * ADDITIONAL NOTES (OPTIONAL)
     * ===========================
     * Max 300 karakter.
     */
    $additionalNotes = $input['additional_notes'] ?? '';

    if (!is_string($additionalNotes) || mb_strlen($additionalNotes) > 300) {
        json_error('VALIDATION_ERROR', 'Catatan maksimal 300 karakter', 422);
    }

    $additionalNotes = trim($additionalNotes);

    /**
     * BEGIN TRANSACTION
     * =================
     * Semua operasi DB dalam transaksi atomic.
     */
    $pdo->beginTransaction();

    /* -----------------------------------------
       7.1 LOCK & VALIDATE CUSTOMER
       ----------------------------------------- */

    /**
     * LOCK CUSTOMER ROW (FOR UPDATE)
     * ==============================
     * SELECT ... FOR UPDATE pada users table.
     * Mencegah concurrent modification profil (identity, address, dll).
     * Ambil field yang dibutuhkan untuk validasi.
     */
    $stmtUser = $pdo->prepare(
        "SELECT
            user_id,
            role,
            full_name,
            phone,
            address,
            identity_doc_type,
            identity_doc_url,
            identity_status
        FROM users
        WHERE user_id = :customer_id
        FOR UPDATE"
    );
    $stmtUser->execute(['customer_id' => $customerId]);
    $user = $stmtUser->fetch();

    /**
     * VALIDASI: USER EXIST & ROLE CUSTOMER
     * ====================================
     */
    if (!$user || $user['role'] != 'customer') {
        $pdo->rollBack();
        json_error('FORBIDDEN', 'Akun tidak diizinkan melakukan pemesanan', 403);
    }

    /**
     * CHECK CUSTOMER ORDER BLOCK REASON
     * =================================
     * customer_order_block_reason() dari functions/bookings.php:
     * Return string reason jika blocked, null jika OK.
     * Reasons:
     * - 'unpaid_late_fee': ada denda belum bayar
     * - 'overdue_rental': ada rental overdue
     * - 'unpaid_booking': ada booking belum bayar (tapi sudah handle terpisah)
     */
    $orderBlockReason = customer_order_block_reason($pdo, $customerId);

    if ($orderBlockReason !== null) {
        $pdo->rollBack();

        if ($orderBlockReason === 'unpaid_late_fee') {
            json_error('UNPAID_LATE_FEE', 'Please settle your outstanding late fee before placing a new order', 409);
        }

        json_error('CUSTOMER_HAS_OVERDUE_RENTAL', 'Please return your overdue PlayStation and settle any late fee before ordering', 409);
    }

    /**
     * VALIDASI PROFILE COMPLETE
     * =========================
     * full_name & phone wajib tidak kosong.
     */
    if (trim((string) $user['full_name']) === '' || trim((string) $user['phone']) === '') {
        $pdo->rollBack();
        json_error('PROFILE_INCOMPLETE', 'Lengkapi nama dan nomor telepon sebelum checkout', 422);
    }

    /**
     * VALIDASI IDENTITY DOCUMENT UPLOADED
     * ===================================
     * identity_doc_type & identity_doc_url wajib ada.
     */
    if (empty($user['identity_doc_type']) || trim((string) ($user['identity_doc_url'] ?? '')) === '') {
        $pdo->rollBack();
        json_error('IDENTITY_REQUIRED', 'Upload your identity document in My Profile before checkout.', 422);
    }

    /**
     * VALIDASI IDENTITY VERIFIED
     * ==========================
     * identity_status HARUS 'Verified'.
     * Pending/Rejected/Missing -> block checkout.
     */
    if ($user['identity_status'] !== 'Verified') {

        $identityMessage = match ($user['identity_status']) {
            'Pending' => 'Please wait for admin identity verification before checkout.',
            'Rejected' => 'Your identity was rejected. Update your identity document in My Profile.',
            default => 'Identity verification is required before checkout.'
        };

        $pdo->rollBack();

        json_error('IDENTITY_NOT_VERIFIED', $identityMessage, 403);
    }

    /* -----------------------------------------
       7.2 BUILD ADDRESS SNAPSHOT
       ----------------------------------------- */

    /**
     * PROFILE ADDRESS
     * ===============
     */
    $profileAddress = trim((string) ($user['address'] ?? ''));

    /**
     * LANDMARK
     * ========
     * Custom landmark jika dikirim, else empty.
     */
    $landmark = $hasCustomLandmark ? $deliveryLandmark : '';

    /**
     * ADDRESS SNAPSHOT
     * ================
     * Custom address jika dikirim, else profile address.
     * Jika keduanya kosong DAN shipping enabled -> error.
     * Jika keduanya kosong DAN shipping disabled -> default text.
     */
    $addressSnapshot = $hasCustomAddress ? $deliveryAddress : $profileAddress;

    if ($addressSnapshot === '') {

        if (shipping_enabled()) {
            $pdo->rollBack();

            json_error(
                'DELIVERY_ADDRESS_REQUIRED',
                'Please complete your delivery address.',
                422
            );
        }

        $addressSnapshot = 'Titik pengiriman dipilih melalui peta';
    }

    /**
     * APPEND LANDMARK TO SNAPSHOT
     * ===========================
     */
    if ($landmark !== '') {
        $addressSnapshot .= ' - Patokan: ' . $landmark;
    }

    /**
     * SAVE COORDINATES
     * ================
   * Mode map wajib -> selalu simpan koordinat.
     */
    $saveCoordinates = $hasCoordinates;

    /* -----------------------------------------
       7.3 CHECK UNPAID BOOKING
       ----------------------------------------- */

    /**
     * GET UNPAID BOOKING
     * ==================
     * get_unpaid_booking() dari functions/bookings.php:
     * Cari booking customer dengan payment_status = 'Pending' & not expired.
     * Return booking data atau null.
     */
    $unpaidBooking = get_unpaid_booking($pdo, $customerId);

    if ($unpaidBooking !== null) {
        $pdo->rollBack();

        json_response([
            'success' => false,
            'code' => 'UNPAID_BOOKING_EXISTS',
            'message' => 'Selesaikan pembayaran sebelumnya sebelum membuat booking baru',
            'data' => $unpaidBooking
        ], 409);
    }

    /* -----------------------------------------
       7.4 CHECK ACTIVE BOOKINGS LIMIT
       ----------------------------------------- */

    /**
     * COUNT ACTIVE BOOKINGS
     * =====================
     * Active = rental_status IN ('Booked', 'Rented', 'Overdue')
     * AND payment_status NOT IN ('Expired', 'Rejected', 'Cancelled')
     * AND (payment_status <> 'Pending' OR not expired)
     *
     * Join: booking -> payment -> rental
     * Distinct booking_id (satu booking bisa multi rental/device)
     */
    $stmtActive = $pdo->prepare(
        "SELECT COUNT(DISTINCT b.booking_id)
         FROM booking b
         JOIN payment p ON p.booking_id = b.booking_id
         JOIN rental r ON r.booking_id = b.booking_id
         WHERE b.customer_id = :customer_id
           AND r.rental_status IN (
               'Booked', 'Rented', 'Overdue'
           )
           AND p.payment_status NOT IN (
               'Expired', 'Rejected', 'Cancelled'
           )
           AND (
               p.payment_status <> 'Pending'
               OR p.payment_expires_at IS NULL
               OR p.payment_expires_at > statement_timestamp()
           )"
    );

    $stmtActive->execute(['customer_id' => $customerId]);
    $activeBookings = (int) $stmtActive->fetchColumn();

    /**
     * ENFORCE LIMIT
     * =============
     * Jika >= maxActiveBookings -> 429 BOOKING_LIMIT_REACHED
     */
    if ($activeBookings >= $maxActiveBookings) {
        $pdo->rollBack();
        json_error('BOOKING_LIMIT_REACHED', "Pelanggan sudah memiliki {$maxActiveBookings} booking aktif", 429);
    }

    /* -----------------------------------------
       7.5 PAYMENT WINDOW CONFIG
       ----------------------------------------- */

    /**
     * PAYMENT WINDOW MINUTES
     * ======================
     * Dari env PAYMENT_WINDOW_MINUTES (default 5).
     * Validasi: positive integer.
     *
     * Cash: window = NULL (no expiry, bayar saat delivery)
     * QRIS: window = configured minutes
     */
    $paymentWindow = filter_var(
        env('PAYMENT_WINDOW_MINUTES', 5),
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );

    if ($paymentWindow === false) {
        throw new RuntimeException('PAYMENT_WINDOW_MINUTES harus berupa bilangan bulat positif');
    }

    $windowMinutes = $paymentMethod === 'Cash' ? null : $paymentWindow;

    /* -----------------------------------------
       7.6 INSERT BOOKING
       ----------------------------------------- */

    /**
     * INSERT BOOKING
     * ==============
     * Fields:
     * - customer_id
     * - scheduled_at (nullable, untuk pre-order)
     * - address_snapshot (combined address + landmark)
     * - delivery_latitude/longitude (nullable, mode map)
     * - delivery_distance_meters/duration_seconds (dari quote)
     * - shipping_cost (dari quote)
     * - additional_notes (nullable)
     *
     * RETURNING: booking_id, booking_code (auto-generated)
     */
    $stmtBooking = $pdo->prepare(
        "INSERT INTO booking (
            customer_id,
            scheduled_at,
            address_snapshot,
            delivery_latitude,
            delivery_longitude,
            delivery_distance_meters,
            delivery_duration_seconds,
            shipping_cost,
            additional_notes
        )
        VALUES (
            :customer_id,
            :scheduled_at,
            :address_snapshot,
            :delivery_latitude,
            :delivery_longitude,
            :delivery_distance_meters,
            :delivery_duration_seconds,
            :shipping_cost,
            :additional_notes
        )
        RETURNING booking_id, booking_code"
    );

    $stmtBooking->execute([
        'customer_id' => $customerId,
        'scheduled_at' => $scheduledAt?->format('Y-m-d H:i:sP'),
        'address_snapshot' => $addressSnapshot,
        'delivery_latitude' => $saveCoordinates ? (string) $latitude : null,
        'delivery_longitude' => $saveCoordinates ? (string) $longitude : null,
        'delivery_distance_meters' => $deliveryDistanceMeters,
        'delivery_duration_seconds' => $deliveryDurationSeconds,
        'shipping_cost' => $shippingCost,
        'additional_notes' => $additionalNotes !== '' ? $additionalNotes : null
    ]);

    $bookingRow = $stmtBooking->fetch();

    if (!$bookingRow) {
        throw new RuntimeException('Gagal membuat booking');
    }

    $bookingId = (int) $bookingRow['booking_id'];
    $bookingCode = (string) $bookingRow['booking_code'];

    /* -----------------------------------------
       7.7 INSERT PAYMENT
       ----------------------------------------- */

    /**
     * INSERT PAYMENT
     * ==============
     * - booking_id
     * - payment_method (QRIS/Cash)
     * - payment_status = 'Pending'
     * - payment_expires_at:
     *   - Cash: NULL
     *   - QRIS: clock_timestamp() + windowMinutes * INTERVAL '1 minute'
     *
     * RETURNING:
     * - payment_status
     * - payment_expires_at (formatted ISO 8601)
     * - seconds_left (CEIL epoch diff, min 0)
     */
    $stmtPayment = $pdo->prepare(
        "INSERT INTO payment (booking_id, payment_method, payment_status, payment_expires_at)
         VALUES (:booking_id, :payment_method, 'Pending', clock_timestamp() + CAST(:window AS INTEGER) * INTERVAL '1 minute')
         RETURNING
             payment_status,
             to_char(
                 payment_expires_at,
                 'YYYY-MM-DD\"T\"HH24:MI:SSTZH:TZM'
             ) AS payment_expires_at,
             CASE
                 WHEN payment_expires_at IS NULL THEN NULL
                 ELSE GREATEST(
                     0,
                     CEIL(EXTRACT(EPOCH FROM (
                         payment_expires_at - clock_timestamp()
                     )))
                 )::INTEGER
             END AS seconds_left"
    );

    $stmtPayment->bindValue(':booking_id', $bookingId, PDO::PARAM_INT);
    $stmtPayment->bindValue(':payment_method', $paymentMethod, PDO::PARAM_STR);
    $stmtPayment->bindValue(
        ':window',
        $windowMinutes,
        $windowMinutes === null ? PDO::PARAM_NULL : PDO::PARAM_INT
    );
    $stmtPayment->execute();
    $payment = $stmtPayment->fetch();

    if (!$payment) {
        throw new RuntimeException('Gagal membuat data pembayaran');
    }

    /* -----------------------------------------
       7.8 INSERT RENTALS (PER DEVICE)
       ----------------------------------------- */

    /**
     * PREPARE INSERT RENTAL STATEMENT
     * ===============================
     * Reused dalam loop untuk efisiensi (prepared once).
     * Fields:
     * - booking_id
     * - device_id
     * - start_time (same untuk semua device dalam booking)
     * - duration_hours = duration_days * 24
     * - price_per_day (dari device table, verified)
     *
     * RETURNING: rental_status (initial: 'Booked')
     */
    $stmtInsertRental = $pdo->prepare(
        "INSERT INTO rental (
            booking_id,
            device_id,
            start_time,
            duration_hours,
            price_per_day
        )
        VALUES (
            :booking_id,
            :device_id,
            :start_time,
            :duration_hours,
            :price_per_day
        )
        RETURNING rental_status"
    );

    $responseItems = [];
    $grandTotal = 0;

    /**
     * LOOP EACH VALIDATED ITEM
     * ========================
     * Device sudah di-sort by device_id ASC (deadlock prevention).
     */
    foreach ($validatedItems as $item) {
        $devId = $item['device_id'];

        /**
         * 1) LOCK DEVICE & CHECK EXISTENCE
         * ================================
         * lock_device() dari functions/devices.php:
         * SELECT ... FOR UPDATE pada device table.
         * Return device row atau false jika tidak ditemukan.
         */
        $device = lock_device($pdo, $devId);

        if (!$device) {
            $pdo->rollBack();
            json_error('NOT_FOUND', "Device dengan ID {$devId} tidak ditemukan", 404);
        }

        /**
         * 2) CHECK DEVICE MAINTENANCE
         * ===========================
         * Status 'Maintenance' -> tidak bisa disewa.
         */
        if ($device['status'] === 'Maintenance') {
            $pdo->rollBack();
            json_error('DEVICE_MAINTENANCE', "Device dengan ID {$devId} sedang dalam Maintenance (Perbaikan)", 409);
        }

        /**
         * 3) CHECK DEVICE HELD BY PREVIOUS RENTER (OVERDUE)
         * =================================================
         * device_is_held() dari functions/devices.php:
         * Cek apakah ada rental dengan device ini yang:
         * - rental_status IN ('Booked', 'Rented', 'Overdue')
         * - NOT Returned/Cancelled
         * - Payment not Expired/Rejected/Cancelled
         * Return true jika device masih "ditahan" penyewa sebelumnya.
         */
        if (device_is_held($pdo, $devId)) {
            $pdo->rollBack();
            json_error('DEVICE_OVERDUE', "Device dengan ID {$devId} masih belum dikembalikan oleh penyewa sebelumnya", 409);
        }

        /**
         * 4) CALCULATE & VALIDATE PRICE
         * =============================
         * duration_hours = duration_days * 24
         * price_per_day dari device table (actual current price)
         * expected_price_per_day dari customer input (agreed price)
         *
         * Compare dalam CENTS (integer) untuk avoid floating point issues:
         * actualPriceCents = round(pricePerDay * 100)
         * expectedPriceCents = round(expectedPrice * 100)
         * Harus SAMA PERSIS.
         */
        $durationDays = $item['duration_days'];
        $itemDuration = $durationDays * 24;

        // Harga aktual dari database
        $pricePerDay = (float) $device['price_per_day'];

        // Harga yang disetujui customer
        $expectedPrice = $item['expected_price_per_day'];

        // Bandingkan dalam satuan perseratus Rupiah (cents)
        $actualPriceCents = (int) round($pricePerDay * 100);
        $expectedPriceCents = (int) round($expectedPrice * 100);

        if ($actualPriceCents !== $expectedPriceCents) {
            $pdo->rollBack();

            json_error(
                'PRICE_CHANGED',
                'Harga perangkat telah berubah menjadi Rp' .
                number_format($pricePerDay, 2, ',', '.') .
                ' per hari. Hapus unit tersebut dari keranjang ' .
                'dan tambahkan kembali sebelum checkout.',
                409
            );
        }

        $itemTotal = $durationDays * $pricePerDay;

        /**
         * 5) CALCULATE END TIME FOR SLOT CHECK
         * ====================================
         * itemEndDt = startDt + itemDuration hours
         * Format untuk DB: 'Y-m-d H:i:sP'
         */
        $itemEndDt = $startDt->modify("+{$itemDuration} hours");
        $itemEndTimeDb = $itemEndDt->format('Y-m-d H:i:sP');

        /**
         * 6) SLOT CONFLICT CHECK
         * ======================
         * slot_is_free() dari functions/devices.php:
         * Cek apakah device available di range [startTimedb, itemEndTimeDb).
         * Consider:
         * - Shipped + Paid (being delivered)
         * - Delayed delivery (Booked + Confirmed + Paid + scheduled_at < now)
         * - Overdue rental
         * - Normal overlap: other.start < newEnd AND other.end > newStart
         */
        if (!slot_is_free($pdo, $devId, $startTimedb, $itemEndTimeDb)) {
            $pdo->rollBack();
            json_error('SLOT_TAKEN', "Jadwal untuk device_id {$devId} pada rentang waktu tersebut sudah terisi", 409);
        }

        /**
         * 7) INSERT RENTAL ROW
         * ====================
         */
        $stmtInsertRental->execute([
            'booking_id' => $bookingId,
            'device_id' => $devId,
            'start_time' => $startTimedb,
            'duration_hours' => $itemDuration,
            'price_per_day' => $pricePerDay
        ]);

        $rentalStatus = $stmtInsertRental->fetchColumn();

        $grandTotal += $itemTotal;

        /**
         * BUILD RESPONSE ITEM
         * ===================
         */
        $responseItems[] = [
            'device_id' => $devId,
            'duration_days' => $durationDays,
            'duration_hours' => $itemDuration,
            'price_per_day' => $pricePerDay,
            'end_time' => $itemEndDt->format('Y-m-d\TH:i:sP'),
            'total_cost' => $itemTotal,
            'rental_status' => $rentalStatus
        ];
    }

    /* -----------------------------------------
       7.9 CALCULATE FINAL TOTALS
       ----------------------------------------- */

    $rentalSubtotal = $grandTotal;
    $grandTotal = $rentalSubtotal + $shippingCost;

    /**
     * COMMIT TRANSACTION
     * ==================
     */
    $pdo->commit();

    /* -----------------------------------------
       7.10 SUCCESS RESPONSE
       ----------------------------------------- */

    /**
     * RESPONSE DATA
     * =============
     * Status 201 Created.
     * Include all booking details, items, payment info.
     */
    json_response([
        'success' => true,
        'data' => [
            'booking_code' => $bookingCode,
            'address_snapshot' => $addressSnapshot,
            'delivery_mode' => 'map',
            'delivery_landmark' => $landmark,
            'delivery_latitude' => (float) $latitude,
            'delivery_longitude' => (float) $longitude,
            'scheduled_at' => $scheduledAt?->format('Y-m-d\TH:i:sP'),
            'start_time' => $startDt->format('Y-m-d\TH:i:sP'),
            'payment_method' => $paymentMethod,
            'rental_subtotal' => $rentalSubtotal,
            'shipping_cost' => $shippingCost,
            'delivery_distance_meters' => $deliveryDistanceMeters,
            'delivery_duration_seconds' => $deliveryDurationSeconds,
            'total_cost' => $grandTotal,
            'items' => $responseItems,
            'payment' => [
                'status' => $payment['payment_status'],
                'expires_at' => $payment['payment_expires_at'],
                'seconds_left' => $payment['payment_expires_at'] !== null ? (int) $payment['seconds_left'] : null
            ]
        ]
    ], 201);

} catch (Throwable $e) {

    /**
     * ERROR HANDLING & ROLLBACK
     * =========================
     */
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log("Booking Create API Error: " . $e->getMessage());
    json_error('SERVER_ERROR', 'Terjadi kesalahan internal pada server', 500);
}