<?php
/**
 * Konfigurasi Lingkungan (Environment Configuration) untuk NovaPS
 *
 * Berisi fungsi untuk memuat dan mengakses variabel konfigurasi dari file .env.
 * Memungkinkan aplikasi membaca pengaturan tanpa hard-coding nilai.
 */

// File penanganan pembacaan variabel lingkungan (.env) untuk aplikasi NovaPS

/**
 * Membaca dan memuat variabel lingkungan dari file .env ke dalam superglobal $_ENV
 *
 * Fungsi ini mem-parsing file .env yang berisi pasangan key=value, mengabaikan komentar,
 * dan menyimpan hasilnya ke dalam array $_ENV untuk diakses oleh seluruh aplikasi.
 *
 * @param string $path Jalur direktori/path menuju file .env (misal: __DIR__ . '/../../.env')
 * @return void
 */
function loadEnv(string $path): void
{
    // 1. Memeriksa apakah file .env tersedia di path yang ditentukan
    // Jika file tidak ditemukan, fungsi berakhir tanpa melakukan apa-apa
    if (!file_exists($path)) {
        return;
    }

    // 2. Membaca baris-baris file .env, mengabaikan baris kosong dan karakter newline
    // FILE_IGNORE_NEW_LINES: mencegah penambahan newline otomatis
    // FILE_SKIP_EMPTY_LINES: melewatkan baris yang hanya berisi spasi/tab
    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

    // 3. Iterasi setiap baris untuk mengekstrak key dan value
    foreach ($lines as $line) {
        $line = trim($line);

        // Abaikan baris komentar (#) atau baris yang tidak memiliki tanda sama dengan (=)
        // Ini mencegah pemrosesan baris yang tidak valid sebagai konfigurasi
        if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
            continue;
        }

        // Memisah baris menjadi kunci (key) dan nilai (value) berdasarkan tanda '=' pertama
        // explode dengan limit 2 memastikan hanya pemisahan pertama yang digunakan
        [$key, $value] = explode('=', $line, 2);
        $key = trim($key);
        $value = trim($value);

        // Menghapus tanda petik ganda/tunggal yang mengapit nilai
        // Contoh: "database_name" menjadi database_name
        if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && $value[-1] === $value[0]) {
            $value = substr($value, 1, -1);
        }

        // Menyimpan pasangan key-value ke dalam superglobal $_ENV
        // $_ENV dapat diakses oleh seluruh aplikasi melalui fungsi env()
        $_ENV[$key] = $value;
    }
}

/**
 * Mengambil nilai variabel lingkungan berdasarkan kunci (key)
 *
 * Mencari nilai konfigurasi terlebih dahulu di $_ENV (yang telah dimuat oleh loadEnv),
 * jika tidak ditemukan, mencari di variabel lingkungan sistem operasi (getenv).
 *
 * @param string $key Nama variabel lingkungan yang dicari (misal: "DB_HOST")
 * @param mixed $default Nilai default jika kunci tidak ditemukan (default: null)
 * @return mixed Nilai konfigurasi yang diminta atau nilai default
 */
function env(string $key, $default = null)
{
    // Mengambil nilai dari $_ENV (prioritas lebih tinggi) atau getenv() (fallback)
    $value = $_ENV[$key] ?? getenv($key);

    // Kembalikan nilai default jika variabel tidak ditemukan (baik di $_ENV maupun getenv)
    // $value === false memeriksa kasus ketika getenv mengembalikan false
    return $value === false ? $default : $value;
}