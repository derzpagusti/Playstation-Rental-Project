<?php
/**
 * @file payment-proof.php
 * @description Admin Payment Proof Retrieval API Endpoint
 *
 * Endpoint untuk admin mengambil/mengunduh bukti pembayaran (payment proof) customer.
 * Mengambil file gambar dari Supabase Storage dan men-stream-nya sebagai binary response.
 *
 * FLOW:
 * 1. Validasi booking_id dari query parameter
 * 2. Query database: JOIN booking + payment untuk ambil payment_proof_url
 * 3. Validasi path: pattern bookings/{booking_id}/{hash}.(jpg|png) untuk security
 * 4. Download dari Supabase Storage via storage_download()
 * 5. Session write close (untuk menghindari blocking session)
 * 6. Clear output buffers
 * 7. Set headers: Content-Type, Content-Length, Content-Disposition, X-Content-Type-Options, Cache-Control
 * 8. Echo binary contents & exit
 *
 * SECURITY FEATURES:
 * - require_login(['admin', 'owner'])
 * - Path validation: regex pattern matching bookings/{id}/{32-char-hex}.(jpg|png)
 *   Mencegah path traversal / akses file arbitrary
 * - GET only (no mutation)
 * - X-Content-Type-Options: nosniff (prevent MIME sniffing)
 * - Cache-Control: private, no-store
 * - Content-Disposition: inline (display in browser, not force download)
 *
 * REQUEST:
 * GET /api/admin/bookings/payment-proof.php?booking_id=123
 *
 * SUCCESS RESPONSE (200):
 * Binary image data dengan headers:
 * - Content-Type: image/jpeg atau image/png
 * - Content-Length: bytes
 * - Content-Disposition: inline; filename="payment-proof-{id}.{ext}"
 *
 * ERROR RESPONSES:
 * - 405: METHOD_NOT_ALLOWED
 * - 422: VALIDATION_ERROR (booking_id invalid)
 * - 404: NOT_FOUND (booking tidak ditemukan / proof tidak ada / path invalid)
 * - 500: SERVER_ERROR
 *
 * STORAGE:
 * File disimpan di Supabase Storage bucket 'payment-proofs' (via storage_payment_bucket())
 * Path format: bookings/{booking_id}/{md5_hash}.{ext}
 *
 * @author NovaPS Team
 * @version 1.0.0
 */

declare(strict_types=1);

/**
 * LOAD BOOTSTRAP & STORAGE
 * ========================
 * Memuat:
 * - koneksi database ($pdo)
 * - helper functions (json_response, json_error, require_login, dll)
 * - storage functions (storage_download, storage_payment_bucket)
 * - inisialisasi session
 */
require __DIR__ . '/../../../../app/includes/bootstrap.php';
require_once __DIR__ . '/../../../../app/includes/storage.php';

/**
 * CACHE CONTROL
 * =============
 * private, no-store: prevent caching sensitive payment proof images.
 */
header('Cache-Control: private, no-store');

/**
 * VALIDASI HTTP METHOD
 * ====================
 * Hanya GET allowed untuk retrieval operation.
 */
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    json_error('METHOD_NOT_ALLOWED', 'Gunakan metode GET', 405);
}

/**
 * AUTENTIKASI & AUTHORIZATION
 * ===========================
 * require_login(['admin', 'owner']) validasi session & role.
 */
require_login(['admin', 'owner']);

/**
 * VALIDASI BOOKING_ID DARI QUERY PARAMETER
 * ========================================
 * - Ambil dari $_GET['booking_id']
 * - filter_var dengan FILTER_VALIDATE_INT + min_range=1
 * - Return 422 jika invalid/non-numeric
 */
$rawBookingId = $_GET['booking_id'] ?? null;

$bookingId = is_string($rawBookingId)
    ? filter_var($rawBookingId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
    : false;

if ($bookingId === false) {
    json_error('VALIDATION_ERROR', 'booking_id harus berupa bilangan bulat minimal 1', 422);
}

try {
    /**
     * QUERY DATABASE: AMBIL PAYMENT PROOF URL
     * =======================================
     * LEFT JOIN booking + payment untuk handle case payment belum ada.
     * Select: booking_id, payment_proof_url
     * WHERE booking_id = :booking_id
     */
    $stmt = $pdo->prepare(
        "SELECT b.booking_id, p.payment_proof_url
         FROM booking b
         LEFT JOIN payment p
             ON p.booking_id = b.booking_id
         WHERE b.booking_id = :booking_id"
    );

    $stmt->execute(['booking_id' => $bookingId]);
    $booking = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$booking) {
        json_error('NOT_FOUND', 'Booking tidak ditemukan', 404);
    }

    $relativePath = $booking['payment_proof_url'];


    /**
     * VALIDASI PROOF EXISTENCE
     * ========================
     * Jika payment_proof_url NULL/empty -> 404.
     */
    if (empty($relativePath)) {
        json_error('NOT_FOUND', 'Bukti pembayaran belum tersedia', 404);
    }

    /**
     * VALIDASI PATH SECURITY
     * ======================
     * Pattern: bookings/{booking_id}/{32-char-hex}.(jpg|png)
     * - Mencegah path traversal attack
     * - Memastikan file milik booking ini (booking_id match)
     * - Hanya allow jpg/png
     * - 32 char hex = MD5 hash (filename uniqueness)
     */
    $expectedPattern =
        '~^bookings/' . $bookingId .
        '/[a-f0-9]{32}\.(jpg|png)$~D';

    if (!preg_match($expectedPattern, $relativePath)) {
        json_error('NOT_FOUND', 'Lokasi bukti pembayaran tidak valid', 404);
    }

    /**
     * DOWNLOAD DARI SUPABASE STORAGE
     * ==============================
     * storage_download(bucket, path) -> returns ['bytes' => string, 'mime' => string]
     * bucket: storage_payment_bucket() -> 'payment-proofs'
     */
    $image = storage_download(
        storage_payment_bucket(),
        $relativePath
    );

    $contents = $image['bytes'];
    $mime = $image['mime'];

    /**
     * DETERMINE EXTENSION DARI MIME TYPE
     * ==================================
     */
    $extension = $mime === 'image/png'
        ? 'png'
        : 'jpg';

} catch (Throwable $e) {
    error_log('Admin Payment Proof API Error: ' . $e->getMessage());

    json_error('SERVER_ERROR', 'Gagal membaca bukti pembayaran', 500
    );
}

/**
 * SESSION WRITE CLOSE
 * ===================
 * Lepaskan session lock sebelum mengirim binary response.
 * Mencegah blocking request lain dari user yang sama.
 */
session_write_close();

/**
 * BERSIHKAN OUTPUT BUFFER
 * =======================
 * Clear semua output buffer untuk memastikan respons biner bersih
 * tanpa whitespace/HTML tambahan.
 */
while (ob_get_level() > 0) {
    ob_end_clean();
}

/**
 * SET RESPONSE HEADERS UNTUK BINARY IMAGE
 * =======================================
 * - Content-Type: image/jpeg atau image/png
 * - Content-Length: ukuran file dalam bytes
 * - Content-Disposition: inline (tampilkan di browser) dengan filename descriptive
 * - X-Content-Type-Options: nosniff (security: prevent MIME type sniffing)
 * - Cache-Control: private, no-store (jangan cache bukti pembayaran)
 */
header('Content-Type: ' . $mime);
header('Content-Length: ' . strlen($contents));
header('Content-Disposition: inline; filename="payment-proof-' .$bookingId . '.' . $extension . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');

/**
 * OUTPUT BINARY CONTENTS & EXIT
 * =============================
 */
echo $contents;
exit;