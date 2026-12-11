<?php
/**
 * @file profile.php
 * @description Customer API - My Profile (Profil & Identitas Saya)
 *
 * Endpoint untuk customer login mengelola profil:
 * - GET: ambil profil + download foto identitas (private Supabase Storage)
 * - POST: update profil (nama, HP, email, alamat, identitas) dengan upload file
 *
 * METHOD: GET | POST
 * AUTH: Customer session (require_login)
 * CONTENT-TYPE:
 *   GET: application/json (profil) | binary (image download via ?image=1)
 *   POST: multipart/form-data (form + optional file upload)
 *
 * GET RESPONSE (200):
 * {
 *   "success": true,
 *   "data": {
 *     "user_id": 1,
 *     "full_name": "John Doe",
 *     "phone": "081234567890",
 *     "email": "john@example.com",
 *     "address": "Jl. Sudirman No. 123",
 *     "identity_doc_type": "KTP",
 *     "identity_doc_url": "customers/1/abc123.jpg",
 *     "identity_status": "Verified",
 *     "identity_reject_reason": null,
 *     "created_at": "2025-01-01T00:00:00+07:00"
 *   }
 * }
 *
 * GET ?image=1 RESPONSE: Binary image (JPG/PNG) dengan headers:
 *   Content-Type: image/jpeg
 *   Content-Length: xxx
 *   Content-Disposition: inline
 *   X-Content-Type-Options: nosniff
 *   Cache-Control: private, no-store
 *
 * POST FORM DATA:
 * - full_name: string (1-100 char, wajib)
 * - phone: string (format 08xxxxxxxxxx, wajib)
 * - email: string (optional, max 100, valid email)
 * - address: string (1-255 char, wajib)
 * - identity_doc_type: "Kartu Pelajar" | "KTP" | "SIM" | "KTM" (optional)
 * - identity_doc: file (JPG/PNG, max 2MB, optional)
 *
 * POST RESPONSE (200):
 * {
 *   "success": true,
 *   "data": { ...updated profile... }
 * }
 *
 * BUSINESS LOGIC:
 *
 * 1. AUTHENTICATION:
 *    - require_login(['customer']) -> validasi session customer
 *
 * 2. GET - PROFILE DATA:
 *    - get_customer_profile($pdo, $customerId) dari app/functions/customers.php
 *    - Return profil lengkap dari tabel users
 *
 * 3. GET ?image=1 - DOWNLOAD IDENTITY DOCUMENT:
 *    - Private Supabase Storage (bucket 'identity')
 *    - Path validation: harus di folder customers/{customerId}/
 *    - Pattern: ^customers/{id}/[a-f0-9]{32}\.(jpg|png)$
 *    - Security: customer hanya bisa download dokumen MILIKNYA
 *    - session_write_close() sebelum stream binary
 *    - Clear output buffers (ob_end_clean) sebelum echo binary
 *    - Headers: nosniff, no-store, inline disposition
 *
 * 4. POST - PROFILE UPDATE:
 *    - Input validation: required fields, format, length
 *    - Phone normalize: normalize_phone() -> format 08xx
 *    - Email: optional, validate jika diisi
 *    - Identity doc type: whitelist (Kartu Pelajar, KTP, SIM, KTM)
 *
 * 5. FILE UPLOAD (IDENTITY DOCUMENT):
 *    - multipart/form-data via $_FILES['identity_doc']
 *    - Max 2MB, JPG/PNG only (finfo MIME validation)
 *    - Require docType jika upload file baru
 *    - Upload ke Supabase Storage: storage_new_object_path('customers/{id}', ext)
 *    - storage_upload(bucket, path, tmp_name, mime)
 *
 * 6. IDENTITY STATUS LOGIC:
 *    - identityChanged = hasFile || docTypeChanged || nameChanged
 *    - hasIdentityDocument = has docType AND docUrl
 *    - newIdentityStatus:
 *      - 'Missing' jika tidak ada dokumen
 *      - 'Pending' jika identityChanged (butuh verifikasi ulang)
 *      - keep old status jika tidak berubah
 *    - resetIdentityReview = identityChanged || !hasIdentityDocument
 *    - Jika reset: identity_reject_reason=NULL, identity_verified_at=NULL, identity_verified_by=NULL
 *
 * 7. DATABASE TRANSACTION:
 *    - BEGIN TRANSACTION
 *    - SELECT ... FOR UPDATE (lock customer row)
 *    - Upload file ke Storage (jika ada file baru)
 *    - UPDATE users (conditional CASE untuk reset fields)
 *    - get_customer_profile() untuk response
 *    - COMMIT
 *    - On error: rollback + cleanup uploaded file from Storage
 *    - After commit: delete old Storage file (cleanup)
 *
 * 8. SESSION UPDATE:
 *    - $_SESSION['auth']['full_name'] = $name (untuk navbar real-time)
 *
 * 9. DUPLICATE HANDLING:
 *    - Unique constraint on phone/email (Postgres 23505)
 *    - Return 409 DUPLICATE_PROFILE
 *
 * ERROR CODES:
 * - 401 UNAUTHORIZED
 * - 404 NOT_FOUND (profile not found / identity doc not found)
 * - 405 METHOD_NOT_ALLOWED (not GET/POST)
 * - 422 VALIDATION_ERROR (invalid input, file type, missing docType)
 * - 413 FILE_TOO_LARGE (>2MB)
 * - 409 DUPLICATE_PROFILE (phone/email already used)
 * - 500 SERVER_ERROR (db error)
 * - 502 SERVER_ERROR (storage download error)
 *
 * CACHING:
 * - header('Cache-Control: private, no-store')
 * - Data pribadi + binary image, tidak di-cache
 *
 * @author NovaPS Team
 * @version 1.0.0
 */

