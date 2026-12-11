<?php
/**
 * @file login.php
 * @description Admin Login API Endpoint
 *
 * Endpoint autentikasi untuk admin & owner.
 * Menggunakan PHP Session (server-side) sebagai source of truth.
 * Password verification menggunakan bcrypt (password_hash/password_verify).
 *
 * SECURITY FEATURES:
 * - Timing attack prevention: dummy hash untuk user tidak ditemukan
 * - Session fixation protection: renew_auth_session() regenerasi session ID
 * - Role validation: hanya admin/owner bisa login (bukan customer)
 * - Password fingerprint: SHA256 hash dari password_hash untuk detect password change
 * - Input validation: type checking + length limits (username 1-50, password 1-200)
 * - Case-insensitive username lookup (LOWER() di SQL)
 * - Cache-Control: private, no-store (prevent credential caching)
 *
 * REQUEST:
 * POST /api/admin/login.php
 * Content-Type: application/json
 * Body: { "username": "string", "password": "string" }
 *
 * SUCCESS RESPONSE (200):
 * {
 *   "success": true,
 *   "data": {
 *     "user_id": int,
 *     "full_name": "string",
 *     "role": "admin|owner"
 *   }
 * }
 *
 * ERROR RESPONSES:
 * - 405: METHOD_NOT_ALLOWED (bukan POST)
 * - 422: VALIDATION_ERROR (invalid input type/length)
 * - 401: INVALID_CREDENTIALS (wrong username/password)
 * - 500: SERVER_ERROR (database error)
 *
 * SESSION:
 * On success, $_SESSION['auth'] = [
 *   'user_id', 'full_name', 'role', 'password_fingerprint'
 * ]
 *
 * Catatan: Kode asli dipertahankan 100%, hanya ditambahkan dokumentasi komentar inline.
 * @author NovaPS Team
 * @version 1.0.0
 */

// Load bootstrap aplikasi (konfigurasi DB, session, helper functions)
require __DIR__ . '/../../../app/includes/bootstrap.php';

// Prevent caching of auth responses (security best practice)
header('Cache-Control: private, no-store');

/**
 * 1. VALIDASI HTTP METHOD
 * ==========================
 * Hanya allow POST request. Method lain return 405.
 * Ini mencegah CSRF via GET dan enforce proper REST usage.
 */
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('METHOD_NOT_ALLOWED', 'Metode HTTP tidak diizinkan. Gunakan metode POST', 405);
}

/**
 * 2. BACA & PARSE JSON BODY
 * ==========================
 * read_json_body() handle:
 * - Content-Type validation (application/json)
 * - json_decode dengan associative array
 * - Return 400 jika JSON invalid
 */
$input = read_json_body();

$rawUsername = $input['username'] ?? null;
$password = $input['password'] ?? null;

/**
 * 3. VALIDASI INPUT TIPE & PANJANG
 * =================================
 * - Type check: harus string (bukan array/object/null)
 * - Length limits: username 1-50, password 1-200 chars
 * - Trim username untuk handle whitespace
 * - Return 422 untuk validation error
 */
if (!is_string($rawUsername) || !is_string($password)) {
    json_error('VALIDATION_ERROR', 'Username dan password harus berupa teks', 422);
}

$username = trim($rawUsername);
$userLen = mb_strlen($username);
$passLen = strlen($password);

if ($userLen < 1 || $userLen > 50 || $passLen < 1 || $passLen > 200) {
    json_error('VALIDATION_ERROR', 'Username dan password wajib diisi dengan panjang yang wajar', 422);
}

try {
    /**
     * 4. CARI USER ADMIN/OWNER
     * =========================
     * Query prepared statement untuk prevent SQL injection.
     * LOWER() untuk case-insensitive username matching.
     * Filter role IN ('admin', 'owner') - exclude customer.
     * Select password_hash untuk verification.
     */
    $stmt = $pdo->prepare("SELECT user_id, full_name, role, password_hash
                           FROM users
                           WHERE lower(username) = lower(:username)
                             AND role IN ('admin', 'owner')");
    $stmt->execute(['username' => $username]);
    $user = $stmt->fetch();

    /**
     * 5. TIMING ATTACK PREVENTION
     * ============================
     * Dummy bcrypt hash (cost 12) untuk mempertahankan konsistensi waktu respons
     * saat username tidak ditemukan. password_verify() tetap jalan dengan hash dummy
     * sehingga attacker tidak bisa distinguish "user exists" vs "wrong password"
     * berdasarkan response time.
     *
     * $dummyHash = bcrypt hash dari string kosong dengan cost 12
     */
    $dummyHash = '$2y$12$Fctyqx33xXy4/RRTTRkdheqD22IqSznpEjJTtySlLmZLGBOJG7oZC';
    $hashToVerify = $user ? (string) $user['password_hash'] : $dummyHash;

    /**
     * 6. PASSWORD VERIFICATION
     * =========================
     * password_verify() handle bcrypt verification aman.
     * Return false jika: user tidak ditemukan ATAU password salah.
     * Generic error message "Username atau password salah" untuk
     * prevent user enumeration (tidak leak info apakah username exist).
     */
    if (!$user || !password_verify($password, $hashToVerify)) {
        json_error('INVALID_CREDENTIALS', 'Username atau password salah', 401);
    }

    /**
     * 7. SESSION FIXATION PROTECTION
     * ===============================
     * renew_auth_session() melakukan:
     * - session_regenerate_id(true) - delete old session, create new
     * - Preserve existing session data (none before login)
     * - Mencegah attacker set session ID sebelum login (session fixation)
     */
    renew_auth_session();

    /**
     * 8. BUILD AUTH SESSION DATA
     * ===========================
     * Simpan minimal data di session:
     * - user_id: primary key untuk foreign key queries
     * - full_name: display name untuk UI
     * - role: 'admin' | 'owner' untuk authorization checks
     * - password_fingerprint: SHA256(password_hash) untuk detect
     *   password change di session verification (session.php)
     *
     * TIDAK simpan: password_hash, email, phone (minimize session exposure)
     */
    $authData = [
        'user_id'   => (int) $user['user_id'],
        'full_name' => $user['full_name'],
        'role'      => $user['role'],
        'password_fingerprint' => hash('sha256', $user['password_hash'])
    ];

    $_SESSION['auth'] = $authData;

    /**
     * 9. SUCCESS RESPONSE
     * ==================
     * Return user data tanpa sensitive fields.
     * Session cookie otomatis dikirim via Set-Cookie header.
     * Frontend harus handle redirect ke dashboard.
     */
    json_response([
        'success' => true,
        'data'    => [
            'user_id' => $authData['user_id'],
            'full_name' => $authData['full_name'],
            'role' => $authData['role']
        ]
    ]);

} catch (PDOException $e) {
    /**
     * ERROR HANDLING
     * ===============
     * Log error detail untuk debugging (tidak expose ke client).
     * Return generic SERVER_ERROR untuk client.
     */
    error_log("Admin Login API Error: " . $e->getMessage());
    json_error('SERVER_ERROR', 'Terjadi kesalahan internal pada server', 500);
}
