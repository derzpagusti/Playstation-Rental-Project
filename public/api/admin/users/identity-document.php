<?php
/**
 * @file identity-document.php
 * @description Admin API - Download Customer Identity Document (Image)
 *
 * Endpoint untuk admin mengunduh/melihat gambar dokumen identitas
 * customer (KTP/SIM) untuk verifikasi visual.
 *
 * METHOD: GET
 * AUTH: Admin/Owner session
 * QUERY PARAM: user_id (integer)
 *
 * RESPONSE (200): Binary image (JPG/PNG)
 * HEADERS:
 * - Content-Type: image/jpeg | image/png
 * - Content-Length: bytes
 * - Content-Disposition: inline
 * - X-Content-Type-Options: nosniff
 * - Cache-Control: private, no-store
 * - Content-Security-Policy: default-src 'none'; sandbox
 * - Referrer-Policy: no-referrer
 * - X-Identity-Version: SHA256 hash (untuk optimistic lock di identity-decision.php)
 *
 * PATH VALIDATION:
 * - Expected: customers/{user_id}/{32_hex}.(jpg|png)
 * - Mencegah path traversal / unauthorized access
 *
 * SECURITY:
 * - Private storage bucket (storage_identity_bucket)
 * - No caching (no-store)
 * - CSP sandbox prevents script execution
 * - nosniff prevents MIME sniffing
 * - Referrer-Policy: no-referrer
 *
 * VERSION TOKEN (X-Identity-Version):
 * - SHA256 hash dari: [path, identity_doc_type, full_name]
 * - Admin frontend kirim version ini di identity-decision.php
 * - Mencegah approve/reject pada dokumen yang sudah berubah
 *
 * ERROR CODES:
 * - 401 UNAUTHORIZED
 * - 403 FORBIDDEN (role)
 * - 405 METHOD_NOT_ALLOWED
 * - 422 VALIDATION_ERROR (user_id)
 * - 404 NOT_FOUND (user not found / no document / invalid path)
 * - 500 SERVER_ERROR (storage error)
 *
 * @author NovaPS Team
 * @version 1.0.0
 */

declare(strict_types=1);

/**
 * BOOTSTRAP & STORAGE
 * ===================
 * Memuat:
 * - bootstrap.php: Database ($pdo), helpers (require_login, json_error, json_response)
 * - storage.php: storage_identity_bucket(), storage_download() functions
 */
require_once __DIR__ . '/../../../../app/includes/bootstrap.php';
require_once __DIR__ . '/../../../../app/includes/storage.php';

/**
 * HTTP RESPONSE HEADERS (EARLY)
 * =============================
 * Cache-Control: private, no-store
 * Mencegah caching dokumen identitas sensitif di browser/proxy.
 */
header('Cache-Control: private, no-store');

/**
 * VALIDASI HTTP METHOD
 * ====================
 * Hanya GET allowed untuk read operation (download image).
 */
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    json_error(
        'METHOD_NOT_ALLOWED',
        'Gunakan method GET',
        405
    );
}

/**
 * AUTENTIKASI & AUTHORIZATION
 * ===========================
 * require_login(['admin', 'owner']):
 * 1. Validasi session aktif
 * 2. Cek role user dalam session (admin/owner)
 * 3. Cross-check role dengan database (prevent session tampering)
 * 4. Auto-send 401/403 jika gagal
 *
 * Catatan: Endpoint GET tidak butuh CSRF token (read-only).
 */
require_login(['admin', 'owner']);

/**
 * VALIDASI USER_ID QUERY PARAMETER
 * ================================
 * - Harus integer positif (>= 1)
 * - filter_var dengan FILTER_VALIDATE_INT + min_range
 * - Dari $_GET (query string)
 */
$userId = filter_var(
    $_GET['user_id'] ?? null,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);

if ($userId === false || $userId === null) {
    json_error(
        'VALIDATION_ERROR',
        'User ID tidak valid',
        422
    );
}

/**
 * MAIN TRY-CATCH BLOCK
 * ====================
 * Handle database query, storage download, dan error handling.
 */
