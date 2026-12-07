<?php
declare(strict_types=1);

require_once __DIR__ . '/../../../../app/includes/bootstrap.php';

header('Cache-Control: private, no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error(
        'METHOD_NOT_ALLOWED',
        'Gunakan method POST',
        405
    );
}

$auth = require_login(['admin', 'owner']);
$input = read_json_body();

$userId = filter_var(
    $input['user_id'] ?? null,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);

$decision = $input['decision'] ?? '';
$version = $input['document_version'] ?? '';
$reason = null;

if ($userId === false || $userId === null) {
    json_error(
        'VALIDATION_ERROR',
        'User ID tidak valid',
        422
    );
}

if (!in_array($decision, ['approve', 'reject'], true)) {
    json_error(
        'VALIDATION_ERROR',
        'Keputusan verifikasi tidak valid',
        422
    );
}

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

if ($decision === 'approve') {
    if (($input['identity_confirmed'] ?? null) !== true) {
        json_error(
            'VERIFICATION_REQUIRED',
            'Konfirmasi pemeriksaan identitas diperlukan',
            422
        );
    }
}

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

try {
    $pdo->beginTransaction();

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

    if (!$customer) {
        $pdo->rollBack();

        json_error(
            'NOT_FOUND',
            'Customer tidak ditemukan',
            404
        );
    }

    if ($customer['identity_status'] !== 'Pending') {
        $pdo->rollBack();

        json_error(
            'INVALID_STATUS_TRANSITION',
            'Identitas tidak sedang menunggu verifikasi',
            409
        );
    }

    $path = (string) ($customer['identity_doc_url'] ?? '');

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

    $currentVersion = hash('sha256', json_encode([
        $path,
        $customer['identity_doc_type'],
        $customer['full_name']
    ], JSON_THROW_ON_ERROR));

    if (!hash_equals($currentVersion, $version)) {
        $pdo->rollBack();

        json_error(
            'IDENTITY_CHANGED',
            'Identitas customer telah berubah. Muat ulang dokumen.',
            409
        );
    }

    if ($decision === 'approve') {

        $update = $pdo->prepare(
            "UPDATE users
             SET identity_status = 'Verified',
                 identity_doc_verified = TRUE,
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

        $update = $pdo->prepare(
            "UPDATE users
             SET identity_status = 'Rejected',
                 identity_doc_verified = FALSE,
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

    if ($update->rowCount() !== 1) {
        throw new RuntimeException(
            'Status identitas gagal diperbarui'
        );
    }

    $pdo->commit();

    json_response([
        'success' => true,
        'data' => [
            'user_id' => $userId,
            'identity_status' => $status,
            'identity_reject_reason' => $reason
        ]
    ]);

} catch (Throwable $e) {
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
