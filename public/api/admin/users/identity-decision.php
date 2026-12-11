<?php
/**
 * @file identity-decision.php
 * @description Admin API - Approve/Reject Customer Identity Verification
 *
 * Endpoint untuk admin memverifikasi (approve/reject) dokumen identitas
 * customer (KTP/SIM) yang diupload saat registrasi.
 *
 * METHOD: POST
 * AUTH: Admin/Owner session + CSRF token
 * CONTENT-TYPE: application/json
 *
 * REQUEST BODY:
 * {
 *   "user_id": 12,
 *   "decision": "approve" | "reject",
 *   "document_version": "sha256_hash_string_64_chars",
 *   "identity_confirmed": true,        // required if approve
 *   "reason": "Alasan penolakan..."    // required if reject (5-255 chars)
 * }
 *
 * RESPONSE (200):
 * {
 *   "success": true,
 *   "data": {
 *     "user_id": 12,
 *     "identity_status": "Verified" | "Rejected",
 *     "identity_reject_reason": "..." | null
 *   }
 * }
 *
 * BUSINESS RULES:
 * - User harus role='customer'
 * - identity_status harus 'Pending' (bisa di-approve/reject)
 * - Document version check (SHA256) untuk prevent race condition
 * - Path validasi: customers/{user_id}/{32_hex}.(jpg|png)
 * - Approve: set identity_status='Verified', identity_verified_at=NOW()
 * - Reject: set identity_status='Rejected', identity_reject_reason=...
 * - Row lock: SELECT ... FOR UPDATE pada users row
 * - Concurrency: WHERE identity_status='Pending' pada UPDATE
 *
 * DOCUMENT VERSION:
 * - SHA256 hash dari: [path, identity_doc_type, full_name]
 * - Admin frontend hitung version saat load document
 * - Jika version mismatch -> IDENTITY_CHANGED (409)
 * - Mencegah approve/reject pada dokumen yang sudah berubah
 *
 * ERROR CODES:
 * - 400 INVALID_JSON
 * - 401 UNAUTHORIZED
 * - 403 FORBIDDEN (role/CSRF)
 * - 405 METHOD_NOT_ALLOWED
 * - 422 VALIDATION_ERROR (user_id, decision, document_version, reason)
 * - 404 NOT_FOUND (user not found / not customer)
 * - 409 INVALID_STATUS_TRANSITION (identity_status != 'Pending')
 * - 409 IDENTITY_REQUIRED (no document uploaded)
 * - 409 IDENTITY_CHANGED (version mismatch)
 * - 422 VERIFICATION_REQUIRED (identity_confirmed missing on approve)
 * - 500 SERVER_ERROR
 *
 * @author NovaPS Team
 * @version 1.0.0
 */

declare(strict_types=1);

/**
 * BOOTSTRAP & CONFIGURATION
 * =========================
 * Memuat:
 * - Database connection ($pdo)
 * - Helper functions: require_login(), read_json_body(), json_response(), json_error()
 * - Session start & CSRF validation middleware
 */
require_once __DIR__ . '/../../../../app/includes/bootstrap.php';

/**
 * HTTP RESPONSE HEADERS
 * =====================
 * Cache-Control: private, no-store
 * Mencegah caching response sensitif (identity decision result).
 */
header('Cache-Control: private, no-store');

