<?php
/**
 * @file logout.php
 * @description Customer Auth API - Logout (Destroy Session)
 *
 * Endpoint untuk customer logout: hapus session data, cookie, dan
 * destroy session di server.
 *
 * METHOD: POST
 * AUTH: Existing session (customer)
 * CSRF PROTECTION: Sec-Fetch-Site / Origin validation
 *
 * RESPONSE (200):
 * {
 *   "success": true,
 *   "message": "Logout berhasil"
 * }
 *
 * LOGOUT FLOW:
 * 1. CSRF check: Sec-Fetch-Site must be 'same-origin' or empty
 *    - Empty Sec-Fetch-Site: check Origin header not empty
 * 2. Clear $_SESSION array
 * 3. Delete session cookie (set expiry to past)
 * 4. session_destroy() on server
 * 5. Return success
 *
 * CSRF PROTECTION DETAILS:
 * - Modern browsers send Sec-Fetch-Site header
 * - 'same-origin' = same site request (allowed)
 * - 'cross-site' / 'none' = blocked
 * - Empty header (old browsers): check Origin header
 * - Origin must be empty or same-origin (handled by browser)
 *
 * SESSION COOKIE DELETION:
 * - Use session_get_cookie_params() for correct params
 * - Set expiry to time() - 3600 (1 hour ago)
 * - Preserve path, domain, secure, httponly, samesite
 *
 * ERROR CODES:
 * - 403 FORBIDDEN (CSRF check failed)
 * - 405 METHOD_NOT_ALLOWED
 * - 200 SUCCESS (always succeeds even if no active session)
 *
 * @author NovaPS Team
 * @version 1.0.0
 */

require __DIR__ . '/../../../app/includes/bootstrap.php';

// =========================================
// CACHING & METHOD VALIDATION
// =========================================
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('METHOD_NOT_ALLOWED', 'Gunakan method POST', 405);
}

// =========================================
// CSRF PROTECTION: FETCH METADATA / ORIGIN CHECK
// =========================================
// memastikan tidak diproses sebagai request cross-site
$fetchSite = $_SERVER['HTTP_SEC_FETCH_SITE'] ?? '';

if ($fetchSite !== '' && $fetchSite !== 'same-origin') {
    json_error('FORBIDDEN', 'Permintaan lintas origin ditolak', 403);
}

// Fallback untuk browser lama yang tidak kirim Sec-Fetch-Site
if ($fetchSite === '') {
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';

    if ($origin !== '') {
        json_error('FORBIDDEN', 'Origin tidak dapat diverifikasi', 403);
    }
}

// =========================================
// DESTROY SESSION
// =========================================

// 1. Hapus data autentikasi dari session aktif
$_SESSION = [];

// 2. Hapus cookie PHP session
if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();

    setcookie(
        session_name(),
        '',
        [
            'expires' => time() - 3600,           // Expire 1 jam lalu
            'path' => $params['path'] ?: '/',     // Path cookie
            'domain' => $params['domain'],        // Domain cookie
            'secure' => (bool) $params['secure'], // Secure flag
            'httponly' => (bool) $params['httponly'], // HttpOnly flag
            'samesite' => $params['samesite'] ?: 'Lax' // SameSite policy
        ]
    );
}

// 3. Hapus session pada server
if (session_status() === PHP_SESSION_ACTIVE) {
    session_destroy();
}

// =========================================
// SUCCESS RESPONSE
// =========================================
json_response([
    'success' => true,
    'message' => 'Logout berhasil'
]);