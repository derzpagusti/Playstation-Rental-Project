<?php

require_once __DIR__ . '/../config/env.php';
loadEnv(dirname(__DIR__, 2) . '/.env');

$appDebug = filter_var(env('APP_DEBUG', false), FILTER_VALIDATE_BOOLEAN);
ini_set('display_errors', $appDebug ? '1' : '0');
ini_set('display_startup_errors', $appDebug ? '1' : '0');

define('BASE_PATH', dirname(__DIR__, 2));

require_once __DIR__ . '/assets.php';

$allowedOriginStr = env('CORS_ALLOWED_ORIGINS', '');

$allowedOrigins = array_map('trim', explode(',', $allowedOriginStr));
$httpOrigin = $_SERVER['HTTP_ORIGIN'] ?? '';

if ($httpOrigin !== '' && in_array($httpOrigin, $allowedOrigins, true)) {
    header("Access-Control-Allow-Origin: $httpOrigin");
    header("Access-Control-Allow-Credentials: true");
    header("Access-Control-Allow-Headers: Content-Type");
    header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
    header("Vary: Origin");
}

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

require_once __DIR__ . '/session.php';

start_app_session();

require_once __DIR__ . '/response.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/auth.php';


$customerAuth = $_SESSION['auth'] ?? null;

if (
    is_array($customerAuth) &&
    ($customerAuth['role'] ?? null) === 'customer'
) {
    $stmt = $pdo->prepare(
        "SELECT password_hash
         FROM users
         WHERE user_id = :user_id
           AND role = 'customer'"
    );

    $stmt->execute([
        'user_id' => (int) $customerAuth['user_id']
    ]);

    $currentHash = $stmt->fetchColumn();

    $sessionFingerprint =
        $customerAuth['password_fingerprint'] ?? '';

    if (
        !is_string($currentHash) ||
        !is_string($sessionFingerprint) ||
        !hash_equals(
            hash('sha256', $currentHash),
            $sessionFingerprint
        )
    ) {
        unset(
            $_SESSION['auth'],
            $_SESSION['password_csrf']
        );

        session_regenerate_id(true);
    }
}
