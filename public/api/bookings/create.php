<?php

require __DIR__ . '/../../../app/includes/bootstrap.php';
require_once __DIR__ . '/../../../app/functions/bookings.php';
require_once __DIR__ . '/../../../app/functions/delivery.php';

// 1. Memastikan metode harus POST dan baca JSON body
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('METHOD_NOT_ALLOWED', 'Metode HTTP tidak diizinkan. Gunakan metode POST', 405);
}

$auth = require_login(['customer']);

$customerId = filter_var($auth['user_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

if ($customerId === false || $customerId === null) {
    json_error('UNAUTHORIZED', 'Sesi pelanggan tidak valid', 401);
}

$input = read_json_body();

$deliveryMode = $input['delivery_mode'] ?? 'map';

if ($deliveryMode !== 'map') {
    json_error('VALIDATION_ERROR', 'Metode lokasi pengiriman tidak valid. Harus menggunakan peta.', 422);
}


//Lokasi pengiriman dari order form, jika tidak dikirim, gunakan alamat yang ada di profil customer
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

// Landmark/patokan tambahan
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

$latitude = $input['delivery_latitude'] ?? null;
$longitude = $input['delivery_longitude'] ?? null;

$hasLatitude = $latitude !== null;
$hasLongitude = $longitude !== null;

if ($latitude === null || $longitude === null) {
    json_error(
        'DELIVERY_LOCATION_REQUIRED',
        'Pilih titik lokasi pengiriman pada peta',
        422
    );
}

if (!delivery_coordinates_valid(
    $latitude,
    $longitude
)) {
    json_error(
        'VALIDATION_ERROR',
        'Koordinat lokasi pengiriman tidak valid',
        422
    );
}

$hasCoordinates = true;

// c. Validasi start_time (Wajib, format YYYY-MM-DDTHH:MM:SS, maksimal 5 menit di masa lalu)
$timeZone = new DateTimeZone('Asia/Jakarta');

$scheduledAt = validate_scheduled_at($input['scheduled_at'] ?? null);

$startDt = $scheduledAt ?? new DateTimeImmutable('now', $timeZone);

// d. Validasi payment_method (Salah satu dari QRIS, Transfer Bank, Cash)
$paymentMethod = $input['payment_method'] ?? '';
$allowedMethods = ['QRIS', 'Cash'];
if (!is_string($paymentMethod) || !in_array($paymentMethod, $allowedMethods, true)) {
    json_error('VALIDATION_ERROR', 'Metode pembayaran harus salah satu dari QRIS atau Cash', 422);
}

//Pre order sementara hanya mendukung QRIS
if ($scheduledAt !== null && $paymentMethod !== 'QRIS') {
    json_error('INVALID_PAYMENT_METHOD', 'Pre-order hanya mendukung pembayaran QRIS', 422);
}

// e. Validasi daftar perangkat rental
$rawItems = $input['items'] ?? null;

if (!is_array($rawItems) || !array_is_list($rawItems) || count($rawItems) < 1) {
    json_error('VALIDATION_ERROR', 'Minimal 1 perangkat dalam satu booking', 422);
}

$validatedItems = [];
$deviceIds = [];

foreach ($rawItems as $index => $item) {
    if (!is_array($item) || array_is_list($item)) {
        json_error(
            'VALIDATION_ERROR',
            "Item pada indeks ke-{$index} harus berupa objek",
            422
        );
    }

    $deviceId = $item['device_id'] ?? null;

    if (!is_int($deviceId) || $deviceId < 1) {
        json_error(
            'VALIDATION_ERROR',
            'device_id pada setiap item harus berupa bilangan bulat minimal 1',
            422
        );
    }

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


    $durationDays = $item['duration_days'] ?? null;

    if (!is_int($durationDays) || $durationDays < 1 || $durationDays > 7) {
        json_error('VALIDATION_ERROR', "Durasi untuk device ID {$deviceId} harus 1-7 hari", 422);
    }

    // Validasi harga yang disetujui customer.
    $expectedPrice = $item['expected_price_per_day'] ?? null;

    if ((!is_int($expectedPrice) && !is_float($expectedPrice)) || !is_finite((float) $expectedPrice) ||
        $expectedPrice <= 0 ||
        $expectedPrice > 99999999.99
    ) {
        json_error('VALIDATION_ERROR', "Harga untuk device ID {$deviceId} tidak valid",422);
    }

    // Sesuaikan presisi dengan NUMERIC(10, 2).
    if (round((float) $expectedPrice, 2) !== (float) $expectedPrice) {
        json_error('VALIDATION_ERROR', 'Harga perangkat maksimal memiliki dua angka desimal',422);
    }

    $deviceIds[] = $deviceId;

    $validatedItems[] = [
        'device_id' => $deviceId,
        'duration_days' => $durationDays,
        'expected_price_per_day' => (float) $expectedPrice
    ];
}

// Cek device_id ganda
if (count($deviceIds) !== count(array_unique($deviceIds))) {
    json_error('VALIDATION_ERROR', 'Tidak boleh ada device_id yang duplikat dalam satu pesanan', 422);
}

// Urutkan item menurut device_id naik untuk mencegah deadlock saat lock_device()
usort($validatedItems, fn(array $a, array $b): int => $a['device_id'] <=> $b['device_id']);

// Format waktu mulai untuk database
$startTimedb = $startDt->format('Y-m-d H:i:sP');
$maxActiveBookings = (int) (env('BOOKING_MAX_ACTIVE', 2) ?: 2);


/* ========================================
   Delivery Quote Validation
   ======================================== */

$shippingCost = 0;

$deliveryDistanceMeters = null;

$deliveryDurationSeconds = null;

if (shipping_enabled()) {

    $expectedShippingCost =
        $input['expected_shipping_cost'] ?? null;

    if (!is_int($expectedShippingCost) || $expectedShippingCost < 0) {
        json_error('SHIPPING_QUOTE_REQUIRED', 'Please calculate the shipping cost before checkout.', 422);
    }

    try {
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

    if ($expectedShippingCost !== $shippingCost) {
        json_response([
            'success' => false,
            'code' => 'SHIPPING_COST_CHANGED',
            'message' => 'Shipping cost has changed. Please review your order total.',
            'data' => $deliveryQuote
        ], 409);
    }
}

// 3. Transaksi Database
try {
    expire_unpaid_bookings($pdo);

    $additionalNotes = $input['additional_notes'] ?? '';

    if (!is_string($additionalNotes) || mb_strlen($additionalNotes) > 300) {
        json_error('VALIDATION_ERROR', 'Catatan maksimal 300 karakter', 422);
    }

    $additionalNotes = trim($additionalNotes);

    $pdo->beginTransaction();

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

    if (!$user || $user['role'] != 'customer') {
        $pdo->rollBack();
        json_error('FORBIDDEN', 'Akun tidak diizinkan melakukan pemesanan', 403);
    }

    $orderBlockReason = customer_order_block_reason($pdo, $customerId);

    if ($orderBlockReason !== null) {
        $pdo->rollBack();

        if ($orderBlockReason === 'unpaid_late_fee') {
            json_error('UNPAID_LATE_FEE', 'Please settle your outstanding late fee ' . 'before placing a new order', 409);
        }

        json_error('CUSTOMER_HAS_OVERDUE_RENTAL', 'Please return your overdue PlayStation ' . 'and settle any late fee before ordering', 409);
    }

    // Pastikan profil data lengkap
    if (trim((string) $user['full_name']) === '' || trim((string) $user['phone']) === '') {
        $pdo->rollBack();
        json_error('PROFILE_INCOMPLETE', 'Lengkapi nama dan nomor telepon sebelum checkout', 422);
    }


    if (empty($user['identity_doc_type']) || trim((string) ($user['identity_doc_url'] ?? '')) === '') {
        $pdo->rollBack();
        json_error('IDENTITY_REQUIRED', 'Upload your identity document in My Profile before checkout.', 422);
    }

    if ($user['identity_status'] !== 'Verified') {

        $identityMessage = match ($user['identity_status']) {
            'Pending' => 'Please wait for admin identity verification before checkout.',
            'Rejected' => 'Your identity was rejected. Update your identity document in My Profile.',
            default => 'Identity verification is required before checkout.'
        };

        $pdo->rollBack();

        json_error('IDENTITY_NOT_VERIFIED', $identityMessage,403);
    }


    $profileAddress = trim(
        (string) ($user['address'] ?? '')
    );

    $landmark = $hasCustomLandmark
        ? $deliveryLandmark
        : '';

    $addressSnapshot = $hasCustomAddress
        ? $deliveryAddress
        : $profileAddress;

    if ($addressSnapshot === '') {

        if (shipping_enabled()) {
            $pdo->rollBack();

            json_error(
                'DELIVERY_ADDRESS_REQUIRED',
                'Please complete your delivery address.',
                422
            );
        }

        $addressSnapshot =
            'Titik pengiriman dipilih melalui peta';
    }

    if ($landmark !== '') {
        $addressSnapshot .=
            ' - Patokan: ' . $landmark;
    }

    // Koordinat selalu disimpan karena mode peta wajib
    $saveCoordinates = $hasCoordinates;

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

    // Batasi jumlah booking aktif
    $stmtActive = $pdo->prepare(
        "SELECT COUNT(DISTINCT b.booking_id)
     FROM booking b
     JOIN payment p
        ON p.booking_id = b.booking_id
     JOIN rental r
        ON r.booking_id = b.booking_id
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

    if ($activeBookings >= $maxActiveBookings) {
        $pdo->rollBack();
        json_error('BOOKING_LIMIT_REACHED', "Pelanggan sudah memiliki {$maxActiveBookings} booking aktif", 429);
    }

    $paymentWindow = filter_var(
        env('PAYMENT_WINDOW_MINUTES', 5),
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );

    if ($paymentWindow === false) {
        throw new RuntimeException('PAYMENT_WINDOW_MINUTES harus berupa bilangan bulat positif');
    }

    $windowMinutes = $paymentMethod === 'Cash' ? null : $paymentWindow;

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
    $stmtPayment->bindValue(':window', $windowMinutes, $windowMinutes === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
    $stmtPayment->execute();
    $payment = $stmtPayment->fetch();

    if (!$payment) {
        throw new RuntimeException('Gagal membuat data pembayaran');
    }

    // Menyiapkan prepared statement untuk paket dan insert rental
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

    foreach ($validatedItems as $item) {
        $devId = $item['device_id'];

        // 1) Kunci baris device dan cek keberadaannya (404)
        $device = lock_device($pdo, $devId);
        if (!$device) {
            $pdo->rollBack();
            json_error('NOT_FOUND', "Device dengan ID {$devId} tidak ditemukan", 404);
        }

        // 2) Cek apakah device sedang Maintenance (409)
        if ($device['status'] === 'Maintenance') {
            $pdo->rollBack();
            json_error('DEVICE_MAINTENANCE', "Device dengan ID {$devId} sedang dalam Maintenance (Perbaikan)", 409);
        }

        // 3) Cek apakah device masih ditahan penyewa sebelumnya / Overdue (409)
        if (device_is_held($pdo, $devId)) {
            $pdo->rollBack();
            json_error('DEVICE_OVERDUE', "Device dengan ID {$devId} masih belum dikembalikan oleh penyewa sebelumnya", 409);
        }

        // Hitung harga sewa berdasarkan durasi harian.
        $durationDays = $item['duration_days'];
        $itemDuration = $durationDays * 24;

        // Harga aktual dari database.
        $pricePerDay = (float) $device['price_per_day'];

        // Harga yang disetujui customer.
        $expectedPrice = $item['expected_price_per_day'];

        // Bandingkan harga dalam satuan perseratus Rupiah.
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

        // Tentukan waktu selesai penyewaan.
        $itemEndDt = $startDt->modify("+{$itemDuration} hours");
        $itemEndTimeDb = $itemEndDt->format('Y-m-d H:i:sP');

        // 5) Cek apakah jadwal bentrok dengan rental lain yang belum Returned (409 SLOT_TAKEN)
        if (!slot_is_free($pdo, $devId, $startTimedb, $itemEndTimeDb)) {
            $pdo->rollBack();
            json_error('SLOT_TAKEN', "Jadwal untuk device_id {$devId} pada rentang waktu tersebut sudah terisi", 409);
        }

        // 6) Insert baris rental

        $stmtInsertRental->execute([
            'booking_id' => $bookingId,
            'device_id' => $devId,
            'start_time' => $startTimedb,
            'duration_hours' => $itemDuration,
            'price_per_day' => $pricePerDay 
        ]);

        $rentalStatus = $stmtInsertRental->fetchColumn();

        $grandTotal += $itemTotal;

        $responseItems[] = [
            'device_id' => $devId,
            'duration_days' => $durationDays,
            'duration_hours' => $itemDuration,
            'price_per_day' => $pricePerDay,
            'end_time' => $itemEndDt->format(
                'Y-m-d\TH:i:sP'
            ),
            'total_cost' => $itemTotal,
            'rental_status' => $rentalStatus
        ];

    }

    $rentalSubtotal = $grandTotal;

    $grandTotal = $rentalSubtotal + $shippingCost;

    // Menyelesaikan transaksi
    $pdo->commit();

    // Kirim respons sukses dengan status 201 Created
    json_response([
        'success' => true,
        'data' => [
            'booking_code'   => $bookingCode,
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
            'items'          => $responseItems,
            'payment' => [
                'status' => $payment['payment_status'],
                'expires_at' => $payment['payment_expires_at'],
                'seconds_left' => $payment['payment_expires_at'] !== null ? (int) $payment['seconds_left'] : null,
            ]
        ]
    ], 201);

} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log("Booking Create API Error: " . $e->getMessage());
    json_error('SERVER_ERROR', 'Terjadi kesalahan internal pada server', 500);
}