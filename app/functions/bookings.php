<?php
declare(strict_types=1);

/**
 * Mengambil daftar pemesanan yang belum dibayar oleh pelanggan
 *
 * Fungsi ini mencari pemesanan dengan status pembayaran "Pending" yang menggunakan metode QRIS.
 * Hanya mengembalikan satu pemesanan terbaru yang memenuhi kriteria (LIMIT 1).
 *
 * @param PDO $pdo Instance koneksi database PostgreSQL
 * @param int $customerId ID pelanggan yang ingin dicari pemesanannya
 * @return ?array Data pemesanan yang belum dibayar (array) atau null jika tidak ditemukan
 */
function get_unpaid_booking(PDO $pdo, int $customerId): ?array
{
    // 1. Menyiapkan query SQL untuk mencari pemesanan pending dengan metode pembayaran QRIS
    $stmt = $pdo->prepare(
        "SELECT
            b.booking_code,                       // Kode unik pemesanan
            p.payment_method,                     // Metode pembayaran (QRIS)
            p.payment_status,                     // Status pembayaran saat ini (Pending)
            to_char(p.payment_expires_at, 'YYYY-MM-DD\"T\"HH24:MI:SSTZH:TZM') AS expires_at, // Waktu kedaluwarsa pembayaran dalam format ISO 8601
            CASE
                WHEN p.payment_expires_at IS NULL THEN NULL
                ELSE GREATEST(0, CEIL(EXTRACT(EPOCH FROM (p.payment_expires_at - statement_timestamp()))))::INTEGER
            END AS seconds_left,                 // Sisa waktu hingga kedaluwarsa (detik)
            (SELECT COALESCE(SUM(r.total_cost), 0) FROM v_rental r WHERE r.booking_id = b.booking_id) + b.shipping_cost AS total_cost // Total biaya sewa + ongkir
        FROM booking b
        JOIN payment p ON p.booking_id = b.booking_id
        WHERE b.customer_id = :customer_id
        AND b.fulfillment_status = 'Pending'
        AND p.payment_status = 'Pending'
        AND p.payment_method = 'QRIS'
        AND p.payment_expires_at > statement_timestamp()
        ORDER BY p.payment_expires_at ASC, b.booking_id ASC
        LIMIT 1"
    );

    // 2. Menjalankan query dengan parameter customer_id
    $stmt->execute(['customer_id' => $customerId]);

    // 3. Mengambil hasil query
    $booking = $stmt->fetch();

    // 4. Jika tidak ada data pemesanan yang sesuai, kembalikan null
    if (!$booking) {
        return null;
    }

    // 5. Memformat hasil ke struktur array yang mudah digunakan oleh frontend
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
 * Mengambil detail lengkap pemesanan tertentu milik pelanggan
 *
 * @param PDO $pdo Instance koneksi database
 * @param int $customerId ID pelanggan pemilik pemesanan
 * @param string $bookingCode Kode unik pemesanan yang ingin dilihat detailnya
 * @return ?array Detail pemesanan (array) atau null jika tidak ditemukan
 */
function get_customer_booking(PDO $pdo, int $customerId, string $bookingCode): ?array
{
    // 1. Menyiapkan query detail pemesanan dengan join ke tabel users dan payment
    $stmt = $pdo->prepare(
        "SELECT
            b.booking_code,                       // Kode pemesanan
            b.created_at,                        // Waktu pembuatan pemesanan
            b.scheduled_at,                      // Jadwal pengiriman yang diminta
            b.fulfillment_status,                // Status pemenuhan (Pending, Shipped, Delivered, Cancelled, dll.)
            b.shipped_at,                       // Waktu ketika pesanan dikirim
            b.completed_at,                      // Waktu ketika pesanan selesai (dikembalikan)
            b.cancel_reason,                     // Alasan pembatalan (jika ada)
            b.cancelled_at,                      // Waktu pembatalan (jika ada)
            b.address_snapshot,                  // Alamat pengiriman saat pemesanan dibuat
            b.shipping_cost,                     // Biaya pengiriman
            b.delivery_distance_meters,          // Jarak pengiriman dalam meter
            b.delivery_duration_seconds,         // Perkiraan durasi pengiriman (detik)
            u.full_name,                         // Nama lengkap pelanggan
            p.payment_method,                    // Metode pembayaran yang digunakan
            p.payment_status,                    // Status pembayaran saat ini
            p.payment_verified_at,               // Waktu verifikasi pembayaran oleh admin
            p.refund_status,                     // Status pengembalian dana (jika ada)
            p.refund_amount,                     // Jumlah pengembalian dana
            p.refunded_at,                       // Waktu pengembalian dana diproses
            p.refund_note,                       // Catatan pengembalian dana
            (p.payment_proof_url IS NOT NULL AND p.payment_proof_url <> '') AS proof_uploaded, // Flag apakah bukti pembayaran sudah diunggah
            to_char(p.payment_expires_at, 'YYYY-MM-DD\"T\"HH24:MI:STZH:TZM') AS expires_at, // Waktu kedaluwarsa pembayaran
            CASE
                WHEN p.payment_expires_at IS NULL THEN NULL
                WHEN p.payment_status <> 'Pending' THEN 0
                ELSE GREATEST(0, CEIL(EXTRACT(EPOCH FROM (p.payment_expires_at - statement_timestamp()))))::INTEGER
            END AS seconds_left                    // Sisa waktu pembayaran (detik)
        FROM booking b
        JOIN users u ON u.user_id = b.customer_id
        JOIN payment p ON p.booking_id = b.booking_id
        WHERE b.customer_id = :customer_id
        AND b.booking_code = :booking_code
        AND b.fulfillment_status <> 'Cancelled'
    );

    // 2. Eksekusi query dengan kedua parameter
    $stmt->execute(['customer_id' => $customerId, 'booking_code' => $bookingCode]);

    // 3. Ambil hasil
    $booking = $stmt->fetch();

    // 4. Jika data tidak ditemukan, kembalikan null
    if (!$booking) {
        return null;
    }

    // 5. Bangun struktur data terstruktur untuk response API/frontend
    return [
        'booking_code' => (string) $booking['booking_code'],
        'created_at' => $booking['created_at'],
        'scheduled_at' => $booking['scheduled_at'],
        'fulfillment_status' => $booking['fulfillment_status'],
        'customer' => [
            'user_id' => (int) $booking['user_id'],
            'full_name' => $booking['full_name']
        ],
        'payment' => [
            'method' => $booking['payment_method'],
            'status' => $booking['payment_status'],
            'verified_at' => $booking['payment_verified_at'],
            'expires_at' => $booking['expires_at'],
            'seconds_left' => (int) $booking['seconds_left'],
            'proof_uploaded' => (bool) $booking['proof_uploaded'],
            'refund' => [
                'status' => $booking['refund_status'],
                'amount' => (float) $booking['refund_amount'],
                'refunded_at' => $booking['refunded_at'],
                'note' => $booking['refund_note']
            ]
        ],
        'shipping' => [
            'cost' => (float) $booking['shipping_cost'],
            'address' => $booking['address_snapshot'],
            'distance_meters' => (int) $booking['delivery_distance_meters'],
            'duration_seconds' => (int) $booking['delivery_duration_seconds']
        ]
    ];
}