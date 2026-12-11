<?php
/**
 * @file bookings.php
 * @description Fungsi-fungsi untuk mengelola data booking dan rental pelanggan.
 *
 * Catatan: Kode asli dipertahankan 100%, hanya ditambahkan dokumentasi komentar inline.
 * @author NovaPS Team
 * @version 1.0.0
 */

declare(strict_types=1);

/**
 * Mengambil satu booking customer yang masih menunggu pembayaran (khusus metode QRIS).
 * Digunakan untuk menampilkan status pembayaran yang sedang berjalan di dashboard/UI.
 *
 * @param PDO $pdo Koneksi database.
 * @param int $customerId ID pelanggan.
 * @return array|null Data booking atau null jika tidak ditemukan.
 */
function get_unpaid_booking(PDO $pdo, int $customerId): ?array
{
    // Menyiapkan query untuk mencari booking pending dengan metode QRIS yang belum kadaluarsa
    $stmt = $pdo->prepare(
        "SELECT
            b.booking_code,
            p.payment_method,
            p.payment_status,
            to_char(
                p.payment_expires_at,
                'YYYY-MM-DD\"T\"HH24:MI:SSTZH:TZM'
            ) AS expires_at,
            CASE
                WHEN p.payment_expires_at IS NULL THEN NULL
                ELSE GREATEST(
                    0,
                    CEIL(EXTRACT(EPOCH FROM (
                        p.payment_expires_at - statement_timestamp()
                    )))
                )::INTEGER
            END AS seconds_left,
            (
                SELECT COALESCE(SUM(r.total_cost), 0)
                FROM v_rental r
                WHERE r.booking_id = b.booking_id
            ) + b.shipping_cost AS total_cost
        FROM booking b
        JOIN payment p
            ON p.booking_id = b.booking_id
        WHERE b.customer_id = :customer_id
        AND b.fulfillment_status = 'Pending'
        AND p.payment_status = 'Pending'
        AND p.payment_method = 'QRIS'
        AND p.payment_expires_at > statement_timestamp()
        ORDER BY
            p.payment_expires_at ASC,
            b.booking_id ASC
        LIMIT 1"
    );

    // Eksekusi query dengan parameter customer_id
    $stmt->execute(['customer_id' => $customerId]);

    // Mengambil hasil fetch pertama
    $booking = $stmt->fetch();

    // Jika tidak ada booking yang sesuai, kembalikan null
    if (!$booking) {
        return null;
    }

    // Mengembalikan data dalam format array yang terstruktur
    return [
        'booking_code' => (string) $booking['booking_code'],
        'payment_method' => $booking['payment_method'],
        'total_cost' => (float) $booking['total_cost'],
        'payment' => [
            'status' => $booking['payment_status'],
            'expires_at' => $booking['expires_at'],
            'seconds_left' => $booking['seconds_left'] !== null ? (int) $booking['seconds_left'] : null
        ]
    ];
}

/**
 * Mengambil detail lengkap sebuah booking berdasarkan kode booking dan ID pelanggan.
 * Mencakup data pembayaran, pengiriman, dan item rental di dalamnya.
 *
 * @param PDO $pdo Koneksi database.
 * @param int $customerId ID pelanggan pemilik booking.
 * @param string $bookingCode Kode unik booking (misal: NPS-XXX).
 * @return array|null Detail booking atau null jika tidak ditemukan.
 */
