<?php
declare(strict_types=1);

/**
 * Authentication & Authorization Middleware untuk NovaPS
 *
 * Menyediakan fungsi validasi akses untuk:
 * - API endpoints (require_login): return JSON error 401/403
 * - Halaman web customer (require_customer_page): redirect ke login
 *
 * Semua fungsi mengasumsikan bootstrap.php sudah di-load (session aktif, $pdo tersedia).
 */

/**
 * Validasi autentikasi pengguna pada endpoint API
 *
 * Pengecekan berurutan:
 * 1. Session $_SESSION['auth'] ada dan berupa array
 * 2. user_id valid (integer >= 1)
 * 3. role valid (customer, admin, owner)
 * 4. Jika $roles ditentukan: role user harus termasuk dalam daftar
 *
 * Jika gagal: kirim JSON error via json_error() dan exit (tidak return).
 *
 * @param array $roles Daftar role yang diizinkan (opsional, default: semua role valid)
 * @return array Data session user yang terautentikasi ['user_id' => int, 'role' => string, ...]
 * @throws Exit via json_error() dengan status 401 (unauthorized) atau 403 (forbidden)
 */
function require_login(array $roles = []): array
{
    // 1. Mengambil data autentikasi dari sesi PHP
    $auth = $_SESSION['auth'] ?? null;

    // 2. Jika sesi tidak ada atau bukan array, kembalikan error 401 Unauthorized
    // Ini menangani kasus: belum login, session expired, atau session dihapus
    if (!is_array($auth)) {
        json_error('UNAUTHORIZED', 'Silakan login terlebih dahulu', 401);
    }

    // 3. Validasi ID Pengguna (harus berupa integer positif >= 1)
    // filter_var dengan FILTER_VALIDATE_INT dan min_range memastikan:
    // - Bukan string "1" (harus integer)
    // - Bukan 0 atau negatif
    // - Bukan float
    $userId = filter_var(
        $auth['user_id'] ?? null,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );

    // 4. Mengambil role dari sesi pengguna
    $role = $auth['role'] ?? null;

    // 5. Pastikan ID valid dan role termasuk dalam daftar role yang sah
    // Role yang sah di sistem: 'customer', 'admin', 'owner'
    if ($userId === false || $userId === null || !in_array(
            $role,
            ['customer', 'admin', 'owner'],
            true
        )
    ) {
        // Session corrupt atau dimanipulasi -> 401
        json_error('UNAUTHORIZED', 'Session tidak valid', 401);
    }

    // 6. Jika role spesifik ditentukan, pastikan pengguna memiliki salah satu role tersebut
    // Bedanya dengan check di atas: ini 403 Forbidden (authenticated tapi tidak punya izin)
    // Contoh: require_login(['admin', 'owner']) untuk endpoint admin-only
    if ($roles !== [] && !in_array($role, $roles, true)) {
        json_error('FORBIDDEN', 'Anda tidak memiliki hak akses', 403);
    }

    // Kembalikan array data pengguna yang terautentikasi
    // Bisa berisi: user_id, role, email, name, password_fingerprint, dll
    return $auth;
}

/**
 * Validasi halaman web khusus pelanggan (Customer Page)
 *
 * Berbeda dengan require_login() yang return JSON untuk API,
 * fungsi ini untuk halaman HTML (view) dan melakukan redirect HTTP.
 *
 * Pengecekan:
 * 1. Session auth ada dan berupa array
 * 2. Role harus 'customer' (bukan admin/owner)
 * 3. user_id valid (integer > 0)
 *
 * Jika gagal: redirect ke /pages/login.php dan exit.
 *
 * @return array Data session user (customer)
 * @throws Exit via header('Location: ...') redirect
 */
function require_customer_page(): array
{
    // Mengambil data sesi autentikasi
    $auth = $_SESSION['auth'] ?? null;

    // Validasi gabungan: belum login ATAU bukan customer ATAU user_id tidak valid
    // (int) cast aman karena null jadi 0, string non-numeric jadi 0
    if (!is_array($auth) || ($auth['role'] ?? null) !== 'customer' || (int) ($auth['user_id'] ?? 0) < 1) {
        // Redirect ke halaman login customer (bukan API response)
        header('Location: /pages/login.php');
        exit;
    }

    // Kembalikan data sesi pengguna
    return $auth;
}