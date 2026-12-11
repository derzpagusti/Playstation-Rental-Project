<?php
/**
 * @file extension-proof.php
 * @description Admin API - View Rental Extension Payment Proof
 *
 * Endpoint untuk admin melihat/unduh bukti pembayaran perpanjangan rental (extend).
 * Mengembalikan file gambar (JPG/PNG) langsung sebagai response binary.
 *
 * METHOD: GET
 * AUTH: Admin/Owner session
 * QUERY PARAM: extension_id (integer >= 1)
 *
 * RESPONSE SUCCESS (200):
 * - Content-Type: image/jpeg atau image/png
 * - Content-Length: file size bytes
 * - Content-Disposition: inline
 * - X-Content-Type-Options: nosniff
 * - Cache-Control: private, no-store
 * - Body: Raw image bytes
 *
 * RESPONSE ERROR (JSON):
 * - 400 INVALID_JSON
 * - 401 UNAUTHORIZED
 * - 403 FORBIDDEN (role check)
 * - 404 NOT_FOUND (extension not found, no proof, invalid path)
 * - 405 METHOD_NOT_ALLOWED
 * - 500 SERVER_ERROR
 *
 * SECURITY FEATURES:
 * 1. Path format validation: regex ^extensions/{id}/{32_hex}.(jpg|png)$
 *    Prevents path traversal & unauthorized file access
 * 2. Admin role verification against DB (session fixation protection)
 * 3. Private storage bucket (not publicly accessible)
 * 4. X-Content-Type-Options: nosniff (MIME sniffing protection)
 * 5. Cache-Control: private, no-store (no caching sensitive proofs)
 * 5. output buffering cleaned before binary output
 *
 * STORAGE:
 * - Bucket: storage_payment_bucket() (private, non-public)
 * - Path format: extensions/{extension_id}/{32_char_hex}.(jpg|png)
 *
 * @author NovaPS Team
 * @version 1.0.0
 */

declare(strict_types=1);

/**
 * BOOTSTRAP & STORAGE
 * ===================
 * Memuat:
 * - bootstrap.php: Database ($pdo), helpers (require_login, json_error)
 * - storage.php: storage_payment_bucket(), storage_download()
 * - Session start
 */
require_once __DIR__ . '/../../../../app/includes/bootstrap.php';
require_once __DIR__ . '/../../../../app/includes/storage.php';

/**
 * HTTP RESPONSE HEADERS (EARLY)
 * =============================
 * Cache-Control: private, no-store
 * Mencegah caching bukti pembayaran sensitif di browser/CDN/proxy.
 */
header('Cache-Control: private, no-store');

/**
 * VALIDASI HTTP METHOD
 * ====================
 * Hanya GET allowed untuk file retrieval.
 */
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    json_error('METHOD_NOT_ALLOWED', 'Gunakan GET', 405);
}

/**
 * AUTENTIKASI & AUTHORIZATION
 * ===========================
 * require_login(['admin', 'owner']):
 * 1. Validasi session aktif
 * 2. Cek role dalam session (admin/owner)
 * 3. Return $auth array dengan user_id & role
 */
$auth = require_login(['admin', 'owner']);

/**
 * VALIDASI QUERY PARAMETER: EXTENSION_ID
 * ======================================
 * filter_var dengan FILTER_VALIDATE_INT + min_range=1
 * - Return integer jika valid
 * - Return false jika bukan integer
 * - Return null jika parameter tidak ada
 */
$id = filter_var(
    $_GET['extension_id'] ?? null,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);

if ($id === false || $id === null) {
    json_error('VALIDATION_ERROR', 'ID tidak valid', 422);
}

/**
 * MAIN TRY-CATCH BLOCK
 * ====================
 * Semua operasi DB & storage dalam try-catch untuk error handling.
 */