try {
    /* =========================================
       1. FETCH DOCUMENT METADATA FROM DATABASE
       ========================================= */
    /**
     * QUERY USER DOCUMENT INFO
     * ========================
     * Select fields yang dibutuhkan:
     * - identity_doc_url: path file di storage
     * - identity_doc_type: 'KTP' atau 'SIM'
     * - full_name: nama customer (untuk version token)
     *
     * WHERE: user_id = :id AND role = 'customer'
     * - Pastikan user exists DAN role customer
     */
    $stmt = $pdo->prepare(
        "SELECT identity_doc_url,
                identity_doc_type,
                full_name
         FROM users
         WHERE user_id = :id
           AND role = 'customer'"
    );

    $stmt->execute(['id' => $userId]);

    $customer = $stmt->fetch(PDO::FETCH_ASSOC);

    /**
     * VALIDASI CUSTOMER EXISTS
     * ========================
     * Jika tidak ketemu -> 404 NOT_FOUND
     */
    if (!$customer) {
        json_error(
            'NOT_FOUND',
            'Customer tidak ditemukan',
            404
        );
    }

    /* =========================================
       2. VALIDATE DOCUMENT PATH FORMAT
       ========================================= */
    /**
     * AMBIL PATH DARI DATABASE
     * ========================
     * Cast ke string untuk safety (handle NULL).
     */
    $path = (string) ($customer['identity_doc_url'] ?? '');

    /**
     * VALIDASI FORMAT PATH (SECURITY)
     * ===============================
     * Expected format: customers/{user_id}/{32_hex}.(jpg|png)
     * - customers/ = folder prefix di bucket
     * - {user_id} = numeric ID (harus match query param)
     * - {32_hex} = 32 karakter hexadecimal (hash unik filename)
     * - .jpg|.png = ekstensi gambar yang diizinkan
     *
     * Tujuan:
     * 1. Mencegah path traversal (../../etc/passwd)
     * 2. Mencegah akses file user lain
     * 3. Memastikan hanya file gambar valid
     *
     * Regex: ^~customers/{user_id}/[a-f0-9]{32}\.(jpg|png)$~D
     * - ~ delimiter
     * - D modifier: $ hanya match end-of-string
     */
    $expectedPath = '~^customers/' . $userId
        . '/[a-f0-9]{32}\.(jpg|png)$~D';

    if (!preg_match($expectedPath, $path)) {
        json_error(
            'NOT_FOUND',
            'Dokumen identitas tidak tersedia',
            404
        );
    }

    /* =========================================
       3. DOWNLOAD FROM PRIVATE STORAGE
       ========================================= */
    /**
     * STORAGE DOWNLOAD
     * ================
     * storage_identity_bucket(): return bucket name untuk identity documents
     *   - Private bucket (tidak public accessible)
     *   - Hanya accessible via signed URL atau server-side download
     *
     * storage_download($bucket, $path): return array:
     *   - 'bytes': binary content (string)
     *   - 'mime': MIME type (image/jpeg atau image/png)
     *
     * Throw exception jika file tidak ditemukan / error storage.
     */
    $file = storage_download(
        storage_identity_bucket(),
        $path
    );

    /* =========================================
       4. GENERATE VERSION TOKEN (OPTIMISTIC LOCK)
       ========================================= */
    /**
     * HITUNG DOCUMENT VERSION
     * =======================
     * SHA256 hash dari array JSON: [path, identity_doc_type, full_name]
     *
     * Field-field ini dipilih karena:
     * - path: berubah jika customer re-upload dokumen
     * - identity_doc_type: berubah jika ganti KTP<->SIM
     * - full_name: berubah jika customer update nama
     *
     * Version ini dikirim via header X-Identity-Version.
     * Admin frontend harus kirim version ini di identity-decision.php
     * untuk memastikan dokumen belum berubah sejak di-load.
     *
     * JSON_THROW_ON_ERROR: throw exception jika encode gagal.
     */
    $version = hash('sha256', json_encode([
        $path,
        $customer['identity_doc_type'],
        $customer['full_name']
    ], JSON_THROW_ON_ERROR));

} catch (Throwable $e) {

    /**
     * ERROR HANDLING (DATABASE/STORAGE)
     * =================================
     * Log error detail untuk debugging.
     * Return generic 500 SERVER_ERROR (jangan leak detail internal).
     */
    error_log(
        'Admin Identity Document Error: ' .
        $e->getMessage()
    );

    json_error(
        'SERVER_ERROR',
        'Gagal mengambil dokumen identitas',
        500
    );
}

/* =========================================
   5. OUTPUT BINARY IMAGE RESPONSE
   ========================================= */

/**
 * RELEASE SESSION LOCK EARLY
 * ==========================
 * session_write_close():
 * - Tutup session file lock
 * - Allow concurrent requests dari user yang sama
 * - Penting karena output binary bisa lama (large image)
 */
session_write_close();

/**
 * CLEAR OUTPUT BUFFERS
 * ====================
 * Pastikan tidak ada output buffer yang mengganggu binary output.
 * ob_get_level() > 0 cek nested buffers.
 * ob_end_clean() discard buffer content.
 */
while (ob_get_level() > 0) {
    ob_end_clean();
}

/**
 * SECURITY HEADERS UNTUK IMAGE RESPONSE
 * =====================================
 * Content-Type: MIME type dari storage (image/jpeg|image/png)
 * Content-Length: byte length untuk progress bar & connection management
 * Content-Disposition: inline (tampilkan di browser, bukan download)
 * X-Content-Type-Options: nosniff (prevent MIME sniffing attack)
 * Cache-Control: private, no-store (no caching dokumen sensitif)
 * Content-Security-Policy: default-src 'none'; sandbox
 *   - default-src 'none': block semua resource loading
 *   - sandbox: treat sebagai unique origin, no scripts/forms
 * Referrer-Policy: no-referrer (tidak kirim referrer header)
 * X-Identity-Version: version token untuk optimistic locking
 */
header('Content-Type: ' . $file['mime']);
header('Content-Length: ' . strlen($file['bytes']));
header('Content-Disposition: inline');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
header("Content-Security-Policy: default-src 'none'; sandbox");
header('Referrer-Policy: no-referrer');
header('X-Identity-Version: ' . $version);

/**
 * OUTPUT BINARY DATA
 * ==================
 * Echo raw bytes ke stdout.
 * exit: hentikan script execution (tidak ada trailing whitespace/newline).
 */
echo $file['bytes'];
exit;