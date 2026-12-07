<?php
declare(strict_types=1);

require_once __DIR__ . '/../../../../app/includes/bootstrap.php';
require_once __DIR__ . '/../../../../app/includes/storage.php';

header('Cache-Control: private, no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    json_error(
        'METHOD_NOT_ALLOWED',
        'Gunakan method GET',
        405
    );
}

require_login(['admin', 'owner']);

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

try {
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

    if (!$customer) {
        json_error(
            'NOT_FOUND',
            'Customer tidak ditemukan',
            404
        );
    }

    $path = (string) ($customer['identity_doc_url'] ?? '');

    $expectedPath = '~^customers/' . $userId
        . '/[a-f0-9]{32}\.(jpg|png)$~D';

    if (!preg_match($expectedPath, $path)) {
        json_error(
            'NOT_FOUND',
            'Dokumen identitas tidak tersedia',
            404
        );
    }

    $file = storage_download(
        storage_identity_bucket(),
        $path
    );

    // Token untuk memastikan dokumen yang diputuskan
    // sama dengan dokumen yang dilihat admin.

    $version = hash('sha256', json_encode([
        $path,
        $customer['identity_doc_type'],
        $customer['full_name']
    ], JSON_THROW_ON_ERROR));

} catch (Throwable $e) {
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

session_write_close();

while (ob_get_level() > 0) {
    ob_end_clean();
}

header('Content-Type: ' . $file['mime']);
header('Content-Length: ' . strlen($file['bytes']));
header('Content-Disposition: inline');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
header("Content-Security-Policy: default-src 'none'; sandbox");
header('Referrer-Policy: no-referrer');
header('X-Identity-Version: ' . $version);

echo $file['bytes'];
exit;
