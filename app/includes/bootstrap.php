<?php
/**
 * Application Bootstrap untuk NovaPS
 *
 * File ini adalah entry point yang di-include di awal setiap request (web & API).
 * Tanggung jawab:
 * 1. Load konfigurasi environment (.env)
 * 2. Setup error handling & debugging
 * 3. Definisi konstanta BASE_PATH
 * 4. Setup CORS headers untuk API
 * 5. Handle preflight OPTIONS request
 * 6. Inisialisasi session (customer/admin terpisah)
 * 7. Set cache control untuk halaman autentikasi
 * 8. Load dependencies: response, helpers, database, auth
 * 9. Validasi session terhadap database (security: password fingerprint)
 */

// 1. Load environment configuration (.env)
// require_once env.php terlebih dahulu, lalu panggil loadEnv()
require_once __DIR__ . '/../config/env.php';
// Path .env ada di root project (2 level naik dari app/includes/)
loadEnv(dirname(__DIR__, 2) . '/.env');

// 2. Konfigurasi error handling berdasarkan APP_DEBUG
// APP_DEBUG=true -> tampilkan error detail (development)
// APP_DEBUG=false -> sembunyikan error (production)
$appDebug = filter_var(env('APP_DEBUG', false), FILTER_VALIDATE_BOOLEAN);
ini_set('display_errors', $appDebug ? '1' : '0');
ini_set('display_startup_errors', $appDebug ? '1' : '0');

// 3. Definisi BASE_PATH: root directory project
// Digunakan oleh fungsi asset(), storage_config(), dll untuk resolve path absolut
define('BASE_PATH', dirname(__DIR__, 2));

// 4. Load asset helper (versioning static files)
// Harus setelah BASE_PATH didefinisikan
require_once __DIR__ . '/assets.php';

/* ========================================
   CORS (Cross-Origin Resource Sharing) Setup
   ======================================== */

// 5. Baca daftar origin yang diizinkan dari .env (comma-separated)
// Contoh: CORS_ALLOWED_ORIGINS="https://novaps.com,https://app.novaps.com"
$allowedOriginStr = env('CORS_ALLOWED_ORIGINS', '');

// Parse string ke array, trim whitespace setiap item
$allowedOrigins = array_map('trim', explode(',', $allowedOriginStr));

// Ambil Origin header dari request (dikirim browser untuk cross-origin request)
$httpOrigin = $_SERVER['HTTP_ORIGIN'] ?? '';

// Jika request punya Origin DAN origin tersebut diizinkan -> set header CORS
if ($httpOrigin !== '' && in_array($httpOrigin, $allowedOrigins, true)) {
    // Allow credentials (cookies) untuk cross-origin
    header("Access-Control-Allow-Origin: $httpOrigin");
    header("Access-Control-Allow-Credentials: true");
    // Header yang diizinkan di request
    header("Access-Control-Allow-Headers: Content-Type");
    // Method yang diizinkan
    header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
    // Vary: Origin penting untuk caching proxy/CDN
    header("Vary: Origin");
}

/* ========================================
   Preflight OPTIONS Request Handler
   ======================================== */

// 6. Handle CORS preflight (browser kirim OPTIONS sebelum request sebenarnya)
// Respond 200 OK dengan header CORS, lalu exit (tidak lanjut ke aplikasi)
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

/* ========================================
   Session Initialization
   ======================================== */

// 7. Load session handler (customer/admin terpisah via cookie name)
require_once __DIR__ . '/session.php';

// Mulai/lanjutkan session sesuai konteks (admin vs customer)
start_app_session();

/* ========================================
   Cache Control untuk Halaman Authenticated
   ======================================== */

// 8. Jika user sudah login (ada $_SESSION['auth']), set cache control private
// Mencegah caching halaman sensitif di proxy/CDN/browser history
if (isset($_SESSION['auth'])) {
    header('Cache-Control: private, no-store');
}

/* ========================================
   Load Core Dependencies
   ======================================== */

// 9. Response helpers (json_response, json_error)
require_once __DIR__ . '/response.php';

// 10. General helpers (read_json_body, normalize_phone, validate_scheduled_at, dll)
require_once __DIR__ . '/helpers.php';

// 11. Database connection (PDO instance $pdo tersedia global)
// File ini juga meng-set timezone PostgreSQL session
require_once __DIR__ . '/../config/db.php';

// 12. Auth middleware (require_login, require_customer_page)
require_once __DIR__ . '/auth.php';

/* ========================================
   Session Validation Against Database
   ======================================== */

// 13. Validasi session pengguna terhadap database (security hardening)
// Mencegah session fixation & memastikan password tidak berubah sejak login

// Ambil data auth dari session (sudah divalidasi basic di start_app_session)
$auth = $_SESSION['auth'] ?? null;

if (is_array($auth)) {
    // Validasi user_id: harus integer positif (>= 1)
    $userId = filter_var(
        $auth['user_id'] ?? null,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );

    // Ambil role dari session
    $role = $auth['role'] ?? null;

    // Password fingerprint: hash SHA256 dari password_hash di database
    // Digunakan untuk deteksi perubahan password (logout otomatis jika berubah)
    $sessionFingerprint =
        $auth['password_fingerprint'] ?? '';

    $validSession = false;

    // Validasi basic: user_id valid & role sah
    if (
        $userId !== false
        && $userId !== null
        && in_array(
            $role,
            ['customer', 'admin', 'owner'],
            true
        )
    ) {
        // Query password_hash saat ini dari database
        $stmt = $pdo->prepare(
            "SELECT password_hash
             FROM users
             WHERE user_id = :user_id
               AND role = :role"
        );

        $stmt->execute([
            'user_id' => $userId,
            'role' => $role
        ]);

        // fetchColumn: ambil nilai kolom pertama (password_hash) atau false
        $currentHash = $stmt->fetchColumn();

        // Validasi fingerprint:
        // - currentHash harus string non-kosong
        // - sessionFingerprint harus string
        // - hash_equals (timing-safe) antara SHA256(currentHash) dan sessionFingerprint
        $validSession =
            is_string($currentHash)
            && $currentHash !== ''
            && is_string($sessionFingerprint)
            && hash_equals(
                hash('sha256', $currentHash),
                $sessionFingerprint
            );
    }

    // Jika session tidak valid (password berubah, user dihapus, dll) -> renew (logout)
    if (!$validSession) {
        renew_auth_session();
    }
}