require_once __DIR__ . '/../../../app/functions/customers.php';
require __DIR__ . '/../../../app/includes/bootstrap.php';
require_once __DIR__ . '/../../../app/includes/storage.php';

// =========================================
// CACHING HEADER
// =========================================
// Private, no-store: data pribadi customer, jangan cache
header('Cache-Control: private, no-store');

// =========================================
// AUTHORIZATION
// =========================================
$auth = require_login(['customer']);
$customerId = (int) ($auth['user_id'] ?? 0);

if ($customerId < 1) {
    json_error('UNAUTHORIZED', 'Sesi tidak valid', 401);
}

$method = $_SERVER['REQUEST_METHOD'];

/* =========================================
   GET ?image=1 - DOWNLOAD IDENTITY DOCUMENT
   (Private Supabase Storage)
   ========================================= */

// Membaca foto identitas melalui private Supabase Storage.
if ($method === 'GET' && ($_GET['image'] ?? '') === '1') {
    try {
        // Ambil path object dari database
        $stmt = $pdo->prepare(
            "SELECT identity_doc_url
             FROM users
             WHERE user_id = :id AND role = 'customer'"
        );
        $stmt->execute(['id' => $customerId]);

        $objectPath = $stmt->fetchColumn();

        // Belum upload identitas
        if (!$objectPath) {
            json_error(
                'NOT_FOUND',
                'Foto identitas belum tersedia',
                404
            );
        }

        // -----------------------------------------
        // PATH VALIDATION (SECURITY)
        // -----------------------------------------
        // Pastikan customer hanya dapat mengambil
        // dokumen yang berada dalam folder miliknya.
        // Prevent path traversal / access other users' docs
        $expectedPattern =
            '~^customers/' . $customerId .
            '/[a-f0-9]{32}\.(jpg|png)$~D';

        if (!preg_match($expectedPattern, $objectPath)) {
            json_error(
                'NOT_FOUND',
                'Foto lama belum tersedia di Supabase Storage. Silakan unggah ulang.',
                404
            );
        }

        // Download binary dari Supabase Storage
        $image = storage_download(
            storage_identity_bucket(),
            $objectPath
        );

        // Tutup session sebelum stream binary (prevent lock)
        session_write_close();

        // Bersihkan output buffer (pastikan tidak ada whitespace/HTML sebelum binary)
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        // Headers untuk binary image response
        header('Content-Type: ' . $image['mime']);
        header('Content-Length: ' . strlen($image['bytes']));
        header('Content-Disposition: inline');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');

        // Output binary
        echo $image['bytes'];
        exit;

    } catch (Throwable $e) {
        error_log(
            'Identity Storage Download Error: ' .
            $e->getMessage()
        );

        json_error(
            'SERVER_ERROR',
            'Gagal membaca foto identitas dari Storage',
            502
        );
    }
}

/* =========================================
   GET - PROFILE DATA (JSON)
   ========================================= */

// Ambil profil langsung dari PostgreSQL.
if ($method === 'GET') {
    try {
        // get_customer_profile() dari app/functions/customers.php
        $profile = get_customer_profile($pdo, $customerId);

        if ($profile === null) {
            json_error('NOT_FOUND', 'Profil tidak ditemukan', 404);
        }

        json_response([
            'success' => true,
            'data' => $profile,
        ]);

    } catch (PDOException $e) {
        error_log('Profile GET Error: ' . $e->getMessage());
        json_error('SERVER_ERROR', 'Gagal memuat profil', 500 );
    }
}

/* =========================================
   POST - UPDATE PROFILE (multipart/form-data)
   ========================================= */

