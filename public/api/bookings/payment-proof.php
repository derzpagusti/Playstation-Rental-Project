<?php
/**
 * @file payment-proof.php
 * @description Customer API - Upload Payment Proof (Bukti Transfer QRIS)
 *
 * Endpoint untuk customer mengunggah bukti pembayaran (transfer QRIS)
 * untuk booking yang berstatus Pending.
 *
 * METHOD: POST (multipart/form-data)
 * AUTH: Customer session
 *
 * FORM DATA:
 * - booking_code: string (8 chars alfanumerik, uppercase)
 * - payment_proof: file (JPG/PNG, max 2MB)
 *
 * RESPONSE (200):
 * {
 *   "success": true,
 *   "data": {
 *     "booking_code": "BK20250120",
 *     "payment_method": "QRIS",
 *     "payment_status": "AwaitingVerification",
 *     "payment_proof_uploaded": true
 *   }
 * }
 *
 * BUSINESS RULES:
 *
 * 1. FILE VALIDATION:
 *    - Max 2MB
 *    - Hanya JPG atau PNG (validasi MIME type via finfo + getimagesize)
 *    - Upload via $_FILES (multipart/form-data)
 *
 * 2. BOOKING VALIDATION:
 *    - Booking code format: 8 char alfanumerik uppercase
 *    - Booking milik customer ini (customer_id match)
 *    - Payment method harus QRIS (Cash tidak perlu bukti)
 *    - Payment status harus 'Pending'
 *    - Payment_expires_at tidak null (QRIS wajib punya expiry)
 *    - Belum expired (payment_expires_at > now)
 *    - Belum ada payment_proof_url (prevent duplicate)
 *
 * 3. DATABASE:
 *    - SELECT ... FOR UPDATE OF b, p (lock booking + payment)
 *    - UPDATE payment SET payment_proof_url, status='AwaitingVerification'
 *    - WHERE payment_status='Pending' AND payment_expires_at > now() AND proof IS NULL
 *    - RowCount harus 1 (race condition protection)
 *
 * 4. STORAGE:
 *    - Supabase Storage bucket 'payment' (storage_payment_bucket())
 *    - Path: bookings/{booking_id}/payment_proof.{jpg|png}
 *    - storage_new_object_path() untuk generate unique path
 *    - Rollback: hapus file dari storage jika DB gagal
 *
 * 5. TRANSACTION FLOW:
 *    a. Validate file (size, MIME, getimagesize)
 *    b. BEGIN TRANSACTION
 *    c. Lock booking & payment rows (FOR UPDATE)
 *    d. Validate booking rules
 *    e. Validate image integrity (getimagesize match MIME)
 *    f. Upload ke Supabase Storage
 *    g. UPDATE payment (conditional WHERE)
 *    h. Check rowCount === 1
 *    i. COMMIT
 *    j. On error: rollback + cleanup storage file
 *
 * ERROR CODES:
 * - 405 METHOD_NOT_ALLOWED
 * - 401 UNAUTHORIZED
 * - 422 VALIDATION_ERROR (booking code format, no file, invalid file type)
 * - 413 FILE_TOO_LARGE (>2MB)
 * - 404 NOT_FOUND (booking not found)
 * - 409 PAYMENT_PROOF_NOT_REQUIRED (Cash payment)
 * - 409 INVALID_STATUS_TRANSITION (not Pending, expired, already uploaded)
 * - 409 INVALID_PAYMENT_DEADLINE (no expiry)
 * - 422 INVALID_IMAGE (corrupt image)
 * - 500 SERVER_ERROR (storage/upload/db error)
 *
 * @author NovaPS Team
 * @version 1.0.0
 */

require __DIR__ . '/../../../app/includes/bootstrap.php';
require_once __DIR__ . '/../../../app/includes/storage.php';

// =========================================
// CACHING & METHOD VALIDATION
// =========================================
// Hanya terima POST (multipart/form-data untuk upload file)
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('METHOD_NOT_ALLOWED', 'Gunakan method POST', 405);
}

// =========================================
// AUTHORIZATION
// =========================================
// Validasi session customer
$auth = require_login(['customer']);

