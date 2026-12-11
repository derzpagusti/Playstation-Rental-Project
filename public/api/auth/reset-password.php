<?php
/**
 * @file reset-password.php
 * @description Customer Auth API - Password Management (Reset/Change/PIN)
 *
 * Endpoint untuk manajemen kredensial customer:
 * - mode=reset: Reset password via email/phone + Recovery PIN (lupa password)
 * - mode=change: Ganti password login (butuh current password)
 * - mode=pin: Ganti Recovery PIN (butuh current PIN)
 *
 * METHOD: POST
 * CONTENT-TYPE: application/json
 * AUTH: Session (change/pin) atau CSRF token (reset)
 *
 * REQUEST BODY (mode=reset - lupa password):
 * {
 *   "mode": "reset",
 *   "csrf": "token_from_session",
 *   "identifier": "email@example.com" | "08123456789",
 *   "recovery_pin": "123456",
 *   "new_password": "baru123",
 *   "confirm_password": "baru123"
 * }
 *
 * REQUEST BODY (mode=change - ganti password login):
 * {
 *   "mode": "change",
 *   "csrf": "token_from_session",
 *   "current_password": "lama123",
 *   "new_password": "baru456",
 *   "confirm_password": "baru456"
 * }
 *
 * REQUEST BODY (mode=pin - ganti recovery PIN):
 * {
 *   "mode": "pin",
 *   "csrf": "token_from_session",
 *   "recovery_pin": "654321",
 *   "confirm_pin": "654321"
 * }
 *
 * RESPONSE (200):
 * {
 *   "success": true,
 *   "message": "Password successfully updated." | "Recovery PIN successfully updated."
 * }
 *
 * SECURITY FEATURES:
 * - CSRF token (password_csrf di session) dengan hash_equals
 * - Rate limiting per IP (30 req/window) & per account (5 req/window)
 *   via recovery_rate_allow() dari app/includes/recovery.php
 * - Row lock: SELECT ... FOR UPDATE pada users
 * - Dummy hash untuk timing-safe verification (prevent enumeration)
 * - Password: min 8 chars, max 72, contains digit, not null byte
 * - New password != current password check
 * - Recovery PIN: 6 digits, valid_recovery_pin() check
 * - Auto-logout after password change (session destroy + regenerate)
 * - Admin/Owner forbidden from using this endpoint
 *
 * MODE DIFFERENCES:
 * - reset: No session required, uses identifier + recovery PIN
 * - change: Requires customer session, uses current password
 * - pin: Requires customer session, uses current PIN
 *
 * ERROR CODES:
 * - 400 INVALID_JSON
 * - 403 INVALID_CSRF / FORBIDDEN (admin/owner)
 * - 405 METHOD_NOT_ALLOWED
 * - 409 INVALID_MODE (logged in user can't use reset)
 * - 401 UNAUTHORIZED (no session for change/pin)
 * - 422 VALIDATION_ERROR / INVALID_PASSWORD / INVALID_RECOVERY_PIN
 * - 429 TOO_MANY_ATTEMPTS (rate limit)
 * - 401 INVALID_CREDENTIALS (wrong PIN/password)
 * - 422 SAME_PASSWORD (new == current)
 * - 500 SERVER_ERROR
 *
 * @author NovaPS Team
 * @version 1.0.0
 */

declare(strict_types=1);

require_once __DIR__ . '/../../../app/includes/bootstrap.php';
require_once __DIR__ . '/../../../app/includes/recovery.php';

// =========================================
// CACHING & METHOD VALIDATION
// =========================================
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error(
        'METHOD_NOT_ALLOWED',
        'Gunakan method POST.',
        405
    );
}

// =========================================
// READ INPUT & CSRF VALIDATION
// =========================================
$input = read_json_body();

$mode = $input['mode'] ?? null;
$csrf = $input['csrf'] ?? null;

$sessionCsrf = $_SESSION['password_csrf'] ?? null;

// CSRF token validation (timing-safe dengan hash_equals)
if (
    !is_string($csrf) ||
    !is_string($sessionCsrf) ||
    !hash_equals($sessionCsrf, $csrf)
) {
    json_error(
        'INVALID_CSRF',
        'Sesi form tidak valid. Muat ulang halaman.',
        403
    );
}

// Validasi mode
if (!in_array($mode, ['reset', 'change', 'pin'], true)) {
    json_error(
        'VALIDATION_ERROR',
        'Invalid request mode.',
        422
    );
}

