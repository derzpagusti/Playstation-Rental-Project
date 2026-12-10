<?php
declare(strict_types=1);

/**
 * Mengambil daftar perangkat beserta status rental aktif
 *
 * Fungsi ini menampilkan semua perangkat dengan informasi ketersediaan dan status rental.
 * Menggunakan LEFT JOIN dengan sub-query untuk mencari rental aktif berdasarkan status dan waktu.
 *
 * @param PDO $pdo Instance koneksi database PostgreSQL
 * @return array Daftar perangkat dengan detail status dan informasi rental
 */
function get_devices(PDO $pdo): array
{
    // 1. Menyiapkan query kompleks dengan LEFT JOIN ke sub-query rental aktif
    $query = $pdo->query(
        "SELECT
            d.device_id,                       // ID unik perangkat
            d.device_name,                     // Nama/model perangkat (PS3, PS4, dll.)
            d.category,                        // Kategori perangkat
            d.status,                          // Status ketersediaan (Available, Maintenance, dll.)
            d.price_per_day,                   // Harga sewa per hari
            (active_rental.device_id IS NOT NULL) AS is_rented, // Flag apakah sedang disewa
            to_char(active_rental.end_time, 'YYYY-MM-DD\"T\"HH24:MI:SSTZH:TZM') AS end_time // Waktu akhir rental aktif dalam format ISO 8601
         FROM device d
         LEFT JOIN (
             SELECT
                 r.device_id,
                 MAX(r.end_time) AS end_time
             FROM v_rental r
             JOIN booking b ON b.booking_id = r.booking_id
             JOIN payment p ON p.booking_id = b.booking_id
             WHERE
                 r.rental_status IN ('Rented', 'Overdue')
                 OR (
                     r.rental_status = 'Booked'
                     AND p.payment_status = 'Paid'
                     AND (
                         b.fulfillment_status = 'Shipped'
                         OR (
                             b.fulfillment_status = 'Confirmed'
                             AND b.scheduled_at IS NOT NULL
                             AND b.scheduled_at < statement_timestamp()
                         )
                     )
                 )
                 OR (
                     r.rental_status = 'Booked'
                     AND r.start_time <= statement_timestamp()
                     AND r.end_time > statement_timestamp()
                     AND p.payment_status IN ('Pending', 'AwaitingVerification', 'Paid')
                     AND (
                         p.payment_status <> 'Pending'
                         OR p.payment_expires_at IS NULL
                         OR p.payment_expires_at > statement_timestamp()
                     )
                 )
             GROUP BY r.device_id
         ) active_rental ON active_rental.device_id = d.device_id
         ORDER BY d.category ASC, d.device_name ASC, d.device_id ASC"
    );

    // 2. Memproses hasil query menjadi array terstruktur
    $devices = [];
    foreach ($query->fetchAll() as $device) {
        $devices[] = [
            'device_id' => (int) $device['device_id'],
            'device_name' => $device['device_name'],
            'category' => $device['category'],
            'status' => $device['status'],
            'price_per_day' => (float) $device['price_per_day'],
            'is_rented' => in_array($device['is_rented'], [true, 1, '1', 't', 'true'], true),
            'end_time' => $device['end_time']
        ];
    }

    // 3. Mengembalikan daftar perangkat yang telah diformat
    return $devices;
}

/**
 * Memeriksa ketersediaan perangkat untuk periode waktu tertentu
 *
 * Memastikan perangkat tidak sedang disewa atau dijadwalkan untuk disewa pada periode yang diminta.
 *
 * @param PDO $pdo Instance koneksi database
 * @param DateTimeImmutable $startTime Waktu mulai sewa yang diinginkan
 * @param DateTimeImmutable $endTime Waktu akhir sewa yang diinginkan
 * @param string|null $category Kategori perangkat yang ingin dicari (opsional)
 * @return array Daftar perangkat yang tersedia dengan format ['device_id', 'device_name', 'price_per_day']
 */
