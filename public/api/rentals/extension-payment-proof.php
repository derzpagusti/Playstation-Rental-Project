<?php
/**
 * @file extension-payment-proof.php
 * @description Customer API - Upload Extension Payment Proof (Upload Bukti Pembayaran Perpanjangan)
 *
 * Endpoint untuk customer mengunggah bukti pembayaran untuk pengajuan
 * perpanjangan rental (extend) yang statusnya 'PendingPayment'.
 * Batas waktu upload: 5 menit dari created_at pengajuan.
 *
 * METHOD: POST (multipart/form-data)
 * AUTH: Customer session (require_login)
 * CSRF PROTECTION: Check Sec-Fetch-Site header (same-origin only)
 *
 * FORM DATA:
 * - extension_id: integer > 0 (wajib)
 * - payment_proof: file (JPG/PNG, max 2MB)
 *
 * RESPONSE (200):
 * {
 *   "success": true,
 *   "data": {
 *     "extension_id": 45,
 *     "extension_status": "AwaitingVerification",
 *     "payment_proof_uploaded": true
 *   }
 * }
 *
 * BUSINESS LOGIC:
 *
 * 1. AUTHENTICATION:
 *    - require_login(['customer']) -> validasi session customer
 *    - $customerId dari auth['user_id']
 *
 * 2. CSRF PROTECTION (Sec-Fetch-Site):
 *    - Cek header Sec-Fetch-Site dari browser
 *    - Hanya izinkan 'same-origin' (form dari domain sendiri)
 *    - Tolak cross-origin request (403 FORBIDDEN)
 *    - Header ini dikirim otomatis oleh browser modern
 *
 * 3. INPUT VALIDATION:
 *    - extension_id: integer > 0 (wajib)
 *    - file: $_FILES['payment_proof']
 *      - Max 2MB
 *      - MIME type: image/jpeg atau image/png (via finfo)
 *      - getimagesize() validasi integrity gambar
 *
 * 4. OWNERSHIP & STATUS VALIDATION (FOR UPDATE):
 *    - Lock rental_extension row (FOR UPDATE OF e)
 *    - JOIN v_rental -> booking -> customer_id (verify ownership)
 *    - JOIN payment untuk original_payment_status
 *    - Validasi:
 *      - extension.status = 'PendingPayment'
 *      - rental_status = 'Rented'
 *      - fulfillment_status = 'Complete'
 *      - original_payment_status = 'Paid'
 *      - end_time > now() (rental masih aktif, belum overdue)
 *      - payment_proof_url IS NULL (belum upload)
 *      - Deadline check: created_at + 5 min > now()
 *
 * 5. DEADLINE HANDLING:
 *    - deadline = created_at + 5 minutes
 *    - Jika deadline passed:
 *      - UPDATE rental_extension SET status='Expired'
 *      - WHERE extension_id = :id AND status='PendingPayment'
 *      - COMMIT lalu return 409 PAYMENT_EXPIRED
 *
 * 6. FILE UPLOAD TO SUPABASE STORAGE:
 *    - Bucket: payment (storage_payment_bucket())
 *    - Path: extensions/{extension_id}/{32-char-hash}.{jpg|png}
 *    - storage_new_object_path() generate unique path
 *    - storage_upload(bucket, path, tmp_name, mime)
 *
 * 7. DATABASE UPDATE (CONDITIONAL):
 *    - UPDATE rental_extension
 *    - SET payment_proof_url = :proof, status = 'AwaitingVerification'
 *    - WHERE extension_id = :id
 *      AND status = 'PendingPayment'
 *      AND payment_proof_url IS NULL
 *      AND created_at + INTERVAL '5 minutes' > clock_timestamp()
 *    - clock_timestamp() = waktu aktual saat statement execute (real-time)
 *    - RowCount harus 1 (race condition protection)
 *
 * 8. TRANSACTION & CLEANUP:
 *    - BEGIN TRANSACTION
 *    - Upload file -> UPDATE DB
 *    - COMMIT jika sukses
 *    - ROLLBACK + storage_delete() jika gagal
 *    - Track: $uploadedPath, $committed, $commitAttempted
 *
 * ERROR CODES:
 * - 405 METHOD_NOT_ALLOWED
 * - 403 FORBIDDEN (cross-origin request)
 * - 401 UNAUTHORIZED
 * - 422 VALIDATION_ERROR (invalid extension_id, invalid file, invalid image)
 * - 413 FILE_TOO_LARGE (>2MB)
 * - 422 INVALID_FILE_TYPE (not JPG/PNG)
 * - 422 INVALID_IMAGE (corrupt image)
 * - 404 NOT_FOUND (extension not found / not owned)
 * - 409 INVALID_STATUS_TRANSITION (not PendingPayment)
 * - 409 PAYMENT_EXPIRED (deadline passed)
 * - 409 RENTAL_NOT_ACTIVE (rental tidak memenuhi syarat extend)
 * - 409 PROOF_ALREADY_UPLOADED (sudah upload bukti)
 * - 409 PAYMENT_EXPIRED (race condition: deadline passed during upload)
 * - 500 SERVER_ERROR (storage/db error)
 *
 * CACHING:
 * - header('Cache-Control: private, no-store')
 * - Transaksional, tidak di-cache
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
// Private, no-store: transaksional upload bukti, jangan cache
header('Cache-Control: private, no-store');

// =========================================
// METHOD VALIDATION
// =========================================
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('METHOD_NOT_ALLOWED', 'Gunakan metode POST', 405);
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
// CSRF PROTECTION (Sec-Fetch-Site)
// =========================================
// Tolak request lintas origin dari browser.
// Sec-Fetch-Site header dikirim otomatis oleh browser modern.
// 'same-origin' = form dari domain sendiri (diizinkan)
// 'cross-site' / 'same-site' / 'none' = ditolak
$fetchSite = $_SERVER['HTTP_SEC_FETCH_SITE'] ?? '';

if ($fetchSite !== '' && $fetchSite !== 'same-origin') {
    json_error('FORBIDDEN', 'Origin tidak diizinkan', 403);
}

// =========================================
// INPUT VALIDATION: EXTENSION ID
// =========================================
$rawId = $_POST['extension_id'] ?? null;

$extensionId = is_string($rawId)
    ? filter_var(
        $rawId,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    )
    : false;

if ($extensionId === false) {
    json_error('VALIDATION_ERROR', 'extension_id tidak valid', 422);
}

// =========================================
// FILE VALIDATION
// =========================================
// Validasi file upload $_FILES['payment_proof']
$file = $_FILES['payment_proof'] ?? null;
$error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
$maxBytes = 2 * 1024 * 1024; // 2MB limit

// Cek error ukuran file (php.ini limit / form MAX_FILE_SIZE)
if (in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
    json_error('FILE_TOO_LARGE', 'Ukuran maksimal 2 MB', 413);
}

// Cek error sistem PHP (temp dir, write permission, extension)
if (in_array(
    $error,
    [
        UPLOAD_ERR_NO_TMP_DIR,
        UPLOAD_ERR_CANT_WRITE,
        UPLOAD_ERR_EXTENSION
    ],
    true
)) {
    error_log('Extension upload error: ' . $error);
    json_error('SERVER_ERROR', 'Upload gagal', 500);
}

$tmpPath = $file['tmp_name'] ?? null;
$size = $file['size'] ?? null;

// Validasi file benar-benar terupload dan valid
if (
    $error !== UPLOAD_ERR_OK ||
    !is_string($tmpPath) ||
    !is_int($size) ||
    $size < 1 ||
    !is_uploaded_file($tmpPath)
) {
    json_error('VALIDATION_ERROR', 'Pilih satu bukti pembayaran yang valid', 422);
}

// Double-check ukuran (defense in depth)
if ($size > $maxBytes) {
    json_error('FILE_TOO_LARGE', 'Ukuran maksimal 2 MB', 413);
}

// =========================================
// MIME TYPE VALIDATION (finfo)
// =========================================
// Deteksi MIME type aktual file (bukan pakai extension)
$mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmpPath);

// Hanya izinkan JPEG dan PNG
$allowedMime = [
    'image/jpeg' => 'jpg',
    'image/png' => 'png'
];

if (!isset($allowedMime[$mime])) {
    json_error('INVALID_FILE_TYPE', 'Bukti pembayaran harus JPG atau PNG', 422);
}

// =========================================
// IMAGE INTEGRITY VALIDATION (getimagesize)
// =========================================
// Validasi file benar-benar gambar valid dan MIME match
// @ untuk suppress warning jika file corrupt
$imageInfo = @getimagesize($tmpPath);

if ($imageInfo === false || ($imageInfo['mime'] ?? null) !== $mime) {
    json_error('INVALID_IMAGE', 'File bukan gambar yang valid', 422);
}

// =========================================
// TRANSACTION VARIABLES
// =========================================
$uploadedPath = null;
$committed = false;
$commitAttempted = false;

try {
    // =========================================
    // DATABASE TRANSACTION
    // =========================================
    $pdo->beginTransaction();

    // -----------------------------------------
    // LOCK EXTENSION & VALIDATE OWNERSHIP + STATUS
    // -----------------------------------------
    // Kunci pengajuan (FOR UPDATE OF e) dan validasi pemiliknya.
    // JOIN v_rental (view sudah include booking + payment) untuk:
    // - rental_id, rental_status, end_time
    // - booking_id -> fulfillment_status
    // - payment_id -> original_payment_status
    $stmt = $pdo->prepare(
        "SELECT
            e.extension_id,
            e.status,
            e.payment_proof_url,
            e.created_at,
            r.rental_id,
            r.rental_status,
            r.end_time,
            b.fulfillment_status,
            p.payment_status AS original_payment_status
         FROM rental_extension e
         JOIN v_rental r ON r.rental_id = e.rental_id
         JOIN booking b ON b.booking_id = r.booking_id
         JOIN payment p ON p.booking_id = b.booking_id
         WHERE e.extension_id = :extension_id
           AND b.customer_id = :customer_id
         FOR UPDATE OF e"
    );

    $stmt->execute([
        'extension_id' => $extensionId,
        'customer_id' => $customerId
    ]);

    $extension = $stmt->fetch(PDO::FETCH_ASSOC);

    // Pengajuan tidak ditemukan atau bukan milik customer ini
    if (!$extension) {
        $pdo->rollBack();
        json_error('NOT_FOUND', 'Pengajuan Extend tidak ditemukan', 404);
    }

    // -----------------------------------------
    // VALIDASI STATUS PENGAJUAN
    // -----------------------------------------
    // Hanya boleh upload bukti jika status 'PendingPayment'
    if ($extension['status'] !== 'PendingPayment') {
        $pdo->rollBack();
        json_error('INVALID_STATUS_TRANSITION', 'Pengajuan tidak lagi menunggu pembayaran', 409);
    }

    // -----------------------------------------
    // DEADLINE CHECK (5 MENIT DARI CREATED_AT)
    // -----------------------------------------
    // Deadline dihitung dari created_at, bukan kolom baru.
    $deadline = new DateTimeImmutable(
        $extension['created_at']
    );

    $deadline = $deadline->modify('+5 minutes');

    // Jika deadline sudah lewat
    if ($deadline->getTimestamp() <= time()) {
        // Simpan perubahan Expired sebelum mengembalikan error.
        // Ini penting: update status ke Expired agar tidak bisa upload lagi.
        $expire = $pdo->prepare(
            "UPDATE rental_extension
             SET status = 'Expired'
             WHERE extension_id = :id
               AND status = 'PendingPayment'"
        );

        $expire->execute(['id' => $extensionId]);
        $pdo->commit();

        json_error('PAYMENT_EXPIRED', 'Batas pembayaran Extend sudah habis', 409);
    }

    // -----------------------------------------
    // VALIDASI RENTAL MASIH AKTIF & ELIGIBLE
    // -----------------------------------------
    // Pastikan rental masih memenuhi syarat extend:
    // - rental_status = 'Rented' (sedang disewa)
    // - fulfillment_status = 'Complete' (sudah delivered & received)
    // - original_payment_status = 'Paid' (booking lunas)
    // - end_time > now() (belum overdue)
    if (
        $extension['rental_status'] !== 'Rented' ||
        $extension['fulfillment_status'] !== 'Complete' ||
        $extension['original_payment_status'] !== 'Paid' ||
        strtotime($extension['end_time']) <= time()
    ) {
        $pdo->rollBack();

        json_error('RENTAL_NOT_ACTIVE', 'Rental sudah tidak memenuhi syarat Extend', 409);
    }

    // -----------------------------------------
    // CHECK DUPLICATE UPLOAD
    // -----------------------------------------
    if ($extension['payment_proof_url'] !== null) {
        $pdo->rollBack();

        json_error('PROOF_ALREADY_UPLOADED', 'Bukti pembayaran sudah pernah diunggah', 409);
    }

    // -----------------------------------------
    // UPLOAD TO SUPABASE STORAGE
    // -----------------------------------------
    // Simpan di bucket payment yang sudah tersedia.
    // Path: extensions/{extension_id}/{32-char-hash}.{ext}
    $uploadedPath = storage_new_object_path(
        'extensions/' . $extensionId,
        $allowedMime[$mime]
    );

    storage_upload(
        storage_payment_bucket(),
        $uploadedPath,
        $tmpPath,
        $mime
    );

    // -----------------------------------------
    // UPDATE EXTENSION (CONDITIONAL)
    // -----------------------------------------
    // Update hanya jika deadline masih berlaku (real-time check).
    // clock_timestamp() membaca waktu aktual saat statement berjalan.
    // Ini prevent race condition: deadline bisa lewat di antara PHP check & DB execute.
    $update = $pdo->prepare(
        "UPDATE rental_extension
         SET payment_proof_url = :proof,
             status = 'AwaitingVerification'
         WHERE extension_id = :id
           AND status = 'PendingPayment'
           AND payment_proof_url IS NULL
           AND created_at + INTERVAL '5 minutes'
               > clock_timestamp()"
    );

    $update->execute([
        'proof' => $uploadedPath,
        'id' => $extensionId
    ]);

    // Harus tepat 1 baris terupdate (race condition protection)
    if ($update->rowCount() !== 1) {
        $pdo->rollBack();

        // File dihapus bila database tidak menerima upload.
        storage_delete(
            storage_payment_bucket(),
            $uploadedPath
        );

        $uploadedPath = null;

        json_error('PAYMENT_EXPIRED', 'Batas pembayaran sudah berakhir', 409);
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
            storage_delete(
                storage_payment_bucket(),
                $uploadedPath
            );
        } catch (Throwable $cleanupError) {
            error_log(
                'Extension Storage Cleanup Error: ' .
                $cleanupError->getMessage()
            );
        }
    }

    error_log(
        'Extension Payment Proof Error: ' .
        $e->getMessage()
    );

    json_error('SERVER_ERROR', 'Gagal menyimpan bukti pembayaran Extend', 500);
}

// =========================================
// SUCCESS RESPONSE
// =========================================
json_response([
    'success' => true,
    'data' => [
        'extension_id' => $extensionId,
        'extension_status' => 'AwaitingVerification',
        'payment_proof_uploaded' => true
    ]
]);