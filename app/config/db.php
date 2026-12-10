<?php
/**
 * Konfigurasi Koneksi Database PostgreSQL NovaPS
 *
 * Berisi logika untuk memuat konfigurasi database, membuat koneksi PDO,
 * dan menangani kegagalan koneksi dengan respons yang sesuai.
 */

// Konfigurasi Koneksi Database PostgreSQL NovaPS
// Memuat file .env, menginisialisasi koneksi PDO PostgreSQL, dan mengatur zona waktu aplikasi.

require_once __DIR__ . '/env.php';
// Memuat berkas .env dari direktori root proyek (../.. dari lokasi file ini)
loadEnv(__DIR__ . '/../../.env');

// Mengatur default zona waktu aplikasi (default: Asia/Jakarta)
// Ini penting untuk fungsi tanggal/waktu yang konsisten di seluruh aplikasi
$timezone = env('APP_TIMEZONE', 'Asia/Jakarta');
date_default_timezone_set($timezone);

/**
 * Fungsi penanganan ketika koneksi database mengalami kegagalan/error
 *
 * Berfungsi sebagai safety net untuk mencegah aplikasi menampilkan error mentah ke pengguna.
 *
 * @param string $detail Rincian pesan kesalahan yang terjadi (dari exception atau validasi)
 * @return void
 */
function db_fail(string $detail): void
{
    // 1. Catat pesan kesalahan koneksi ke log error PHP untuk debugging
    error_log($detail);

    // 2. Jika dipanggil via CLI (skrip terminal/migrasi), tampilkan error ke STDERR lalu hentikan skrip
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, "Koneksi database gagal: $detail\n");
        exit(1);
    }

    // 3. Jika dipanggil via web browser/API, kirimkan respons JSON dengan HTTP status 500
    http_response_code(500);
    header('Content-Type: application/json');
    $body = [
        'success' => false,
        'code' => 'SERVER_ERROR',
        'message' => 'Database connection failed'
    ];

    // 4. Jika mode APP_DEBUG aktif, sertakan rincian error pada respons JSON untuk developer
    if (env('APP_DEBUG') === 'true') {
        $body['detail'] = $detail;
    }
    exit(json_encode($body));
}

// Memvalidasi apakah konfigurasi nama database dan username sudah diisi pada file .env
// Gagal konfigurasi database adalah kesalahan fatal yang mencegah aplikasi berjalan
if (env('DB_NAME', '') === '' || env('DB_USER', '') === '') {
    db_fail('DB_NAME atau DB_USER di .env belum diisi');
}

// Menyusun Data Source Name (DSN) untuk PostgreSQL
// Format: pgsql:host=HOST;port=PORT;dbname=NAME;sslmode=require
$dsn = sprintf(
    'pgsql:host=%s;port=%s;dbname=%s;sslmode=require',
    env('DB_HOST', 'localhost'),
    env('DB_PORT', '5432'),
    env('DB_NAME')
);

try {
    // Membuka koneksi baru PDO ke database PostgreSQL
    // PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION: Lempar exception jika terjadi error SQL
    // PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC: Format hasil query dalam bentuk array asosiatif
    $pdo = new PDO($dsn, env('DB_USER'), env('DB_PASSWORD'), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);

    // Mengatur zona waktu pada sesi koneksi PostgreSQL agar konsisten dengan PHP
    $pdo->exec('SET TIME ZONE ' . $pdo->quote($timezone));
} catch (PDOException $e) {
    // Tangkap kesalahan koneksi dan panggil penanganan kegagalan
    db_fail($e->getMessage());
}