function get_available_devices(PDO $pdo, DateTimeImmutable $startTime, DateTimeImmutable $endTime, ?string $category = null): array
{
    // 1. Menyiapkan parameter tanggal untuk query
    $params = [
        'start_time' => $startTime->format('Y-m-d H:i:sP'),
        'end_time' => $endTime->format('Y-m-d H:i:sP')
    ];

    // 2. Menyiapkan dasar query SQL untuk mencari perangkat yang tersedia
    $sql = "
        SELECT
            d.device_id,
            d.device_name,
            d.price_per_day,
            d.category
        FROM device d
        WHERE d.status = 'Available'
    ";

    // 3. Menambahkan filter kategori jika disediakan
    $categoryClause = '';
    if (!empty($category)) {
        $categoryClause = " AND d.category = :category";
        $params[':category'] = $category;
    }

    // 4. Menyiapkan dan menjalankan query
    $stmt = $pdo->prepare($sql . $categoryClause);
    $stmt->execute($params);

    // 5. Mengambil dan memformat hasil
    $available = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // 6. Memeriksa konflik dengan rental yang sedang berlangsung atau dijadwalkan
    if (!empty($available)) {
        $conflictStmt = $pdo->prepare(
            "SELECT DISTINCT device_id
            FROM v_rental
            WHERE (
                (start_time >= :start_time AND start_time <= :end_time) OR
                (end_time >= :start_time AND end_time <= :end_time) OR
                (start_time <= :start_time AND end_time >= :end_time)
            ) AND rental_status IN ('Rented', 'Booked', 'Overdue')"
        );
        $conflictStmt->execute($params);
        $conflicts = $conflictStmt->fetchAll(PDO::FETCH_COLUMN);

        // 7. Menyaring perangkat yang tidak memiliki konflik
        $available = array_filter($available, function($device) use ($conflicts) {
            return !in_array($device['device_id'], $conflicts);
        });
    }

    // 8. Mengembalikan daftar perangkat yang tersedia
    return array_values($available);
}

/**
 * Menandai perangkat sebagai tidak tersedia sementara (maintenance atau perbaikan)
 *
 * @param PDO $pdo Instance koneksi database
 * @param int $deviceId ID perangkat yang akan ditandai
 * @param string $reason Alasan tidak tersedianya perangkat (misal: "Perbaikan", "Maintenance")
 * @param DateTimeImmutable|null $until Waktu hingga perangkat tersedia kembali (opsional)
 * @return bool True jika berhasil diperbarui, false jika gagal
 */
function mark_device_unavailable(PDO $pdo, int $deviceId, string $reason, ?DateTimeImmutable $until = null): bool
{
    // 1. Menyiapkan query update status perangkat
    $sql = "UPDATE device SET status = 'Unavailable', unavailable_reason = :reason, updated_at = NOW() WHERE device_id = :device_id";
    $stmt = $pdo->prepare($sql);
    // 2. Menjalankan query dengan parameter wajib
    if (!$stmt->execute([':reason' => $reason, ':device_id' => $deviceId])) {
        return false;
    }
    // 3. Jika waktu ketersediaan kembali disediakan, simpan ke tabel device_unavailable_until
    if ($until instanceof DateTimeImmutable) {
        $untilStmt = $pdo->prepare(
            "INSERT INTO device_unavailable_until (device_id, available_at, created_at)
            VALUES (:device_id, :available_at, NOW())"
        );
        $untilStmt->execute([
            ':device_id' => $deviceId,
            ':available_at' => $until->format('Y-m-d H:i:sP')
        ]);
    }
    return true;
}

/**
 * Menandai perangkat sebagai tersedia kembali setelah maintenance/perbaikan
 *
 * @param PDO $pdo Instance koneksi database
 * @param int $deviceId ID perangkat yang akan ditandai tersedia
 * @param string|null $reason Alasan ketersediaan kembali (opsional)
 * @return bool True jika berhasil diperbarui, false jika gagal
 */
function mark_device_available(PDO $pdo, int $deviceId, ?string $reason = null): bool
{
    // 1. Menyiapkan query untuk mengembalikan status perangkat ke 'Available'
    $sql = "UPDATE device SET status = 'Available', unavailable_reason = NULL, updated_at = NOW() WHERE device_id = :device_id";
    $stmt = $pdo->prepare($sql);
    // 2. Menjalankan query update
    if (!$stmt->execute([':device_id' => $deviceId])) {
        return false;
    }
    // 3. Jika ada alasan disediakan, simpan log ketersediaan kembali
    if (!empty($reason)) {
        $logStmt = $pdo->prepare(
            "INSERT INTO device_status_log (device_id, status_from, status_to, reason, created_at)
            VALUES (:device_id, 'Unavailable', 'Available', :reason, NOW())"
        );
        $logStmt->execute([
            ':device_id' => $deviceId,
            ':reason' => $reason
        ]);
    }
    return true;
}