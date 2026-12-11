<?php
/**
 * @file devices.php
 * @description Fungsi-fungsi untuk mengelola data perangkat (PlayStation) dan ketersediaan rental.
 *
 * Catatan: Kode asli dipertahankan 100%, hanya ditambahkan dokumentasi komentar inline.
 * @author NovaPS Team
 * @version 1.0.0
 */

declare(strict_types=1);

/**
 * Mengambil daftar semua perangkat beserta status rental aktif saat ini.
 * Menggunakan LEFT JOIN ke subquery untuk menentukan apakah device sedang disewa.
 *
 * @param PDO $pdo Koneksi database.
 * @return array Daftar perangkat dengan flag is_rented dan end_time rental aktif.
 */
function get_devices(PDO $pdo): array
{
    // Query utama untuk mengambil device dan status rental aktif terbaru
    $query = $pdo->query(
        "SELECT
            d.device_id,
            d.device_name,
            d.category,
            d.status,
            d.price_per_day,
            (active_rental.device_id IS NOT NULL) AS is_rented,
            to_char(
                active_rental.end_time,
                'YYYY-MM-DD\"T\"HH24:MI:SSTZH:TZM'
            ) AS end_time
         FROM device d
         LEFT JOIN (
             SELECT
                 r.device_id,
                 MAX(r.end_time) AS end_time
             FROM v_rental r
             JOIN booking b
                 ON b.booking_id = r.booking_id
             JOIN payment p
                 ON p.booking_id = b.booking_id
            WHERE
                -- Kondisi 1: Rental sedang berlangsung (Rented/Overdue)
                r.rental_status IN ('Rented', 'Overdue')

                OR (
                    -- Kondisi 2: Pre-order sudah dibayar dan dikirim atau confirmed tapi jadwal sudah lewat
                    r.rental_status = 'Booked'
                    AND p.payment_status = 'Paid'
                    AND (
                        b.fulfillment_status = 'Shipped'

                        OR (
                            b.fulfillment_status = 'Confirmed'
                            AND b.scheduled_at IS NOT NULL
                            AND b.scheduled_at <
                                statement_timestamp()
                        )
                    )
                )

                OR (
                    -- Kondisi 3: Waktu rental sudah dimulai (start_time lewat) & payment belum expired
                    r.rental_status = 'Booked'
                    AND r.start_time <= statement_timestamp()
                    AND r.end_time > statement_timestamp()
                    AND p.payment_status IN (
                        'Pending',
                        'AwaitingVerification',
                        'Paid'
                    )
                    AND (
                        p.payment_status <> 'Pending'
                        OR p.payment_expires_at IS NULL
                        OR p.payment_expires_at > statement_timestamp()
                    )
                )
             GROUP BY r.device_id
         ) active_rental
             ON active_rental.device_id = d.device_id
         ORDER BY
             d.category ASC,
             d.device_name ASC,
             d.device_id ASC"
    );

    $devices = [];

    // Memproses hasil query dan mengonversi tipe data
    foreach ($query->fetchAll() as $device) {
        $devices[] = [
            'device_id' => (int) $device['device_id'],
            'device_name' => $device['device_name'],
            'category' => $device['category'],
            'status' => $device['status'],
            'price_per_day' => (float) $device['price_per_day'],
            // Normalisasi boolean dari PostgreSQL (bisa 't', 'f', 1, 0, true, false)
            'is_rented' => in_array(
                $device['is_rented'],
                [true, 1, '1', 't', 'true'],
                true
            ),
            'end_time' => $device['end_time'],
        ];
    }

    return $devices;
}

/**
 * Mengambil daftar perangkat yang tersedia untuk disewa pada rentang waktu tertentu.
 * Menggunakan NOT EXISTS untuk mengecek konflik jadwal dengan rental yang sudah dibooking.
 *
 * @param PDO $pdo Koneksi database.
 * @param DateTimeImmutable $startTime Waktu mulai sewa.
 * @param DateTimeImmutable $endTime Waktu selesai sewa.
 * @param string|null $category Filter kategori opsional (PS4, PS5, dll).
 * @return array Daftar perangkat yang available dan tidak konflik jadwal.
 */