if ($method !== 'POST') {
    json_error('METHOD_NOT_ALLOWED', 'Gunakan GET atau POST', 405);
}

// -----------------------------------------
// INPUT VALIDATION (FORM FIELDS)
// -----------------------------------------
// POST menggunakan multipart/form-data.
$name = $_POST['full_name'] ?? null;
$phone = $_POST['phone'] ?? null;
$email = $_POST['email'] ?? null;
$address = $_POST['address'] ?? null;
$docType = $_POST['identity_doc_type'] ?? '';

if (
    !is_string($name) ||
    !is_string($phone) ||
    !is_string($email) ||
    !is_string($address) ||
    !is_string($docType)
) {
    json_error('VALIDATION_ERROR', 'Data profil tidak valid', 422);
}

// Trim whitespace
$name = trim($name);
$phone = normalize_phone($phone); // Normalize ke format 08xx
$email = trim($email);
$address = trim($address);
$docType = trim($docType);

// Validasi required fields & format
if (
    mb_strlen($name) < 1 ||
    mb_strlen($name) > 100 ||
    !preg_match('/^08\d{8,13}$/', $phone) ||
    mb_strlen($address) < 1 ||
    mb_strlen($address) > 255
) {
    json_error('VALIDATION_ERROR', 'Nama, telepon, atau alamat tidak valid', 422);
}

// Email optional, tapi jika diisi harus valid
if (
    strlen($email) > 100 ||
    ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL))
) {
    json_error('VALIDATION_ERROR', 'Email tidak valid', 422);
}

// Identity doc type whitelist
$allowedTypes = ['Kartu Pelajar', 'KTP', 'SIM', 'KTM'];

if ($docType !== '' && !in_array($docType, $allowedTypes, true)) {
    json_error('VALIDATION_ERROR', 'Jenis identitas tidak valid', 422);
}

// -----------------------------------------
// FILE UPLOAD VALIDATION
// -----------------------------------------
$file = $_FILES['identity_doc'] ?? null;
$hasFile = is_array($file) &&
    ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;

if ($hasFile && ($file['error'] ?? null) !== UPLOAD_ERR_OK) {
    $error = $file['error'];
    json_error(
        in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
            ? 'FILE_TOO_LARGE' : 'UPLOAD_ERROR',
        'Gagal menerima file identitas',
        in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
            ? 413 : 422
    );
}

$extension = null;

if ($hasFile) {
    // Validasi file upload
    if (
        !is_string($file['tmp_name'] ?? null) ||
        !is_uploaded_file($file['tmp_name']) ||
        ($file['size'] ?? 0) < 1
    ) {
        json_error('VALIDATION_ERROR', 'File identitas tidak valid', 422);
    }

    // Max 2MB
    if ($file['size'] > 2 * 1024 * 1024) {
        json_error('FILE_TOO_LARGE', 'Maksimal 2 MB', 413);
    }

    // Jika upload file, docType wajib diisi
    if ($docType === '') {
        json_error(
            'VALIDATION_ERROR',
            'Pilih jenis dokumen identitas',
            422
        );
    }

    // MIME type validation (finfo)
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $extension = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png'
    ][$mime] ?? null;

    if (!$extension) {
        json_error(
            'VALIDATION_ERROR',
            'Foto identitas harus JPG atau PNG',
            422
        );
    }
}

// -----------------------------------------
// DATABASE TRANSACTION
// -----------------------------------------
$uploadedObjectPath = null;
$oldObjectPath = null;
$responseProfile = null;

