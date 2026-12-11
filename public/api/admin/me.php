<?php
/**
 * @file me.php
 * @description Admin Current User API Endpoint
 *
 * Endpoint untuk mendapatkan info user admin/owner yang sedang login.
 * Digunakan untuk: session verification, profile display, role-based UI.
 *
 * SECURITY FEATURES:
 * - require_login(['admin', 'owner']) - validasi session & role
 * - Cache-Control: private, no-store (prevent caching user data)
 * - Method restriction: GET only
 * - Minimal data exposure: hanya user_id, full_name, role
 *
 * REQUEST:
 * GET /api/admin/me.php
 * Headers: Cookie: PHPSESSID=... (session cookie)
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
 * - 405: METHOD_NOT_ALLOWED (bukan GET)
 * - 401: UNAUTHENTICATED (session invalid/expired)
 * - 403: FORBIDDEN (role bukan admin/owner)
 *
 * SESSION VERIFICATION:
 * require_login() melakukan:
 * 1. Check $_SESSION['auth'] exists
 * 2. Validate password_fingerprint match (detect password change)
 * 3. Verify role in allowed list
 * 4. Return auth data atau throw 401/403
 *
 * Catatan: Kode asli dipertahankan 100%, hanya ditambahkan dokumentasi komentar inline.
 * @author NovaPS Team
 * @version 1.0.0
 */

declare(strict_types=1);

// Load bootstrap aplikasi (konfigurasi DB, session, helper functions)
require __DIR__ . '/../../../app/includes/bootstrap.php';

// Prevent caching of user data (sensitive)
header('Cache-Control: private, no-store');

/**
 * VALIDASI HTTP METHOD
 * ====================
 * Hanya GET allowed untuk read-only endpoint.
 * POST/PUT/DELETE tidak diperlukan dan return 405.
 */
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    json_error('METHOD_NOT_ALLOWED', 'Gunakan metode GET', 405);
}

/**
 * AUTENTIKASI & AUTHORIZATION
 * ===========================
 * require_login(['admin', 'owner']) handle:
 * - Session existence check
 * - Password fingerprint verification (security: logout jika password changed)
 * - Role authorization (hanya admin/owner)
 * - Return $auth array dengan user_id, full_name, role
 *
 * Jika gagal: json_error() dipanggil internal (401/403)
 */
$auth = require_login(['admin', 'owner']);

/**
 * SUCCESS RESPONSE
 * ================
 * Return minimal user data untuk frontend.
 * Tidak expose: email, phone, password_hash, dll.
 */
json_response([
    'success' => true,
    'data' => [
        'user_id' => (int) $auth['user_id'],
        'full_name' => $auth['full_name'],
        'role' => $auth['role']
    ]
]);
