<?php
/**
 * @file logout.php
 * @description Admin API - Admin Logout
 *
 * Endpoint untuk logout admin/owner. Menghancurkan session dan menghapus cookie.
 *
 * METHOD: POST
 * AUTH: Tidak memerlukan session valid (logout harus jalan tanpa auth)
 * CSRF PROTECTION: Sec-Fetch-Site + Origin check (defense in depth)
 *
 * RESPONSE SUCCESS (200):
 * {
 *   "success": true
 * }
 *
 * SECURITY FEATURES:
 * 1. Sec-Fetch-Site header check: hanya 'same-origin' allowed
 *    - Prevents CSRF dari third-party sites
 * 2. Origin header fallback: jika Sec-Fetch-Site empty (old browser)
 *    - Require Origin header present & valid (same origin)
 *    - Empty Origin = allowed (direct request / curl / postman)
 * 3. Complete session destruction:
 *    - $_SESSION = [] (clear data)
 *    - setcookie session_name() dengan expires di masa lalu (delete cookie)
 *    - session_destroy() (hapus file session di server)
 * 4. Cache-Control: no-store (prevent caching logout response)
 *
 * ERROR CODES:
 * - 403 FORBIDDEN (cross-origin / origin invalid)
 * - 405 METHOD_NOT_ALLOWED
 *
 * @author NovaPS Team
 * @version 1.0.0
 */

declare(strict_types=1);

/**
 * BOOTSTRAP
 * =========
 * Memuat:
 * - bootstrap.php: Session start, helpers (json_response, json_error)
 * - TIDAK memerlukan $pdo (database connection) untuk logout
 */
require __DIR__ . '/../../../app/includes/bootstrap.php';

/**
 * HTTP RESPONSE HEADERS
 * =====================
 * Cache-Control: no-store
 * Mencegah caching response logout (sensitif).
 */
header('Cache-Control: no-store');

/**
 * VALIDASI HTTP METHOD
 * ====================
 * Hanya POST allowed untuk state-changing operation (logout).
 */
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('METHOD_NOT_ALLOWED', 'Gunakan method POST', 405);
}

/**
 * CSRF PROTECTION: SEC-FETCH-SITE HEADER CHECK
 * ============================================
 * Header Sec-Fetch-Site dikirim browser modern untuk cross-origin request.
 * Values: 'same-origin', 'same-site', 'cross-site', 'none'
 *
 * LOGIKA:
 * - Jika header ada DAN bukan 'same-origin' -> 403 FORBIDDEN (cross-site request)
 * - Jika header empty ('') -> fallback ke Origin header check (old browser compat)
 * - Jika header 'same-origin' -> allowed (lanjut)
 *
 * Mencegah CSRF dari subdomain/third-party site yang tidak kirim header ini.
 */
$fetchSite = $_SERVER['HTTP_SEC_FETCH_SITE'] ?? '';

if ($fetchSite !== '' && $fetchSite !== 'same-origin') {
    json_error('FORBIDDEN', 'Permintaan lintas origin ditolak', 403);
}

/**
 * FALLBACK: ORIGIN HEADER CHECK (OLD BROWSER COMPAT)
 * ==================================================
 * Jika Sec-Fetch-Site empty (browser lama / non-browser client):
 * - Cek Origin header
 * - Jika Origin ada DAN tidak kosong -> 403 (cross-origin request tanpa Sec-Fetch-Site)
 * - Jika Origin empty/tidak ada -> allowed (direct request, curl, Postman, dll)
 *
 * Catatan: Origin header bisa dispoof oleh non-browser client,
 * tapi Sec-Fetch-Site tidak bisa dispoof dari JavaScript (forbidden header).
 * Kombinasi keduanya = defense in depth.
 */
if ($fetchSite === '') {
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';

    if ($origin !== '') {
        json_error('FORBIDDEN', 'Origin tidak dapat diverifikasi', 403);
    }
}

/**
 * DESTROY SESSION DATA
 * ====================
 * 1. Clear $_SESSION array (hapus semua data session di memori)
 */
$_SESSION = [];

/**
 * DELETE SESSION COOKIE
 * =====================
 * Hanya jika session.use_cookies = On (default).
 * setcookie dengan expires di masa lalu = hapus cookie di browser.
 *
 * Parameter cookie diambil dari session_get_cookie_params() untuk konsistensi:
 * - path: cookie path (default '/')
 * - domain: cookie domain (default current domain)
 * - secure: HTTPS only flag
 * - httponly: prevent XSS access
 * - samesite: CSRF protection (Lax default)
 */
if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();

    setcookie(
        session_name(),
        '',
        [
            'expires' => time() - 3600,           // 1 jam lalu = expired
            'path' => $params['path'] ?: '/',     // fallback ke '/'
            'domain' => $params['domain'],        // current domain
            'secure' => (bool) $params['secure'], // HTTPS only
            'httponly' => (bool) $params['httponly'], // prevent JS access
            'samesite' => $params['samesite'] ?: 'Lax' // CSRF protection
        ]
    );
}

/**
 * DESTROY SESSION ON SERVER
 * =========================
 * session_destroy() hapus file session data di server (default: /var/lib/php/sessions/).
 * Hanya jika session_status() === PHP_SESSION_ACTIVE (session sudah start).
 */
if (session_status() === PHP_SESSION_ACTIVE) {
    session_destroy();
}

/**
 * SUCCESS RESPONSE
 * ================
 */
json_response([
    'success' => true
]);