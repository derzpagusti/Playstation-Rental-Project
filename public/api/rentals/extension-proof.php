<?php
/**
 * @file extension-proof.php
 * @description Customer API - Download Extension Payment Proof (Download Bukti Pembayaran Perpanjangan)
 *
 * Endpoint untuk customer mendownload/melihat bukti pembayaran perpanjangan
 * yang sudah diupload (status AwaitingVerification/Approved/Rejected).
 *
 * METHOD: GET
 * AUTH: Customer session (require_login)
 *
 * QUERY PARAMS:
 * - extension_id: integer (wajib) - ID pengajuan perpanjangan
 *
 * RESPONSE (200):
 * - Binary image data (JPG/PNG)
 * - Headers: Content-Type, Content-Length, Content-Disposition: inline
 *
 * RESPONSE (ERROR):
 * - JSON error response
 *
 * BUSINESS LOGIC:
 *
 * 1. AUTHENTICATION:
 *    - require_login(['customer']) -> validasi session customer
 *
 * 2. INPUT VALIDATION:
 *    - extension_id: integer > 0 (wajib)
 *
 * 3. OWNERSHIP VALIDATION:
 *    - SELECT payment_proof_url FROM rental_extension
 *    - JOIN rental -> booking -> customer_id
 *    - WHERE extension_id = :id AND customer_id = :customer_id
 *    - Pastikan pengajuan milik customer yang login
 *
 * 4. PATH VALIDATION:
 *    - Validasi format path sesuai pattern: extensions/{id}/{hash}.(jpg|png)
 *      - Regex: ^extensions/{id}/[a-f0-9]{32}\.(jpg|png)$
 *    - Mencegah path traversal / akses file tidak sah
 *
 * 5. DOWNLOAD FROM SUPABASE STORAGE:
 *    - bucket: payment (storage_payment_bucket())
 *    - storage_download() -> return ['bytes', 'mime']
 *
 * 6. RESPONSE HEADERS:
 *    - session_write_close() -> lepaskan session lock
 *    - ob_end_clean() -> bersihkan output buffer
 *    - Content-Type: image/jpeg atau image/png
 *    - Content-Length: byte length
 *    - Content-Disposition: inline (tampilkan di browser, bukan download)
 *    - X-Content-Type-Options: nosniff (security)
 *    - Cache-Control: private, no-store
 *
 * ERROR CODES:
 * - 405 METHOD_NOT_ALLOWED
 * - 401 UNAUTHORIZED
 * - 422 VALIDATION_ERROR (invalid extension_id)
 * - 404 NOT_FOUND (proof not found / invalid path)
 * - 500 SERVER_ERROR (storage error)
 *
 * CACHING:
 * - header('Cache-Control: private, no-store')
 * - Binary image tidak di-cache browser
 *
 * @author NovaPS Team
 * @version 1.0.0
 */

declare(strict_types=1);

require_once __DIR__ . '/../../../app/includes/bootstrap.php';
require_once __DIR__ . '/../../../app/includes/storage.php';

// =========================================
// CACHING HEADER
// =========================================
// Private, no-store: file bukti pembayaran sensitif, jangan cache
header('Cache-Control: private, no-store');

// =========================================
// METHOD VALIDATION
// =========================================
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    json_error('METHOD_NOT_ALLOWED', 'Gunakan method GET', 405);
}

// =========================================
// AUTHENTICATION
// =========================================
$auth = require_login(['customer']);
$customerId = (int) ($auth['user_id'] ?? 0);

if ($customerId < 1) {
    json_error('UNAUTHORIZED', 'Sesi tidak valid', 401);
}

// =========================================
// INPUT VALIDATION
// =========================================
$rawId = $_GET['extension_id'] ?? null;

$id = is_string($rawId)
    ? filter_var(
        $rawId,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    )
    : false;

if ($id === false) {
    json_error('VALIDATION_ERROR', 'ID tidak valid', 422);
}

try {
    // -----------------------------------------
    // OWNERSHIP VALIDATION
    // -----------------------------------------
    // Pastikan pengajuan milik customer yang sedang login.
    // JOIN rental -> booking untuk mendapatkan customer_id
    $stmt = $pdo->prepare(
        "SELECT e.payment_proof_url
         FROM rental_extension e
         JOIN rental r
           ON r.rental_id = e.rental_id
         JOIN booking b
           ON b.booking_id = r.booking_id
         WHERE e.extension_id = :extension_id
           AND b.customer_id = :customer_id"
    );

    $stmt->execute([
        'extension_id' => $id,
        'customer_id' => $customerId
    ]);

    $path = $stmt->fetchColumn();

    // Bukti tidak ditemukan
    if (!is_string($path) || $path === '') {
        json_error(
            'NOT_FOUND',
            'Bukti pembayaran tidak ditemukan',
            404
        );
    }

    // -----------------------------------------
    // PATH VALIDATION (SECURITY)
    // -----------------------------------------
    // Cocokkan lokasi dengan format yang digunakan
    // oleh extension-payment-proof.php.
    // Pattern: extensions/{extension_id}/{32-char-hash}.(jpg|png)
    // Mencegah path traversal dan akses file tidak sah.
    $pattern = '~^extensions/' . $id .
        '/[a-f0-9]{32}\.(jpg|png)$~D';

    if (!preg_match($pattern, $path)) {
        json_error('NOT_FOUND', 'Lokasi bukti pembayaran tidak valid', 404);
    }

    // -----------------------------------------
    // DOWNLOAD FROM SUPABASE STORAGE
    // -----------------------------------------
    $image = storage_download(
        storage_payment_bucket(),
        $path
    );

    $bytes = $image['bytes'];
    $mime = $image['mime'];

} catch (Throwable $e) {
    error_log(
        'Customer Extension Proof Error: ' .
        $e->getMessage()
    );
    json_error('SERVER_ERROR', 'Gagal membaca bukti pembayaran', 500);
}

// =========================================
// PREPARE BINARY RESPONSE
// =========================================
// Lepaskan session agar request lain tidak tertahan (session lock).
session_write_close();

// Pastikan response hanya berisi bytes gambar (bersihkan output buffer).
while (ob_get_level() > 0) {
    ob_end_clean();
}

// Set headers untuk binary image response
header('Content-Type: ' . $mime);
header('Content-Length: ' . strlen($bytes));
header('Content-Disposition: inline');  // Tampilkan di browser, bukan force download
header('X-Content-Type-Options: nosniff');  // Security: prevent MIME sniffing
header('Cache-Control: private, no-store');  // Jangan cache file sensitif

// Output binary image data
echo $bytes;
exit;