// =========================================
// SESSION AUTH CHECK
// =========================================
$auth = $_SESSION['auth'] ?? null;

$isCustomer = is_array($auth)
    && ($auth['role'] ?? null) === 'customer'
    && (int) ($auth['user_id'] ?? 0) > 0;

// Admin dan owner tidak boleh memakai endpoint customer
if ($auth !== null && !$isCustomer) {
    json_error(
        'FORBIDDEN',
        'Akses tidak diizinkan.',
        403
    );
}

// Mode reset hanya untuk user yang BELUM login (lupa password)
if ($mode === 'reset' && $isCustomer) {
    json_error(
        'INVALID_MODE',
        'Gunakan Change Password dari akun Anda.',
        409
    );
}

// Mode change/pin butuh session customer
if ($mode !== 'reset' && !$isCustomer) {
    json_error(
        'UNAUTHORIZED',
        'Silakan login terlebih dahulu.',
        401
    );
}

// =========================================
// READ PASSWORD/PIN FIELDS
// =========================================
$newPassword = $input['new_password'] ?? '';
$confirmPassword = $input['confirm_password'] ?? '';
$currentPassword = $input['current_password'] ?? '';
$pin = $input['recovery_pin'] ?? '';
$confirmPin = $input['confirm_pin'] ?? '';

/* ---------- VALIDATION ---------- */

// Validasi password (reset & change modes)
if ($mode !== 'pin') {
    if (
        !is_string($newPassword) ||
        !is_string($confirmPassword) ||
        strlen($newPassword) < 8 ||
        strlen($newPassword) > 72 ||
        str_contains($newPassword, "\0") ||
        !preg_match('/\d/', $newPassword) ||
        $newPassword !== $confirmPassword
    ) {
        json_error(
            'INVALID_PASSWORD',
            'Password harus 8-72 byte, mengandung angka, dan sesuai dengan konfirmasi.',
            422
        );
    }
}

// Validasi mode=reset: identifier + recovery PIN
if ($mode === 'reset') {
    $identifier = $input['identifier'] ?? null;

    if (
        !is_string($identifier) ||
        trim($identifier) === '' ||
        strlen($identifier) > 100 ||
        !is_string($pin) ||
        !preg_match('/^[0-9]{6}$/D', $pin)
    ) {
        json_error(
            'VALIDATION_ERROR',
            'Email/nomor HP dan Recovery PIN wajib valid.',
            422
        );
    }

    $identifier = trim($identifier);
    $isEmail = str_contains($identifier, '@');

    if ($isEmail) {
        $identifier = strtolower($identifier);

        if (!filter_var($identifier, FILTER_VALIDATE_EMAIL)) {
            json_error(
                'VALIDATION_ERROR',
                'Format email tidak valid.',
                422
            );
        }
    } else {
        $identifier = normalize_phone($identifier);

        if (!preg_match('/^08\d{8,13}$/', $identifier)) {
            json_error(
                'VALIDATION_ERROR',
                'Format nomor HP tidak valid.',
                422
            );
        }
    }
} else {
    // Mode change/pin: current password required
    if (
        !is_string($currentPassword) ||
        $currentPassword === '' ||
        strlen($currentPassword) > 72 ||
        str_contains($currentPassword, "\0")
    ) {
        json_error(
            'VALIDATION_ERROR',
            'Password saat ini wajib diisi.',
            422
        );
    }
}

// Validasi mode=pin: recovery PIN baru
if ($mode === 'pin') {
    if (
        !is_string($pin) ||
        !is_string($confirmPin) ||
        !valid_recovery_pin($pin) ||
        $pin !== $confirmPin
    ) {
        json_error(
            'INVALID_RECOVERY_PIN',
            'Recovery PIN tidak valid atau konfirmasinya berbeda.',
            422
        );
    }
}

/* ---------- AUTHENTICATION & RATE LIMITING ---------- */