/**
 * VALIDASI HTTP METHOD
 * ====================
 * Hanya POST allowed untuk state-changing operation.
 */
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error(
        'METHOD_NOT_ALLOWED',
        'Gunakan method POST',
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
 * 4. Return $auth array dengan user_id, role, dll
 * 5. Auto-send 401/403 jika gagal
 *
 * CSRF protection: read_json_body() memvalidasi double-submit cookie pattern
 */
$auth = require_login(['admin', 'owner']);

/**
 * READ & VALIDATE JSON INPUT
 * ==========================
 * read_json_body():
 * - Parse application/json body
 * - Validasi CSRF token (X-CSRF-Token header vs csrf_token cookie)
 * - Timing-safe comparison dengan hash_equals()
 * - Return associative array atau throw/400 error
 */
$input = read_json_body();

/**
 * VALIDASI USER_ID
 * ================
 * - Harus integer positif (>= 1)
 * - filter_var dengan FILTER_VALIDATE_INT + min_range
 */
$userId = filter_var(
    $input['user_id'] ?? null,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);

/**
 * VALIDASI DECISION
 * =================
 * Harus 'approve' atau 'reject' (case-sensitive).
 */
$decision = $input['decision'] ?? '';

/**
 * VALIDASI DOCUMENT_VERSION
 * =========================
 * SHA256 hex string 64 chars - client-calculated hash dari dokumen.
 * Digunakan untuk optimistic locking (prevent race condition).
 */
$version = $input['document_version'] ?? '';

/**
 * REASON VARIABLE
 * ===============
 * Hanya dipakai untuk reject decision.
 * Inisialisasi null untuk approve case.
 */
$reason = null;

/**
 * VALIDASI USER_ID PRESENCE
 * =========================
 */
if ($userId === false || $userId === null) {
    json_error(
        'VALIDATION_ERROR',
        'User ID tidak valid',
        422
    );
}

/**
 * VALIDASI DECISION VALUE
 * =======================
 */
if (!in_array($decision, ['approve', 'reject'], true)) {
    json_error(
        'VALIDATION_ERROR',
        'Keputusan verifikasi tidak valid',
        422
    );
}

/**
 * VALIDASI DOCUMENT_VERSION FORMAT
 * ================================
 * - Harus string
 * - Harus 64 karakter hex lowercase (SHA256)
 * - Regex: ^[a-f0-9]{64}$ (D modifier = dollar end-of-string only)
 */
if (
    !is_string($version) ||
    !preg_match('/^[a-f0-9]{64}$/D', $version)
) {
    json_error(
        'VALIDATION_ERROR',
        'Muat dokumen identitas terlebih dahulu',
        422
    );
}

/**
 * VALIDASI APPROVE: IDENTITY_CONFIRMED
 * ====================================
 * Jika approve, frontend wajib kirim identity_confirmed = true
 * (checkbox konfirmasi admin sudah memeriksa dokumen fisik).
 */
if ($decision === 'approve') {
    if (($input['identity_confirmed'] ?? null) !== true) {
        json_error(
            'VERIFICATION_REQUIRED',
            'Konfirmasi pemeriksaan identitas diperlukan',
            422
        );
    }
}

/**
 * VALIDASI REJECT: REASON
 * =======================
 * - Wajib ada
 * - String, trim whitespace
 * - Panjang 5-255 karakter (mb_strlen untuk UTF-8 safe)
 */
if ($decision === 'reject') {
    $reason = $input['reason'] ?? '';

    if (!is_string($reason)) {
        json_error(
            'VALIDATION_ERROR',
            'Alasan penolakan tidak valid',
            422
        );
    }

    $reason = trim($reason);

    if (
        mb_strlen($reason) < 5 ||
        mb_strlen($reason) > 255
    ) {
        json_error(
            'VALIDATION_ERROR',
            'Alasan penolakan harus 5–255 karakter',
            422
        );
    }
}

/**
 * MAIN TRANSACTION BLOCK
 * ======================
 * Mulai transaksi untuk atomicity:
 * - SELECT FOR UPDATE (lock row)
 * - Validasi state
 * - UPDATE dengan WHERE identity_status='Pending' (optimistic lock)
 * - Commit atau Rollback
 */
try {
    $pdo->beginTransaction();

    /* =========================================
       1. LOCK CUSTOMER ROW (SELECT FOR UPDATE)
       ========================================= */
    /**
     * SELECT ... FOR UPDATE
     * =====================
     * - Lock row users WHERE user_id = :id AND role = 'customer'
     * - Block concurrent transaction sampai commit/rollback
     * - Prevent race condition: dua admin approve/reject user yg sama
     * - Select fields yang dibutuhkan: full_name, identity_doc_type, identity_doc_url, identity_status
     */
    $stmt = $pdo->prepare(
        "SELECT
            full_name,
            identity_doc_type,
            identity_doc_url,
            identity_status
         FROM users
         WHERE user_id = :id
           AND role = 'customer'
         FOR UPDATE"
    );

    $stmt->execute(['id' => $userId]);

    $customer = $stmt->fetch(PDO::FETCH_ASSOC);

    /**
     * VALIDASI CUSTOMER EXISTS & IS CUSTOMER
     * ======================================
     * Jika tidak ketemu -> 404 NOT_FOUND
     * (bisa jadi user_id tidak ada, atau role bukan customer)
     */
    if (!$customer) {
        $pdo->rollBack();

        json_error(
            'NOT_FOUND',
            'Customer tidak ditemukan',
            404
        );
    }

    /* =========================================
       2. VALIDATE CURRENT IDENTITY STATUS
       ========================================= */
    /**
     * HANYA BISA APPROVE/REJECT JIKA STATUS 'PENDING'
     * ===============================================
     * State machine: Pending -> Verified | Rejected
     * Jika sudah Verified/Rejected -> INVALID_STATUS_TRANSITION (409)
     */
    if ($customer['identity_status'] !== 'Pending') {
        $pdo->rollBack();

        json_error(
            'INVALID_STATUS_TRANSITION',
            'Identitas tidak sedang menunggu verifikasi',
            409
        );
    }

    /* =========================================
       3. VALIDATE DOCUMENT EXISTS & PATH FORMAT
       ========================================= */
    /**
     * AMBIL DOKUMEN PATH & TYPE
     * =========================
     */
    $path = (string) ($customer['identity_doc_url'] ?? '');

    /**
     * VALIDASI FORMAT PATH
     * ====================
     * Expected: customers/{user_id}/{32_hex}.(jpg|png)
     * - customers/ = folder prefix
     * - {user_id} = numeric user ID
     * - {32_hex} = 32 karakter hex (hash nama file unik)
     * - .jpg|.png = ekstensi gambar
     *
     * Regex: ^~customers/{user_id}/[a-f0-9]{32}\.(jpg|png)$~D
     * - ~ delimiter
     * - D modifier: $ hanya match end-of-string (bukan sebelum newline)
     */
    $expectedPath = '~^customers/' . $userId
        . '/[a-f0-9]{32}\.(jpg|png)$~D';

    if (
        empty($customer['identity_doc_type']) ||
        !preg_match($expectedPath, $path)
    ) {
        $pdo->rollBack();

        json_error(
            'IDENTITY_REQUIRED',
            'Dokumen identitas tidak tersedia',
            409
        );
    }

    /* =========================================
       4. DOCUMENT VERSION CHECK (OPTIMISTIC LOCK)
       ========================================= */
    /**
     * HITUNG CURRENT DOCUMENT VERSION
     * ===============================
     * SHA256 hash dari array JSON: [path, identity_doc_type, full_name]
     *
     * Alasan field-field ini:
     * - path: lokasi file storage (berubah jika re-upload)
     * - identity_doc_type: KTP/SIM (berubah jika ganti jenis dokumen)
     * - full_name: nama customer (berubah jika update profil)
     *
     * JSON_THROW_ON_ERROR: throw exception jika encode gagal
     * hash_equals(): timing-safe comparison (prevent timing attack)
     */
    $currentVersion = hash('sha256', json_encode([
        $path,
        $customer['identity_doc_type'],
        $customer['full_name']
    ], JSON_THROW_ON_ERROR));

    /**
     * COMPARE VERSION
     * ===============
     * Jika mismatch -> dokumen sudah berubah sejak admin load halaman
     * Return 409 IDENTITY_CHANGED -> frontend harus reload document
     */
    if (!hash_equals($currentVersion, $version)) {
        $pdo->rollBack();

        json_error(
            'IDENTITY_CHANGED',
            'Identitas customer telah berubah. Muat ulang dokumen.',
            409
        );
    }

    /* =========================================
       5. PROCESS DECISION (UPDATE)
       ========================================= */

    if ($decision === 'approve') {

        /**
         * APPROVE LOGIC
         * =============
         * UPDATE users SET:
         * - identity_status = 'Verified'
         * - identity_reject_reason = NULL (clear previous reject reason)
         * - identity_verified_at = NOW() (timestamp verifikasi)
         * - identity_verified_by = :admin_id (audit trail)
         *
         * WHERE clause (optimistic lock):
         * - user_id = :id
         * - role = 'customer'
         * - identity_status = 'Pending' (double-check state tidak berubah)
         */
        $update = $pdo->prepare(
            "UPDATE users
             SET identity_status = 'Verified',
                 identity_reject_reason = NULL,
                 identity_verified_at = NOW(),
                 identity_verified_by = :admin_id
             WHERE user_id = :id
               AND role = 'customer'
               AND identity_status = 'Pending'"
        );

        $update->execute([
            'admin_id' => (int) $auth['user_id'],
            'id' => $userId
        ]);

        $status = 'Verified';

    } else {

        /**
         * REJECT LOGIC
         * ============
         * UPDATE users SET:
         * - identity_status = 'Rejected'
         * - identity_reject_reason = :reason (alasan penolakan)
         * - identity_verified_at = NULL (clear)
         * - identity_verified_by = NULL (clear)
         *
         * WHERE clause sama (optimistic lock).
         */
        $update = $pdo->prepare(
            "UPDATE users
             SET identity_status = 'Rejected',
                 identity_reject_reason = :reason,
                 identity_verified_at = NULL,
                 identity_verified_by = NULL
             WHERE user_id = :id
               AND role = 'customer'
               AND identity_status = 'Pending'"
        );

        $update->execute([
            'reason' => $reason,
            'id' => $userId
        ]);

        $status = 'Rejected';
    }

    /**
     * VALIDASI ROW COUNT
     * ==================
     * Pastikan update mempengaruhi tepat 1 baris.
     * Jika 0 -> race condition (status sudah berubah di transaksi lain)
     * Throw exception -> catch block rollback & 500 error
     */
    if ($update->rowCount() !== 1) {
        throw new RuntimeException(
            'Status identitas gagal diperbarui'
        );
    }

    /**
     * COMMIT TRANSACTION
     * ==================
     * Semua validasi lolos, commit perubahan.
     */
    $pdo->commit();

    /**
     * SUCCESS RESPONSE
     * ================
     * Return user_id, identity_status baru, dan reject_reason (null jika approve).
     */
    json_response([
        'success' => true,
        'data' => [
            'user_id' => $userId,
            'identity_status' => $status,
            'identity_reject_reason' => $reason
        ]
    ]);

} catch (Throwable $e) {

    /**
     * ERROR HANDLING & ROLLBACK
     * =========================
     * Rollback jika masih dalam transaksi.
     * Log error untuk debugging.
     * Return generic 500 SERVER_ERROR (jangan leak detail DB).
     */
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log(
        'Identity Decision Error: ' .
        $e->getMessage()
    );

    json_error(
        'SERVER_ERROR',
        'Gagal memperbarui status identitas',
        500
    );
}