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

if (isset($_SESSION['auth'])) {
    header('Cache-Control: private, no-store');
}

require_once __DIR__ . '/response.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/auth.php';


// Validate the authenticated account against the database.
$auth = $_SESSION['auth'] ?? null;

if (is_array($auth)) {
    $userId = filter_var(
        $auth['user_id'] ?? null,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );

    $role = $auth['role'] ?? null;

    $sessionFingerprint =
        $auth['password_fingerprint'] ?? '';

    $validSession = false;

    if (
        $userId !== false
        && $userId !== null
        && in_array(
            $role,
            ['customer', 'admin', 'owner'],
            true
        )
    ) {
        $stmt = $pdo->prepare(
            "SELECT password_hash
             FROM users
             WHERE user_id = :user_id
               AND role = :role"
        );

        $stmt->execute([
            'user_id' => $userId,
            'role' => $role
        ]);

        $currentHash = $stmt->fetchColumn();

        $validSession =
            is_string($currentHash)
            && $currentHash !== ''
            && is_string($sessionFingerprint)
            && hash_equals(
                hash('sha256', $currentHash),
                $sessionFingerprint
            );
    }

    if (!$validSession) {
        renew_auth_session();
    }
}