try {
    // Rate limiting by IP (30 requests per window)
    // Jangan percaya X-Forwarded-For langsung (spoofable)
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';

    if (!recovery_rate_allow('ip:' . $ip, 30)) {
        json_error(
            'TOO_MANY_ATTEMPTS',
            'Terlalu banyak percobaan. Coba lagi nanti.',
            429
        );
    }

    $pdo->beginTransaction();

    // -----------------------------------------
    // FETCH USER WITH ROW LOCK (FOR UPDATE)
    // -----------------------------------------
    if ($mode === 'reset') {
        // Reset: cari by email/phone
        $where = $isEmail
            ? 'lower(email) = :identifier'
            : 'phone = :identifier';

        $stmt = $pdo->prepare(
            "SELECT user_id,
                    password_hash,
                    recovery_pin_hash
             FROM users
             WHERE role = 'customer'
               AND $where
             FOR UPDATE"
        );

        $stmt->execute([
            'identifier' => $identifier
        ]);

    } else {
        // Change/PIN: cari by user_id dari session
        $stmt = $pdo->prepare(
            "SELECT user_id,
                    password_hash,
                    recovery_pin_hash
             FROM users
             WHERE role = 'customer'
               AND user_id = :user_id
             FOR UPDATE"
        );

        $stmt->execute([
            'user_id' => (int) $auth['user_id']
        ]);
    }

    $user = $stmt->fetch();

    // Account key untuk rate limiting per akun (5 req/window)
    $accountKey = $user
        ? 'account:' . $mode . ':' . $user['user_id']
        : 'unknown:' . $mode . ':' . hash(
            'sha256',
            $identifier ?? (string) ($auth['user_id'] ?? '')
        );

    if (!recovery_rate_allow($accountKey, 5)) {
        $pdo->rollBack();

        json_error(
            'TOO_MANY_ATTEMPTS',
            'Terlalu banyak percobaan. Coba lagi nanti.',
            429
        );
    }

    // -----------------------------------------
    // VERIFY CREDENTIALS (TIMING-SAFE)
    // -----------------------------------------
    // Dummy hash untuk timing-safe verification
    $dummyHash =
        '$2y$12$Fctyqx33xXy4/RRTTRkdheqD22IqSznpEjJTtySlLmZLGBOJG7oZC';

    if ($mode === 'reset') {
        // Verify recovery PIN
        $storedHash = $user['recovery_pin_hash']
            ?? $dummyHash;

        $verified = verify_recovery_pin(
            $pin,
            $storedHash
        );

        $valid = $user
            && !empty($user['recovery_pin_hash'])
            && $verified;

    } else {
        // Verify current password
        $storedHash = $user['password_hash']
            ?? $dummyHash;

        $verified = password_verify(
            $currentPassword,
            $storedHash
        );

        $valid = $user
            && !empty($user['password_hash'])
            && $verified;
    }

    if (!$valid) {
        $pdo->rollBack();

        json_error(
            'INVALID_CREDENTIALS',
            'Informasi verifikasi akun tidak valid.',
            401
        );
    }

    /* ---------- UPDATE CREDENTIALS ---------- */

    if ($mode === 'pin') {
        // UPDATE RECOVERY PIN
        $update = $pdo->prepare(
            "UPDATE users
             SET recovery_pin_hash = :hash
             WHERE user_id = :user_id
               AND role = 'customer'"
        );

        $update->execute([
            'hash' => hash_recovery_pin($pin),
            'user_id' => $user['user_id']
        ]);

    } else {
        // UPDATE PASSWORD

        // Cek password baru != password lama
        if (
            !empty($user['password_hash']) &&
            password_verify(
                $newPassword,
                $user['password_hash']
            )
        ) {
            $pdo->rollBack();

            json_error(
                'SAME_PASSWORD',
                'Password baru harus berbeda.',
                422
            );
        }

        $update = $pdo->prepare(
            "UPDATE users
             SET password_hash = :hash
             WHERE user_id = :user_id
               AND role = 'customer'"
        );

        $update->execute([
            'hash' => password_hash(
                $newPassword,
                PASSWORD_DEFAULT
            ),
            'user_id' => $user['user_id']
        ]);
    }

    $pdo->commit();

    // Clear CSRF token setelah digunakan
    unset($_SESSION['password_csrf']);

    // Auto-logout setelah ganti password (bukan ganti PIN)
    if ($mode !== 'pin') {
        unset($_SESSION['auth']);
        session_regenerate_id(true);
    }

    json_response([
        'success' => true,
        'message' => $mode === 'pin'
            ? 'Recovery PIN successfully updated.'
            : 'Password successfully updated.'
    ]);

} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log(
        'Password Management Error: ' . $e->getMessage()
    );

    json_error(
        'SERVER_ERROR',
        'Terjadi kesalahan pada server.',
        500
    );
}