function get_customer_booking(PDO $pdo, int $customerId, string $bookingCode): ?array
{
    // Query kompleks untuk menggabungkan data booking, user, payment, rental, dan device
    $stmt = $pdo->prepare(
        "SELECT
            b.booking_code,
            b.created_at,
            b.scheduled_at,
            b.fulfillment_status,
            b.shipped_at,
            b.completed_at,
            b.cancel_reason,
            b.cancelled_at,
            b.address_snapshot,
            b.shipping_cost,
            b.delivery_distance_meters,
            b.delivery_duration_seconds,
            u.full_name,
            p.payment_method,
            p.payment_status,
            p.payment_verified_at,
            p.refund_status,
            p.refund_amount,
            p.refunded_at,
            p.refund_note,
            (p.payment_proof_url IS NOT NULL AND p.payment_proof_url <> '') AS proof_uploaded,
            to_char(
                p.payment_expires_at,
                'YYYY-MM-DD\"T\"HH24:MI:SSTZH:TZM'
            ) AS expires_at,
            CASE
                WHEN p.payment_expires_at IS NULL THEN NULL
                WHEN p.payment_status <> 'Pending' THEN 0
                ELSE GREATEST(
                    0,
                    CEIL(EXTRACT(EPOCH FROM (
                        p.payment_expires_at - statement_timestamp()
                    )))
                )::INTEGER
            END AS seconds_left,
            r.device_id,
            d.device_name,
            d.category,
            r.duration_hours,
            r.price_per_day,
            r.total_cost,
            r.rental_status,
            r.start_time,
            r.end_time,
            r.rented_at,
            r.overdue_at,
            r.returned_at,
            r.late_fee_paid_at
        FROM booking b
        JOIN users u
            ON u.user_id = b.customer_id
        JOIN payment p
            ON p.booking_id = b.booking_id
        JOIN v_rental r
            ON r.booking_id = b.booking_id
        JOIN device d
            ON d.device_id = r.device_id
        WHERE b.booking_code = :booking_code
          AND b.customer_id = :customer_id
        ORDER BY r.device_id ASC"
    );

    // Eksekusi query
    $stmt->execute(['booking_code' => $bookingCode, 'customer_id' => $customerId]);

    // Mengambil semua baris karena satu booking bisa berisi banyak device
    $rows = $stmt->fetchAll();

    // Jika data tidak ditemukan
    if (!$rows) {
        return null;
    }

    // Inisialisasi variabel untuk pemrosesan data
    $first = $rows[0];
    $items = [];
    $grandTotal = 0.0;

    // Iterasi setiap item rental dalam booking tersebut
    foreach ($rows as $row) {
        $itemCost = (float) $row['total_cost'];

        // Memetakan detail item ke dalam array
        $items[] = [
            'device_id' => (int) $row['device_id'],
            'device_name' => $row['device_name'],
            'category' => $row['category'],
            'duration_days' => intdiv(
                (int) $row['duration_hours'],
                24
            ),
            'price_per_day' => (float) $row['price_per_day'],
            'total_cost' => $itemCost,
            'rental_status' => $row['rental_status'],
            'start_time' => $row['start_time'],
            'end_time' => $row['end_time'],
            'rented_at' => $row['rented_at'],
            'overdue_at' => $row['overdue_at'],
            'returned_at' => $row['returned_at'],
            // Hitung denda jika statusnya relevan
            'late_fee' => in_array($row['rental_status'], ['Rented', 'Overdue', 'Returned'], true)
                    ? calculate_late_fee($row['end_time'], $row['returned_at'])
                    : 0,
            'late_fee_paid_at' => $row['late_fee_paid_at']
        ];

        // Menambahkan biaya item ke total keseluruhan
        $grandTotal += $itemCost;
    }

    // Mengembalikan data header booking beserta list item (items)
    return [
      'booking_code' => (string) $first['booking_code'],
      'fulfillment_status' => $first['fulfillment_status'],
      'scheduled_at' => $first['scheduled_at'],
      'shipped_at' => $first['shipped_at'],
      'completed_at' => $first['completed_at'],
      'created_at' => $first['created_at'],
      'cancel_reason' => $first['cancel_reason'],
      'cancelled_at' => $first['cancelled_at'],
      'customer' => [
        'full_name' => $first['full_name'],
        'address' => $first['address_snapshot']
      ],
      'payment_method' => $first['payment_method'],
      'payment' => [
        'status' => $first['payment_status'],
        'verified_at' => $first['payment_verified_at'],
        'proof_uploaded' => in_array($first['proof_uploaded'], [true, 1, '1', 't', 'true'], true),
        'expires_at' => $first['expires_at'],
        'seconds_left' => $first['seconds_left'] !== null ? (int) $first['seconds_left'] : null,
        'refund_status' => $first['refund_status'],
        'refund_amount' => $first['refund_amount'] !== null
            ? (float) $first['refund_amount']
            : null,
        'refunded_at' => $first['refunded_at'],
        'refund_note' => $first['refund_note'],
      ],
        'items' => $items,
        'rental_subtotal' => $grandTotal,
        'shipping_cost' => (int) $first['shipping_cost'],
        'delivery_distance_meters' =>
            $first['delivery_distance_meters'] !== null
                ? (int) $first['delivery_distance_meters']
                : null,
        'delivery_duration_seconds' =>
            $first['delivery_duration_seconds'] !== null
                ? (int) $first['delivery_duration_seconds']
                : null,
        'total_cost' =>
            $grandTotal + (int) $first['shipping_cost']
    ];
}

