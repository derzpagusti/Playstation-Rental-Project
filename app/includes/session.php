<?php
declare(strict_types=1);

/**
 * Session Management untuk NovaPS
 *
 * Mengelola session PHP terpisah untuk konteks Customer dan Admin:
 * - Customer: cookie name 'novaps_customer', role 'customer'
 * - Admin/Owner: cookie name 'novaps_admin', role 'admin' atau 'owner'
 *
 * Keamanan:
 * - Strict mode enabled (session.use_strict_mode=1)
 * - HTTPOnly cookies (tidak akses via JavaScript)
 * - Secure cookies di production (HTTPS only)
 * - SameSite=Lax (proteksi CSRF basic)
 * - Session regeneration pada login/renew
 * - Context validation (mencegah session crossing admin<->customer)
 * - Password fingerprint validation (logout otomatis jika password berubah)
 */

/**
 * Tentukan konteks session dari script yang dieksekusi
 *
 * Menggunakan SCRIPT_FILENAME untuk menentukan apakah request
 * menuju area admin (/public/admin/, /public/api/admin/) atau customer.
 *
 * @return string 'admin' atau 'customer'
 * @throws RuntimeException jika tidak bisa resolve path
 */
function resolve_session_context(): string
{
    // 1. Ambil path absolut script yang dieksekusi
    $script = realpath($_SERVER['SCRIPT_FILENAME'] ?? '');

    // 2. Validasi path resolvable
    if ($script === false) {
        throw new RuntimeException('Unable to resolve session context');
    }

    // 3. Normalisasi path separator (Windows backslash -> forward slash)
    $script = str_replace('\\', '/', $script);

    // 4. Resolve path absolut ke direktori public/
    $publicPath = realpath(BASE_PATH . '/public');

    if ($publicPath === false) {
        throw new RuntimeException('Public directory not found');
    }

    $publicPath = str_replace('\\', '/', $publicPath);

    // 5. Definisikan prefix path area admin
    $adminPagePath = $publicPath . '/admin/';      // Halaman admin (HTML)
    $adminApiPath = $publicPath . '/api/admin/';   // API admin

    // 6. Cek apakah script berada di bawah path admin
    if (str_starts_with($script, $adminPagePath) || str_starts_with($script, $adminApiPath)) {
        return 'admin';
    }

    // Default: konteks customer (halaman depan, API customer, dll)
    return 'customer';
}

/**
 * Mulai/lanjutkan session aplikasi sesuai konteks (admin/customer)
 *
 * Fungsi ini:
 * - Menentukan konteks dari resolve_session_context()
 * - Set nama session cookie berbeda per konteks (isolasi)
 * - Konfigurasi cookie security (httponly, secure, samesite)
 * - Validasi session existing tidak "cross-contamination" antar konteks
 * - Validasi role session cocok dengan konteks
 *
 * Dipanggil sekali di bootstrap.php pada setiap request.
 *
 * @return void
 * @throws RuntimeException jika session gagal dimulai
 */
function start_app_session(): void
{
    // 1. Jika session sudah aktif, jangan mulai ulang
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    // 2. Tentukan konteks: 'admin' atau 'customer'
    $context = resolve_session_context();

    // 3. Nama session cookie berbeda per konteks (isolasi total)
    // Mencegah admin session dipakai di customer area dan sebaliknya
    $sessionName = $context === 'admin' ? 'novaps_admin' : 'novaps_customer';

    // 4. Lifetime session dari .env (default 8 jam = 28800 detik)
    $sessionLifeTime = (int) env('SESSION_LIFETIME', 28800);

    // 5. Secure cookie hanya di non-local environment (production/staging HTTPS)
    $appEnv = env('APP_ENV', 'local');
    $isSecure = ($appEnv !== 'local');

    // 6. Konfigurasi PHP session ini (runtime, tidak permanen)
    ini_set('session.gc_maxlifetime', (string) $sessionLifeTime); // Garbage collection lifetime
    ini_set('session.use_strict_mode', '1');        // Tolak session ID tidak valid
    ini_set('session.use_only_cookies', '1');       // Hanya cookie, tidak URL parameter
    ini_set('session.use_trans_sid', '0');          // Jangan tambah SID ke URL

    // 7. Set nama session cookie
    session_name($sessionName);

    // 8. Konfigurasi cookie parameter
    session_set_cookie_params([
        'lifetime' => $sessionLifeTime,  // Expire time (detik)
        'path' => '/',                   // Valid untuk seluruh domain
        'secure' => $isSecure,           // HTTPS only di production
        'httponly' => true,              // Tidak akses via JavaScript (XSS protection)
        'samesite' => 'Lax',             // CSRF protection (Lax = allow link navigation)
    ]);

    // 9. Mulai session
    if (!session_start()) {
        throw new RuntimeException('Unable to start session.');
    }

    /* ========================================
       Defense in Depth: Context & Auth Validation
       ======================================== */

    // 10. Ambil context yang tersimpan di session (dari request sebelumnya)
    $storedContext = $_SESSION['_context'] ?? null;

    // 11. Ambil data auth dari session
    $auth = $_SESSION['auth'] ?? null;

    // 12. Role yang diizinkan per konteks
    // Admin context: hanya admin & owner
    // Customer context: hanya customer
    $allowedRoles = $context === 'admin' ? ['admin', 'owner'] : ['customer'];

    // 13. Validasi auth: null (belum login) ATAU role cocok & user_id valid
    $validAuth = $auth === null || (
        is_array($auth) && in_array($auth['role'] ?? null, $allowedRoles, true)
            && (int) ($auth['user_id'] ?? 0) > 0
    );

    // 14. Deteksi cross-contamination:
    // - Context berubah (admin -> customer atau sebaliknya) DAN session tidak kosong
    // - ATAU auth tidak valid untuk konteks ini
    // Jika terdeteksi: abort session lama, buat session baru bersih
    if (($storedContext !== $context && $_SESSION !== []) || !$validAuth) {
        // Jangan hapus session milik konteks lain (session_abort tidak destroy)
        session_abort();

        // Hapus cookie session ini dari browser
        unset($_COOKIE[$sessionName]);
        // Reset session ID
        session_id('');

        // Mulai session baru bersih
        if (!session_start()) {
            throw new RuntimeException('Unable to initialize session');
        }

        // Kosongkan superglobal $_SESSION
        $_SESSION = [];
    }

    // 15. Simpan konteks ke session untuk request berikutnya
    $_SESSION['_context'] = $context;
}

/**
 * Regenerasi session ID dan bersihkan data auth (logout/renew)
 *
 * Dipanggil saat:
 * - Login berhasil (mencegah session fixation)
 * - Password fingerprint tidak cocok (password berubah)
 * - Logout manual
 *
 * @return void
 * @throws RuntimeException jika session tidak aktif atau regenerate gagal
 */
function renew_auth_session(): void
{
    // 1. Pastikan session aktif
    if (session_status() !== PHP_SESSION_ACTIVE) {
        throw new RuntimeException('Session is not active');
    }

    // 2. Resolve konteks saat ini
    $context = resolve_session_context();

    // 3. Regenerate session ID (delete old session file, create new)
    // true = hapus file session lama
    if (!session_regenerate_id(true)) {
        throw new RuntimeException('Unable to regenerate session ID');
    }

    // 4. Reset session data hanya dengan konteks
    // Menghapus auth, fingerprint, dll - user harus login ulang
    $_SESSION = ['_context' => $context];
}