function get_available_devices(PDO $pdo, DateTimeImmutable $startTime, DateTimeImmutable $endTime,?string $category = null): array
{
    // Persiapkan parameter waktu untuk prepared statement
    $params = [
        'start_time' => $startTime->format('Y-m-d H:i:sP'),
        'end_time' => $endTime->format('Y-m-d H:i:sP'),
    ];

    $categoryFilter = '';

    // Tambahkan filter kategori jika diberikan
    if ($category !== null) {
        $categoryFilter = 'AND d.category = :category';
        $params['category'] = $category;
    }

    // Query kompleks dengan double NOT EXISTS untuk pengecekan ketersediaan
    $query = $pdo->prepare(
        "SELECT
            d.device_id,
            d.device_name,
            d.category,
            d.price_per_day
         FROM device d
         WHERE d.status = 'Available'
           {$categoryFilter}

           -- Cek 1: Device tidak sedang Overdue atau Rented tapi sudah lewat end_time
           AND NOT EXISTS (
               SELECT 1
               FROM v_rental held
               WHERE held.device_id = d.device_id
                 AND (
                     held.rental_status = 'Overdue'
                     OR (
                         held.rental_status = 'Rented'
                         AND held.end_time < statement_timestamp()
                     )
                 )
           )

           -- Cek 2: Device tidak memiliki booking aktif yang tumpang tindih (overlap)
           AND NOT EXISTS (
               SELECT 1
               FROM v_rental r
               JOIN booking b
                   ON b.booking_id = r.booking_id
               JOIN payment p
                   ON p.booking_id = b.booking_id
               WHERE r.device_id = d.device_id
                 AND r.rental_status IN (
                     'Booked', 'Rented', 'Overdue'
                 )
                 AND p.payment_status IN (
                     'Pending', 'AwaitingVerification', 'Paid'
                 )
                 AND (
                     -- Hanya cek expired jika status Pending
                     p.payment_status <> 'Pending'
                     OR p.payment_expires_at IS NULL
                     OR p.payment_expires_at > statement_timestamp()
                 )

                 AND b.fulfillment_status <> 'Cancelled'

                 AND (

                     -- Device sedang dalam pengiriman (Shipped & Paid)
                     (
                         b.fulfillment_status = 'Shipped'
                         AND p.payment_status = 'Paid'
                     )

                     OR

                     -- Pre-order Confirmed tapi jadwal kirim sudah lewat (delayed)
                     (
                         r.rental_status = 'Booked'
                         AND b.fulfillment_status = 'Confirmed'
                         AND p.payment_status = 'Paid'
                         AND b.scheduled_at IS NOT NULL
                         AND b.scheduled_at <
                             statement_timestamp()
                     )

                     OR

                     -- Normal reservation overlap (tumpang tindih waktu sewa)
                     (
                         r.start_time <
                             CAST(:end_time AS TIMESTAMPTZ)

                         AND r.end_time >
                             CAST(:start_time AS TIMESTAMPTZ)
                     )
                 )
           )
         ORDER BY
             d.category ASC,
             d.device_name ASC,
             d.device_id ASC"
    );

    $query->execute($params);

    $devices = [];

    foreach($query->fetchAll() as $device) {
        $devices[] = [
            'device_id' => (int) $device['device_id'],
            'device_name' => $device['device_name'],
            'category' => $device['category'],
            'price_per_day' => (float) $device['price_per_day'],
        ];
    }

    return $devices;
}

/**
 * Mengambil detail harga dan status satu perangkat spesifik berdasarkan ID.
 *
 * @param PDO $pdo Koneksi database.
 * @param int $deviceId ID perangkat.
 * @return array|null Data perangkat atau null jika tidak ditemukan.
 */
function get_device_pricing(PDO $pdo, int $deviceId): ?array
{
    $stmt = $pdo->prepare(
        "SELECT
            device_id,
            device_name,
            category,
            status,
            price_per_day
         FROM device
         WHERE device_id = :device_id"
    );

    $stmt->execute(['device_id' => $deviceId]);

    $device = $stmt->fetch();

    if (!$device) {
        return null;
    }

    return [
        'device_id' => (int) $device['device_id'],
        'device_name' => $device['device_name'],
        'category' => $device['category'],
        'status' => $device['status'],
        'price_per_day' => (float) $device['price_per_day'],
    ];
}
