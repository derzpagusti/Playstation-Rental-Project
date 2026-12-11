<?php
/**
 * @file login.php
 * @description Customer Auth API - Login (Email/Phone + Password)
 *
 * Endpoint untuk customer login menggunakan email ATAU nomor HP + password.
 * Menggunakan session-based authentication (server-side source of truth).
 *
 * METHOD: POST
 * CONTENT-TYPE: application/json
 *
 * REQUEST BODY:
 * {
 *   "identifier": "email@example.com" | "08123456789",
 *   "password": "rahasia123"
 * }
 *
 * RESPONSE (200):
 * {
 *   "success": true,
 *   "data": {
 *     "user_id": 12,
 *     "full_name": "John Doe",
 *     "role": "customer",
 *     "phone": "08123456789",
 *     "email": "john@example.com",
 *     "address": "Jl. Contoh No. 123",
 *     "profile_complete": true,
 *     "identity_status": "Verified"
 *   }
 * }
 *
 * AUTH FLOW:
 * 1. Validasi input: identifier (string), password (string)
 * 2. Deteksi email vs phone: str_contains('@')
 * 3. Normalize phone: normalize_phone() -> format 08xxxxxxxxxx
 * 4. Query user: role='customer' + email/phone match
 * 5. Verify password: password_verify() dengan timing-safe dummy hash
 * 6. Regenerate session ID: renew_auth_session() (prevent fixation)
 * 7. Store auth data in $_SESSION['auth']
 * 8. Return user profile (no password_hash)
 *
 * SECURITY:
 * - Dummy hash untuk timing-safe verification (prevent user enumeration)
 * - Session regeneration on login (prevent fixation)
 * - Password fingerprint (SHA256) untuk detect password change
 * - No caching (Cache-Control: private, no-store)
 * - HTTPS only in production (secure cookies)
 *
 * ERROR CODES:
 * - 400 INVALID_JSON
 * - 405 METHOD_NOT_ALLOWED
 * - 422 VALIDATION_ERROR (identifier, password format)
 * - 401 INVALID_CREDENTIALS (wrong email/phone or password)
 * - 500 SERVER_ERROR (PDO exception)
 *
 * @author NovaPS Team
 * @version 1.0.0
 */

require __DIR__ . '/../../../app/includes/bootstrap.php';

// =========================================
// CACHING & METHOD VALIDATION
// =========================================
header('Cache-Control: private, no-store');

// Hanya menerima POST
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('METHOD_NOT_ALLOWED', 'Gunakan method POST', 405);
}

// =========================================
// READ & VALIDATE INPUT
// =========================================
$input = read_json_body();

$identifier = $input['identifier'] ?? null;
$password = $input['password'] ?? null;

// Validasi tipe data
if (
    !is_string($identifier) ||
    !is_string($password)
) {
    json_error(
        'VALIDATION_ERROR',
        'Email/nomor HP dan password wajib diisi',
        422
    );
}

$identifier = trim($identifier);
$passLen = strlen($password);

// Validasi panjang
if (
    $identifier === '' ||
    $passLen < 1 ||
    $passLen > 200
) {
    json_error(
        'VALIDATION_ERROR',
        'Email/nomor HP atau password tidak valid',
        422
    );
}

// =========================================
// DETECT EMAIL vs PHONE
// =========================================
$isEmail = str_contains($identifier, '@');

if ($isEmail) {
    // EMAIL: lowercase, validate format, max 100 chars
    $email = strtolower($identifier);

    if (strlen($email) > 100 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        json_error('VALIDATION_ERROR', 'Format email tidak valid', 422);
    }
} else {
    // PHONE: normalize_phone() -> format 08xxxxxxxxxx
    // Validasi regex: 08 diikuti 8-13 digit
    $phone = normalize_phone($identifier);

    if (!preg_match('/^08\d{8,13}$/', $phone)) {
        json_error('VALIDATION_ERROR', 'Format nomor HP tidak valid', 422);
    }
}

try {
    // -----------------------------------------
    // QUERY USER BY EMAIL OR PHONE
    // -----------------------------------------
    // Hanya role='customer' (admin login di endpoint terpisah)
    $stmt = $pdo->prepare(
        "SELECT
            user_id,
            role,
            full_name,
            phone,
            email,
            password_hash,
            address,
            identity_doc_type,
            identity_doc_url,
            identity_status
         FROM users
         WHERE role = 'customer'
           AND " . (
               $isEmail
                   ? 'lower(email) = :identifier'
                   : 'phone = :identifier'
           ) . "
         LIMIT 1"
    );

    $stmt->execute([
        'identifier' => $isEmail ? $email : $phone
    ]);

    $user = $stmt->fetch();

    // -----------------------------------------
    // TIMING-SAFE PASSWORD VERIFICATION
    // -----------------------------------------
    // Dummy hash agar verifikasi tetap dilakukan ketika user tidak ditemukan
    // Mencegah user enumeration via timing attack
    $dummyHash = '$2y$12$Fctyqx33xXy4/RRTTRkdheqD22IqSznpEjJTtySlLmZLGBOJG7oZC';

    $hashToVerify = ($user && !empty($user['password_hash']) ? $user['password_hash'] : $dummyHash);
    $passwordValid = password_verify($password, $hashToVerify);

    // Validasi: user exist + has password_hash + password valid
    if (!$user || empty($user['password_hash']) || !$passwordValid) {
        json_error('INVALID_CREDENTIALS', 'Email/nomor HP atau password salah', 401);
    }

    // -----------------------------------------
    // SESSION REGENERATION (SECURITY)
    // -----------------------------------------
    // Regenerasi ID session untuk prevent session fixation
    renew_auth_session();

    // -----------------------------------------
    // STORE AUTH DATA IN SESSION
    // -----------------------------------------
    $authData = [
        'user_id' => (int) $user['user_id'],
        'full_name' => $user['full_name'],
        'role' => 'customer',
        // Password fingerprint: detect password change di request selanjutnya
        'password_fingerprint' => hash('sha256', $user['password_hash'])
    ];

    $_SESSION['auth'] = $authData;

    // -----------------------------------------
    // PROFILE COMPLETENESS CHECK
    // -----------------------------------------
    // Frontend butuh tahu apakah profile lengkap (phone + address)
    $profileComplete = !empty($user['phone']) && !empty($user['address']);

    // -----------------------------------------
    // SUCCESS RESPONSE (NO PASSWORD_HASH)
    // -----------------------------------------
    json_response([
        'success' => true,
        'data' => [
            'user_id' => (int) $user['user_id'],
            'full_name' => $user['full_name'],
            'role' => 'customer',
            'phone' => $user['phone'],
            'email' => $user['email'],
            'address' => $user['address'],
            'profile_complete' => $profileComplete,
            'identity_status' => $user['identity_status']
        ]
    ]);

} catch (PDOException $e) {
    error_log('Customer Login API Error: ' . $e->getMessage());
    json_error('SERVER_ERROR', 'Terjadi kesalahan internal pada server', 500);
}