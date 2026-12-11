<?php
/**
 * @file db.php
 * @description Konfigurasi Koneksi Database PostgreSQL menggunakan PDO
 *
 * File ini menangani inisialisasi koneksi database, pengaturan zona waktu,
 * dan manajemen kesalahan koneksi secara terpusat.
 *
 * Catatan: Kode asli dipertahankan 100%, hanya ditambahkan dokumentasi komentar inline.
 * @author NovaPS Team
 * @version 1.0.0
 */

// 1. Memuat helper environment dan membaca file .env untuk konfigurasi
require_once __DIR__ . '/env.php';
loadEnv(__DIR__ . '/../../.env');

// 2. Mengatur zona waktu aplikasi berdasarkan nilai di .env atau default ke Asia/Jakarta
$timezone = env('APP_TIMEZONE', 'Asia/Jakarta');
date_default_timezone_set($timezone);

/**
 * Fungsi untuk menangani kegagalan koneksi database
 *
 * @param string $detail Pesan kesalahan detail dari PDO
 */
function db_fail(string $detail): void
{
    // Log kesalahan ke error log server untuk debugging
    error_log($detail);

    // Jika dijalankan via CLI (misal: migration script), tampilkan error ke STDERR
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, "Koneksi database gagal: $detail\n");
        exit(1);
    }

    // Jika dijalankan via Web, kirim HTTP 500 dan response JSON
    http_response_code(500);
    header('Content-Type: application/json');
    $body = ['success' => false, 'code' => 'SERVER_ERROR', 'message' => 'Database connection failed'];

    // Tampilkan detail error hanya jika APP_DEBUG aktif di .env
    if (env('APP_DEBUG') === 'true') {
        $body['detail'] = $detail;
    }
    exit(json_encode($body));
}

// 3. Validasi konfigurasi wajib di .env
if (env('DB_NAME', '') === '' || env('DB_USER', '') === '') {
    db_fail('DB_NAME atau DB_USER di .env belum diisi');
}

// 4. Membangun DSN (Data Source Name) untuk PostgreSQL dengan sslmode=require
$dsn = sprintf(
    'pgsql:host=%s;port=%s;dbname=%s;sslmode=require',
    env('DB_HOST', 'localhost'),
    env('DB_PORT', '5432'),
    env('DB_NAME')
);

// 5. Inisialisasi koneksi PDO
try {
    $pdo = new PDO($dsn, env('DB_USER'), env('DB_PASSWORD'), [
        // Lempar exception jika terjadi error SQL
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        // Set fetch mode default ke associative array
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);

    // Sinkronisasi zona waktu session database dengan zona waktu aplikasi
    $pdo->exec('SET TIME ZONE ' . $pdo->quote($timezone));
} catch (PDOException $e) {
    // Tangani error koneksi (misal: password salah, host tidak ditemukan)
    db_fail($e->getMessage());
}