/**
 * Mengambil seluruh riwayat booking milik seorang pelanggan.
 * Data diurutkan berdasarkan waktu pembuatan terbaru (descending).
 *
 * @param PDO $pdo Koneksi database.
 * @param int $customerId ID pelanggan.
 * @return array Daftar booking pelanggan.
 */
function get_customer_bookings(PDO $pdo, int $customerId): array
{
    // Mengambil ringkasan booking dan status pembayaran
    $stmt = $pdo->prepare(
        "SELECT
            b.booking_id,
            b.booking_code,
            b.address_snapshot,
            b.created_at,
            b.scheduled_at,
            b.fulfillment_status,
            b.shipped_at,
            b.completed_at,
            b.cancel_reason,
            p.payment_method,
            p.payment_status,
            p.payment_expires_at,
            p.payment_proof_url,
            b.shipping_cost,
            COALESCE(
                (
                    SELECT SUM(r.total_cost)
                    FROM v_rental r
                    WHERE r.booking_id = b.booking_id
                ), 0
            ) + b.shipping_cost AS total_cost
         FROM booking b
         JOIN payment p ON p.booking_id = b.booking_id
         WHERE b.customer_id = :customer_id
         ORDER BY b.created_at DESC, b.booking_id DESC"
    );

    // Eksekusi query utama
    $stmt->execute(['customer_id' => $customerId]);

    // Mengambil semua header booking
    $bookings = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Jika pelanggan tidak memiliki riwayat booking
    if (!$bookings) {
        return [];
    }

    // Menyiapkan query terpisah untuk mengambil item rental per booking (N+1 ditangani di loop)
    $itemStmt = $pdo->prepare(
        "SELECT
            r.device_id,
            d.device_name,
            d.category,
            r.duration_hours,
            r.total_cost,
            r.rental_status
         FROM v_rental r
         JOIN device d ON d.device_id = r.device_id
         WHERE r.booking_id = :booking_id
         ORDER BY r.rental_id ASC"
    );

    $result = [];

    // Iterasi setiap booking untuk memproses detail item dan status UI
    foreach ($bookings as $booking) {
        $itemStmt->execute([
            'booking_id' => (int) $booking['booking_id']
        ]);

        $items = [];
        $rentalStatuses = [];

        // Ambil semua item device dalam booking ini
        foreach ($itemStmt->fetchAll(PDO::FETCH_ASSOC) as $item) {
            $rentalStatuses[] = $item['rental_status'];

            $items[] = [
                'device_id' => (int) $item['device_id'],
                'device_name' => $item['device_name'],
                'category' => $item['category'],
                'duration_days' => intdiv(
                    (int) $item['duration_hours'],
                    24
                ),
                'total_cost' => (float) $item['total_cost'],
                'rental_status' => $item['rental_status']
            ];
        }

        $paymentStatus = $booking['payment_status'];

        // Menghitung sisa waktu pembayaran (deadline)
        $isPending = $paymentStatus === 'Pending';
        $hasDeadline = $booking['payment_expires_at'] !== null;

        $expiresAt = $hasDeadline
            ? new DateTimeImmutable($booking['payment_expires_at'])
            : null;

        $secondsLeft = $isPending && $expiresAt !== null
            ? max(0, $expiresAt->getTimestamp() - time())
            : null;

        $fulfillmentStatus = $booking['fulfillment_status'];

        /**
         * Pemetaan status untuk tampilan antarmuka (UI Status).
         * Logika ini menentukan label apa yang muncul di aplikasi.
         */
        $uiStatus = match (true) {
            $paymentStatus === 'Rejected'
                => 'rejected',

            $fulfillmentStatus === 'Cancelled',
            in_array(
                $paymentStatus,
                ['Cancelled', 'Expired'],
                true
            ) => 'canceled',

            $paymentStatus === 'Pending'
                && $booking['payment_method'] === 'Cash'
                => 'pending',

            $paymentStatus === 'Pending'
                => 'not-paid',

            $paymentStatus === 'AwaitingVerification'
                => 'pending',

            $paymentStatus === 'Paid'
                && $fulfillmentStatus === 'Confirmed'
                => 'confirmed',

            $paymentStatus === 'Paid'
                && $fulfillmentStatus === 'Shipped'
                => 'shipped',

            $paymentStatus === 'Paid'
                && $fulfillmentStatus === 'Complete'
                => 'complete',

            default => 'pending'
        };

        // Memasukkan hasil pemrosesan ke array final
        $result[] = [
            'booking_code' => (string) $booking['booking_code'],
            'created_at' => (new DateTimeImmutable(
                $booking['created_at']
            ))->format(DATE_ATOM),
            'address' => $booking['address_snapshot'],
            'cancel_reason' => $booking['cancel_reason'],
            'payment_method' => $booking['payment_method'],
            'payment_status' => $paymentStatus,
            'fulfillment_status' => $fulfillmentStatus,
            'scheduled_at' => $booking['scheduled_at'],
            'shipped_at' =>  $booking['shipped_at'],
            'completed_at' => $booking['completed_at'],
            'status' => $uiStatus,
            'rental_statuses' => $rentalStatuses,
            'shipping_cost' => (int) $booking['shipping_cost'],
            'rental_subtotal' => (float) $booking['total_cost'] - (int) $booking['shipping_cost'],
            'total_cost' => (float) $booking['total_cost'],
            'payment' => [
                'expires_at' => $expiresAt?->format(DATE_ATOM),
                'seconds_left' => $secondsLeft,
                'proof_uploaded' => !empty(
                    $booking['payment_proof_url']
                )
            ],
            'items' => $items
        ];
    }

    // Mengembalikan koleksi booking yang sudah diproses
    return $result;
}