try {

    /**
     * RE-VERIFY ADMIN ROLE (SESSION FIXATION PROTECTION)
     * ==================================================
     * Cross-check admin masih valid di DB (prevent session tampering).
     * Query: SELECT 1 FROM users WHERE user_id = :id AND role = :role
     */
    $admin = $pdo->prepare(
        "SELECT 1 FROM users
         WHERE user_id = :id AND role = :role"
    );

    $admin->execute([
        'id' => (int) $auth['user_id'],
        'role' => $auth['role']
    ]);

    if (!$admin->fetchColumn()) {
        json_error('FORBIDDEN', 'Akses ditolak', 403);
    }

    /**
     * FETCH PAYMENT PROOF PATH
     * ========================
     * Ambil payment_proof_url dari rental_extension.
     * Query sederhana tanpa join (hanya butuh path).
     */
    $stmt = $pdo->prepare(
        "SELECT payment_proof_url
         FROM rental_extension
         WHERE extension_id = :id"
    );

    $stmt->execute(['id' => $id]);

    /**
     * fetchColumn() return:
     * - string (path) jika ditemukan
     * - false jika row tidak ada
     * - null jika column NULL
     */
    $path = $stmt->fetchColumn();

    /**
     * VALIDASI: PROOF EXISTS
     * ======================
     * Harus string non-empty.
     */
    if (!is_string($path) || $path === '') {
        json_error('NOT_FOUND', 'Bukti tidak ditemukan', 404);
    }

    /**
     * VALIDASI PATH FORMAT (SECURITY)
     * ===============================
     * Regex pattern: ^extensions/{extension_id}/{32_hex}.(jpg|png)$
     *
     * Components:
     * - ^extensions/ : prefix folder tetap
     * - {extension_id} : ID extension (prevent cross-extension access)
     * - / : separator
     * - [a-f0-9]{32} : 32 char hex (SHA-256 truncated / random)
     * - \.(jpg|png) : ekstensi gambar valid
     * - $ : end of string
     * - D modifier: $ matches end of string only (not before newline)
     *
     * Tujuan:
     * 1. Path traversal protection (../ blocked by regex)
     * 2. Hanya file milik extension ini
     * 3. Hanya format gambar yang diizinkan
     * 4. Filename unik (32 hex) prevent guessing
     */
    $pattern = '~^extensions/' . $id .
        '/[a-f0-9]{32}\.(jpg|png)$~D';

    if (!preg_match($pattern, $path)) {
        json_error('NOT_FOUND', 'Path bukti tidak valid', 404);
    }

    /**
     * DOWNLOAD FILE FROM STORAGE
     * ==========================
     * storage_download(bucket, path) return array:
     * - 'bytes': string (raw binary)
     * - 'mime': string (image/jpeg atau image/png)
     *
     * Throw exception jika file tidak ditemukan / error.
     */
    $image = storage_download(
        storage_payment_bucket(),
        $path
    );

    /**
     * EXTRACT IMAGE DATA
     * ==================
     */
    $bytes = $image['bytes'];
    $mime = $image['mime'];

} catch (Throwable $e) {

    /**
     * ERROR HANDLING
     * ==============
     * Log error detail untuk debugging (tidak expose ke client).
     * Return generic SERVER_ERROR.
     */
    error_log('Extension Proof Error: ' . $e->getMessage());
    json_error('SERVER_ERROR', 'Gagal membaca bukti', 500);
}

/**
 * PREPARE BINARY OUTPUT
 * =====================
 * 1. session_write_close(): Release session lock ASAP
 *    (file download bisa lama, jangan block session lain)
 * 2. Clean all output buffers: ob_end_clean() loop
 *    Pastikan tidak ada whitespace/echo sebelum binary output
 */
session_write_close();

while (ob_get_level() > 0) {
    ob_end_clean();
}

/**
 * RESPONSE HEADERS FOR IMAGE
 * ==========================
 * Content-Type: mime dari storage (image/jpeg / image/png)
 * Content-Length: byte length (untuk progress bar browser)
 * Content-Disposition: inline (tampilkan di browser, bukan download)
 * X-Content-Type-Options: nosniff (security: prevent MIME sniffing)
 * Cache-Control: private, no-store (no caching sensitive proof)
 */
header('Content-Type: ' . $mime);
header('Content-Length: ' . strlen($bytes));
header('Content-Disposition: inline');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');

/**
 * OUTPUT BINARY DATA
 * ==================
 * echo raw bytes, exit immediately.
 */
echo $bytes;
exit;