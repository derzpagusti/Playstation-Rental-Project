<?php
declare(strict_types=1);

require __DIR__ . '/../../../app/includes/bootstrap.php';

header('Cache-Control: private, no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    json_error('METHOD_NOT_ALLOWED', 'Gunakan metode GET', 405);
}

$auth = require_login(['admin', 'owner']);

json_response([
    'success' => true,
    'data' => [
        'user_id' => (int) $auth['user_id'],
        'full_name' => $auth['full_name'],
        'role' => $auth['role']
    ]
]);