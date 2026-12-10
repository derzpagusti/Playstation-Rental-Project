<?php
/**
 * Asset Helper untuk NovaPS
 *
 * Menyediakan fungsi asset() untuk generate URL static files dengan cache busting.
 * Menggunakan file modification time (mtime) sebagai query string version (?v=timestamp).
 * Ini memastikan browser memuat file terbaru setelah deployment tanpa perlu clear cache manual.
 */

/**
 * Generate URL asset dengan cache busting berdasarkan file modification time
 *
 * Cara kerja:
 * 1. Normalisasi path: pastikan diawali '/'
 * 2. Resolve path absolut ke file di public/
 * 3. Jika file ada -> tambahkan ?v={mtime} (unix timestamp)
 * 4. Jika file tidak ada -> kembalikan path asli (tanpa version)
 *
 * Penggunaan di view/template:
 *   <link rel="stylesheet" href="<?= asset('css/app.css') ?>">
 *   <script src="<?= asset('js/app.js') ?>"></script>
 *   <img src="<?= asset('images/logo.png') ?>">
 *
 * Output contoh:
 *   /css/app.css?v=1703123456
 *
 * @param string $path Path relatif dari public/ (contoh: 'css/app.css', '/js/app.js')
 * @return string URL dengan atau tanpa query string version
 */
function asset(string $path): string
{
    // 1. Normalisasi path: pastikan diawali single slash
    // ltrim menghapus leading slash ganda jika user passing '/css/app.css'
    $path = '/' . ltrim($path, '/');

    // 2. Bangun path absolut ke filesystem
    // BASE_PATH didefinisikan di bootstrap.php (root project)
    // public/ adalah document root web server
    $file = BASE_PATH . '/public' . $path;

    // 3. Cek keberadaan file fisik
    // Jika tidak ada (404), kembalikan path asli tanpa version
    // Ini mencegah error pada asset yang memang tidak ada
    if (!is_file($file)) {
        return $path;
    }

    // 4. Ambil modification time (unix timestamp)
    // filemtime mengembalikan false jika error, int timestamp jika sukses
    $version = filemtime($file);

    // 5. Kembalikan URL dengan cache busting
    // ?v={timestamp} memaksa browser request ulang saat file berubah
    return $version !== false
        ? $path . '?v=' . $version
        : $path;
}