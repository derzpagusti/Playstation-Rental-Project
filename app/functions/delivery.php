<?php
declare(strict_types=1);

/* ========================================
   Delivery Configuration & Utilities
   ======================================== */

/**
 * Memeriksa apakah layanan pengiriman diaktifkan pada aplikasi
 *
 * Fungsi ini membaca nilai konfigurasi 'SHIPPING_ENABLED' dari file .env.
 * Jika tidak ditemukan, default bernilai false. Menggunakan FILTER_VALIDATE_BOOLEAN
 * untuk mengonversi string ke boolean.
 *
 * @return bool True jika pengiriman diaktifkan, false sebaliknya
 */
function shipping_enabled(): bool
{
    // 1. Mengambil nilai konfigurasi dari file .env
    $enabled = env('SHIPPING_ENABLED', false);
    // 2. Mengonversi nilai ke boolean (true/false)
    return filter_var($enabled, FILTER_VALIDATE_BOOLEAN);
}

/**
 * Memvalidasi koordinat geografis (latitude & longitude)
 *
 * Memastikan koordinat berupa angka valid dalam rentang geografis dunia.
 *
 * @param mixed $latitude Koordinat lintang (harus antara -90 hingga 90)
 * @param mixed $longitude Koordinat bujur (harus antara -180 hingga 180)
 * @return bool True jika koordinat valid, false jika tidak
 */
function delivery_coordinates_valid(mixed $latitude, mixed $longitude): bool
{
    // 1. Memeriksa tipe data (harus int atau float)
    $latValid = is_int($latitude) || is_float($latitude);
    $lonValid = is_int($longitude) || is_float($longitude);
    // 2. Memastikan nilai bersifat finite (bukan NaN/Infinity)
    $latFinite = is_finite((float) $latitude);
    $lonFinite = is_finite((float) $longitude);
    // 3. Memeriksa rentang geografis yang valid
    $latRange = $latitude >= -90 && $latitude <= 90;
    $lonRange = $longitude >= -180 && $longitude <= 180;
    // 4. Mengembalikan true hanya jika semua kondisi terpenuhi
    return $latValid && $lonValid && $latFinite && $lonFinite && $latRange && $lonRange;
}

/**
 * Mengambil konfigurasi lokasi toko/warehouse untuk pengiriman
 *
 * Membaca koordinat geografis dari file .env (STORE_LATITUDE & STORE_LONGITUDE).
 * Jika nilai tidak ada atau tidak valid, akan dikembalikan sebagai null.
 *
 * @return array Koordinat dalam format ['latitude' => float|null, 'longitude' => float|null]
 */
function delivery_config(): array
{
    // 1. Membaca dan memvalidasi koordinat latitude
    $latitude = filter_var(env('STORE_LATITUDE', ''), FILTER_VALIDATE_FLOAT);
    // 2. Membaca dan memvalidasi koordinat longitude
    $longitude = filter_var(env('STORE_LONGITUDE', ''), FILTER_VALIDATE_FLOAT);
    // 3. Mengembalikan konfigurasi sebagai array asosiatif
    return [
        'latitude' => $latitude ?? null,
        'longitude' => $longitude ?? null,
        'valid' => $latitude !== false && $longitude !== false
    ];
}

/* ========================================
   Delivery Process & Tracking
   ======================================== */

/**
 * Membuat pesanan pengiriman baru ke database
 *
 * @param PDO $pdo Instance koneksi database
 * @param int $bookingId ID pemesanan yang akan dikirim
 * @param array $deliveryData Data pengiriman (address, distance, duration, notes)
 * @return bool True jika berhasil dibuat, false jika gagal
 */
function create_delivery(PDO $pdo, int $bookingId, array $deliveryData): bool
{
    // 1. Memeriksa ketersediaan data wajib
    if (empty($deliveryData['address']) || !isset($deliveryData['distance']) || !isset($deliveryData['duration'])) {
        return false;
    }
    // 2. Menyiapkan query INSERT untuk tabel delivery
    $stmt = $pdo->prepare(
        "INSERT INTO delivery (booking_id, address, distance_meters, duration_seconds, notes, created_at)
        VALUES (:booking_id, :address, :distance, :duration, :notes, NOW())"
    );
    // 3. Menjalankan query dengan parameter yang telah divalidasi
    return $stmt->execute([
        ':booking_id' => $bookingId,
        ':address' => (string) $deliveryData['address'],
        ':distance' => (int) $deliveryData['distance'],
        ':duration' => (int) $deliveryData['duration'],
        ':notes' => $deliveryData['notes'] ?? null
    ]);
}

/**
 * Memperbarui status pengiriman dan mencatat lokasi terkini
 *
 * @param PDO $pdo Instance koneksi database
 * @param int $deliveryId ID pengiriman yang akan diperbarui
 * @param string $status Status baru (Shipped, In Transit, Delivered, Failed)
 * @param array $location Data lokasi terkini (lat, lon, timestamp)
 * @return bool True jika berhasil diperbarui, false jika gagal
 */
function update_delivery_status(PDO $pdo, int $deliveryId, string $status, array $location = []): bool
{
    // 1. Menyiapkan query UPDATE dengan kondisi status
    $sql = "UPDATE delivery SET status = :status, updated_at = NOW() WHERE delivery_id = :delivery_id";
    $stmt = $pdo->prepare($sql);
    // 2. Menjalankan update status dasar
    if (!$stmt->execute([':status' => $status, ':delivery_id' => $deliveryId])) {
        return false;
    }
    // 3. Jika data lokasi disediakan, simpan ke tabel delivery_location
    if (!empty($location['lat']) && !empty($location['lon'])) {
        $locStmt = $pdo->prepare(
            "INSERT INTO delivery_location (delivery_id, latitude, longitude, recorded_at)
            VALUES (:delivery_id, :lat, :lon, NOW())"
        );
        $locStmt->execute([
            ':delivery_id' => $deliveryId,
            ':lat' => (float) $location['lat'],
            ':lon' => (float) $location['lon']
        ]);
    }
    return true;
}