try {
    $pdo->beginTransaction();

    // Lock customer row untuk update
    $stmt = $pdo->prepare(
        "SELECT full_name, identity_doc_url, identity_doc_type, identity_status
         FROM users
         WHERE user_id = :id AND role = 'customer'
         FOR UPDATE"
    );

    $stmt->execute(['id' => $customerId]);
    $old = $stmt->fetch();

    if (!$old) {
        $pdo->rollBack();
        json_error('NOT_FOUND', 'Customer tidak ditemukan', 404);
    }

    $oldObjectPath = $old['identity_doc_url'];
    $objectPath = $oldObjectPath;

    // -----------------------------------------
    // UPLOAD NEW FILE (IF PROVIDED)
    // -----------------------------------------
    if ($hasFile) {
        // Nama objek berbeda untuk setiap upload (unique hash)
        $uploadedObjectPath = storage_new_object_path('customers/' . $customerId, $extension);

        // Upload ke bucket private 'identity'
        storage_upload(storage_identity_bucket(), $uploadedObjectPath, $file['tmp_name'], $mime);

        // Simpan path baru hanya setelah upload berhasil
        $objectPath = $uploadedObjectPath;
    }

    // -----------------------------------------
    // IDENTITY STATUS LOGIC
    // -----------------------------------------
    $newDocType = $docType !== ''
        ? $docType
        : $old['identity_doc_type'];

    $identityChanged =
        $hasFile ||
        $newDocType !== $old['identity_doc_type'] ||
        $name !== $old['full_name'];

    $hasIdentityDocument =
        !empty($newDocType) &&
        trim((string) ($objectPath ?? '')) !== '';

    $newIdentityStatus = !$hasIdentityDocument
        ? 'Missing'
        : ($identityChanged
            ? 'Pending'
            : $old['identity_status']);

    $resetIdentityReview =
        $identityChanged || !$hasIdentityDocument;

    // -----------------------------------------
    // UPDATE USERS (WITH CONDITIONAL RESET)
    // -----------------------------------------
    // CASE WHEN :reset THEN NULL ELSE current_value END
    // untuk reset identity_reject_reason, verified_at, verified_by
    $update = $pdo->prepare(
        "UPDATE users
         SET full_name = :name,
             phone = :phone,
             email = :email,
             address = :address,
             identity_doc_type = :doc_type,
             identity_doc_url = :doc_url,
             identity_status = :identity_status,

             identity_reject_reason = CASE
                 WHEN :reset_reason THEN NULL
                 ELSE identity_reject_reason
             END,

             identity_verified_at = CASE
                 WHEN :reset_time THEN NULL
                 ELSE identity_verified_at
             END,

             identity_verified_by = CASE
                 WHEN :reset_staff THEN NULL
                 ELSE identity_verified_by
             END
         WHERE user_id = :id
           AND role = 'customer'"
    );

    $update->bindValue(':name', $name);
    $update->bindValue(':phone', $phone);

    $update->bindValue(
        ':email',
        $email === '' ? null : $email
    );

    $update->bindValue(':address', $address);
    $update->bindValue(':doc_type', $newDocType);
    $update->bindValue(':doc_url', $objectPath);

    $update->bindValue(
        ':identity_status',
        $newIdentityStatus
    );

    $update->bindValue(
        ':reset_reason',
        $resetIdentityReview,
        PDO::PARAM_BOOL
    );

    $update->bindValue(
        ':reset_time',
        $resetIdentityReview,
        PDO::PARAM_BOOL
    );

    $update->bindValue(
        ':reset_staff',
        $resetIdentityReview,
        PDO::PARAM_BOOL
    );

    $update->bindValue(
        ':id',
        $customerId,
        PDO::PARAM_INT
    );

    $update->execute();

    // Ambil profil terbaru untuk response
    $responseProfile = get_customer_profile(
        $pdo,
        $customerId
    );

    if ($responseProfile === null) {
        throw new RuntimeException('Profil customer tidak ditemukan');
    }

    $pdo->commit();

} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    // -----------------------------------------
    // CLEANUP UPLOADED FILE ON ERROR
    // -----------------------------------------
    // Kompensasi jika upload sukses tetapi database gagal.
    if ($uploadedObjectPath !== null) {
        try {
            storage_delete(
                storage_identity_bucket(),
                $uploadedObjectPath
            );
        } catch (Throwable $cleanupError) {
            error_log('Identity Storage Cleanup Error: ' . $cleanupError->getMessage());
        }
    }

    // Duplicate constraint (unique phone/email)
    if ($e instanceof PDOException && $e->getCode() === '23505') {
        json_error('DUPLICATE_PROFILE', 'Nomor HP atau email sudah digunakan', 409);
    }

    error_log('Profile Storage Update Error: ' . $e->getMessage());

    json_error('SERVER_ERROR', 'Gagal menyimpan profil customer', 500);
}

// -----------------------------------------
// POST-COMMIT OPERATIONS
// -----------------------------------------

// Database sudah berhasil disimpan pada titik ini.
// Update session untuk navbar real-time
$_SESSION['auth']['full_name'] = $name;

// Hapus file Storage lama setelah commit.
// File dari filesystem lokal tidak disentuh.
if (
    $uploadedObjectPath !== null &&
    is_string($oldObjectPath) &&
    $oldObjectPath !== $uploadedObjectPath &&
    preg_match(
        '~^customers/' . $customerId .
        '/[a-f0-9]{32}\.(jpg|png)$~D',
        $oldObjectPath
    )
) {
    try {
        storage_delete(storage_identity_bucket(), $oldObjectPath);
    } catch (Throwable $e) {
        // Gagal menghapus objek lama tidak membatalkan
        // update profil yang sudah berhasil.
        error_log('Old Identity Cleanup Error: ' . $e->getMessage());
    }
}

// =========================================
// SUCCESS RESPONSE
// =========================================
json_response([
    'success' => true,
    'data' => $responseProfile
]);