/**
 * Mengambil daftar rental customer yang sedang aktif atau sudah selesai.
 * Khusus untuk transaksi yang sudah dibayar dan status fulfillment-nya 'Complete'.
 * Mencakup status: Rented (Sedang disewa), Overdue (Telat), dan Returned (Sudah kembali).
 *
 * @param PDO $pdo Koneksi database.
 * @param int $customerId ID pelanggan.
 * @return array Daftar item rental yang sedang/pernah berjalan.
 */
function get_customer_rentals(PDO $pdo, int $customerId): array
{
    // Query untuk mengambil item rental yang relevan bagi customer
    $stmt = $pdo->prepare(
        "SELECT
            r.rental_id,
            r.device_id,
            r.rental_status,
            r.duration_hours,
            r.total_cost,
            r.end_time,
            r.rented_at,
            r.overdue_at,
            r.returned_at,
            r.late_fee_paid_at,
            r.price_per_day,
            d.device_name,
            d.category,
            b.booking_code,
            b.address_snapshot
         FROM v_rental r
         JOIN booking b ON b.booking_id = r.booking_id
         JOIN payment p ON p.booking_id = b.booking_id
         JOIN device d ON d.device_id = r.device_id
         WHERE b.customer_id = :customer_id
           AND p.payment_status = 'Paid'
           AND b.fulfillment_status = 'Complete'
           AND r.rental_status IN (
               'Rented', 'Overdue', 'Returned'
           )
         ORDER BY
           CASE WHEN r.rental_status = 'Returned'
               THEN 1 ELSE 0 END,
           r.end_time ASC,
           r.rental_id DESC"
    );

    // Eksekusi query
    $stmt->execute(['customer_id' => $customerId]);

    $result = [];

    // Iterasi hasil fetch
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $endTime = new DateTimeImmutable($row['end_time']);

        // Konversi waktu kembali jika ada
        $returnedAt = $row['returned_at'] !== null
            ? new DateTimeImmutable($row['returned_at'])
            : null;

        // Pemetaan data rental untuk API response
        $result[] = [
            'rental_id' => (int) $row['rental_id'],
            'booking_code' => (string) $row['booking_code'],
            'device_id' => (int) $row['device_id'],
            'device_name' => (string) $row['device_name'],
            'category' => (string) $row['category'],
            'address' => (string) $row['address_snapshot'],
            'duration_days' => intdiv(
                (int) $row['duration_hours'],
                24
            ),
            'price_per_day' => (float) $row['price_per_day'],
            'total_cost' => (float) $row['total_cost'],
            'rental_status' => (string) $row['rental_status'],
            'end_time' => $endTime->format(DATE_ATOM),
            'end_timestamp' => $endTime->getTimestamp(),
            'returned_at' => $returnedAt?->format(DATE_ATOM),
            // Perhitungan denda keterlambatan (jika ada)
            'late_fee' => calculate_late_fee($row['end_time'], $row['returned_at']),
            'late_fee_paid_at' => $row['late_fee_paid_at'],
            // Flag penanda apakah unit dikembalikan terlambat
            'returned_late' => $returnedAt !== null
                && $returnedAt->getTimestamp() >
                   $endTime->getTimestamp()
        ];
    }

    // Mengembalikan daftar rental yang sudah diproses
    return $result;
}