$customerId = filter_var($auth['user_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

if ($customerId === false || $customerId === null) {
    json_error('UNAUTHORIZED', 'Sesi pelanggan tidak valid', 401);
}

// =========================================
// INPUT VALIDATION: BOOKING CODE
// =========================================
// Booking code dari form data (bukan JSON body)
$rawCode = $_POST['booking_code'] ?? null;

// Normalize: uppercase, trim, validasi format 8 char alfanumerik
$bookingCode = is_string($rawCode) ? strtoupper(trim($rawCode)) : '';

if (!preg_match('/^[A-Z0-9]{8}$/', $bookingCode)) {
    json_error('VALIDATION_ERROR', 'Kode booking harus berisi 8 karakter alfanumerik', 422);
}

// =========================================
// INPUT VALIDATION: FILE UPLOAD
// =========================================
$proof = $_FILES['payment_proof'] ?? null;
$uploadError = $proof['error'] ?? UPLOAD_ERR_NO_FILE;
$maxBytes = 2 * 1024 * 1024; // 2MB limit

// Cek error ukuran file (php.ini limit / form MAX_FILE_SIZE)
if (in_array($uploadError, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
    json_error('FILE_TOO_LARGE', 'Ukuran bukti pembayaran maksimal 2 MB', 413);
}

// Cek error sistem PHP (temp dir, write permission, extension)
if (in_array($uploadError, [UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE, UPLOAD_ERR_EXTENSION], true)) {
    error_log('Payment proof upload failed with PHP error: '. $uploadError);
    json_error('SERVER_ERROR', 'Bukti pembayaran gagal disimpan', 500);
}

// Ambil path temporary file dan size
$tmpPath = $proof['tmp_name'] ?? null;
$size = $proof['size'] ?? null;

// Validasi file benar-benar terupload dan valid
if ($uploadError !== UPLOAD_ERR_OK || !is_string($tmpPath) || !is_int($size)
    || $size < 1 || !is_uploaded_file($tmpPath)) {
    json_error('VALIDATION_ERROR', 'Unggah satu file bukti pembayaran yang valid', 422);
}

// Double-check ukuran (defense in depth)
if ($size > $maxBytes) {
    json_error('FILE_TOO_LARGE', 'Ukuran bukti pembayaran maksimal 2 MB', 413);
}

// Variabel untuk tracking upload & cleanup
$uploadedPath = null;
$committed = false;
$commitAttempted = false;

try {
    // =========================================
    // MIME TYPE VALIDATION (finfo)
    // =========================================
    // Deteksi MIME type aktual file (bukan pakai extension)
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmpPath);

    // Hanya izinkan JPEG dan PNG
    $extensions = ['image/jpeg'=>'jpg', 'image/png'=>'png'];

    if (!isset($extensions[$mime])) {
        json_error('VALIDATION_ERROR', 'Bukti pembayaran harus berupa JPG atau PNG', 422);
    }

    // =========================================
    // DATABASE TRANSACTION
    // =========================================
    $pdo->beginTransaction();

    // -----------------------------------------
    // LOCK BOOKING & PAYMENT ROWS (FOR UPDATE)
    // -----------------------------------------
    // Kunci baris booking dan payment untuk mencegah race condition
    // saat customer upload proof bersamaan dengan expiry/check admin
    $booking = $pdo->prepare(
        "SELECT
        b.booking_id,
        p.payment_id,
        p.payment_method,
        p.payment_status,
        p.payment_expires_at
     FROM booking b
     JOIN payment p
        ON p.booking_id = b.booking_id
     WHERE b.booking_code = :booking_code
       AND b.customer_id = :customer_id
     FOR UPDATE OF b, p"
    );

    $booking->execute([
        'booking_code' => $bookingCode,
        'customer_id' => $customerId
    ]);

    $bookingData = $booking->fetch();

    // Booking tidak ditemukan atau bukan milik customer ini
    if (!$bookingData) {
        $pdo->rollBack();

        json_error(
            'NOT_FOUND',
            'Pesanan tidak ditemukan',
            404
        );
    }

    $bookingId = (int) $bookingData['booking_id'];

    // -----------------------------------------
    // BUSINESS RULE VALIDATIONS
    // -----------------------------------------

    // 1. Hanya QRIS yang butuh bukti transfer
    if ($bookingData['payment_method'] !== 'QRIS') {
        $pdo->rollBack();
        json_error('PAYMENT_PROOF_NOT_REQUIRED', 'Metode pembayaran ini tidak memerlukan bukti transfer', 409);
    }

    // 2. Status harus Pending (belum verified/expired/rejected)
    if ($bookingData['payment_status'] !== 'Pending') {
        $pdo->rollBack();
        json_error('INVALID_STATUS_TRANSITION', 'Pembayaran tidak lagi berstatus Pending', 409);
    }

    // 3. QRIS wajib punya expiry (payment window)
    if ($bookingData['payment_expires_at'] === null) {
        $pdo->rollBack();
        json_error('INVALID_PAYMENT_DEADLINE', 'Batas waktu pembayaran QRIS tidak tersedia', 409);
    }

    // -----------------------------------------
    // IMAGE INTEGRITY VALIDATION (getimagesize)
    // -----------------------------------------
    // Validasi file benar-benar gambar valid dan MIME match
    // @ untuk suppress warning jika file corrupt
    $imageInfo = @getimagesize($tmpPath);

    if ($imageInfo === false || ($imageInfo['mime'] ?? null) !== $mime) {
        $pdo->rollBack();
        json_error('INVALID_IMAGE', 'Bukti pembayaran bukan gambar yang valid', 422);
    }

    // -----------------------------------------
    // UPLOAD TO SUPABASE STORAGE
    // -----------------------------------------
    // Generate path unik: bookings/{booking_id}/payment_proof.{ext}
    $uploadedPath = storage_new_object_path('bookings/' . $bookingId, $extensions[$mime]);

    // Upload file ke bucket payment
    storage_upload(storage_payment_bucket(), $uploadedPath, $tmpPath, $mime);

    // -----------------------------------------
    // UPDATE PAYMENT (CONDITIONAL)
    // -----------------------------------------
    // Update hanya jika masih Pending, QRIS, belum ada proof, dan belum expired
    // Ini prevent race condition dengan expiry check atau admin verification
    $update = $pdo->prepare(
        "UPDATE payment
     SET payment_proof_url = :proof_path,
         payment_status = 'AwaitingVerification'
     WHERE payment_id = :payment_id
       AND payment_method = 'QRIS'
       AND payment_status = 'Pending'
       AND payment_proof_url IS NULL
       AND payment_expires_at > clock_timestamp()"
    );

    $update->execute([
        'payment_id' => (int) $bookingData['payment_id'],
        'proof_path' => $uploadedPath
    ]);

    // Harus tepat 1 baris terupdate (race condition protection)
    if ($update->rowCount() !== 1) {
        $pdo->rollBack();

        // Cleanup: hapus file yang sudah diupload karena DB gagal
        storage_delete(storage_payment_bucket(), $uploadedPath);

        $uploadedPath = null;

        json_error('INVALID_STATUS_TRANSITION', 'Pembayaran sudah diproses atau batas waktu upload telah berakhir', 409);
    }

    $commitAttempted = true;
    $pdo->commit();
    $committed = true;

} catch (Throwable $e) {
    $rolledBack = false;

    // Rollback transaction jika masih aktif
    if ($pdo->inTransaction()) {
        $rolledBack = $pdo->rollBack();
    }

    // Cleanup storage file jika:
    // - Belum committed DAN
    // - (Belum attempt commit ATAU rollback berhasil) DAN
    // - File sudah terupload
    if (!$committed && (!$commitAttempted || $rolledBack) && $uploadedPath !== null) {
        try {
            storage_delete(storage_payment_bucket(), $uploadedPath);
        } catch (Throwable $cleanupError) {
            error_log('Payment Storage Cleanup Error: ' . $cleanupError->getMessage());
        }
    }

    error_log('Booking Payment Proof API Error: ' . $e->getMessage());
    json_error('SERVER_ERROR', 'Bukti pembayaran gagal disimpan', 500);
}

// =========================================
// SUCCESS RESPONSE
// =========================================
json_response([
    'success' => true,
    'data' => [
        'booking_code' => $bookingCode,
        'payment_method' => 'QRIS',
        'payment_status' => 'AwaitingVerification',
        'payment_proof_uploaded' => true
    ],
]);