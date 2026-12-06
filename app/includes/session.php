<?php
declare(strict_types=1);

//Determine the session context from executed PHP script
function resolve_session_context(): string
{
    $script = realpath($_SERVER['SCRIPT_FILENAME'] ?? '');

    if ($script === false) {
        throw new RuntimeException('Unable to resolve session context');
    }

    $script = str_replace('\\', '/', $script);

    $publicPath = realpath(BASE_PATH . '/public');

    if ($publicPath === false) {
        throw new RuntimeException('Public directory not found');
    }

    $publicPath = str_replace('\\', '/', $publicPath);

    $adminPagePath = $publicPath . '/admin/';
    $adminApiPath = $publicPath . '/api/admin/';

    if (str_starts_with($script, $adminApiPath) || str_starts_with($script, $adminApiPath)) {
        return 'admin';
    }

    return 'customer';
}

//Start an independent customer or admin session
function start_app_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    $context = resolve_session_context();

    $sessionName = $context === 'admin' ? 'novaps_admin' : 'novaps_customer';

    $sessionLifeTime = (int) env('SESSION_LIFETIME', 28800);

    $appEnv = env('APP_ENV', 'local');
    $isSecure = ($appEnv !== 'local');

    ini_set('session.gc_maxlifetime', (string) $sessionLifeTime);

    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_trans_sid', '0');
    
    session_name($sessionName);

    session_set_cookie_params([
        'lifetime' => $sessionLifeTime,
        'path' => '/',
        'secure' => $isSecure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    if (!session_start()) {
        throw new RuntimeException('Unable to start session.');
    }

    //Defense in depth: reject authentication. Belonging to a different session context
    $storedContext = $_SESSION['_context'] ?? null;

    $auth = $_SESSION['auth'] ?? null;

    $allowedRoles = $context === 'admin' ? ['admin', 'owner'] : ['customer'];

    $validAuth = $auth === null || (
        is_array($auth) && in_array($auth['roles'] ?? null, $allowedRoles, true)
            && (int) ($auth['user_id'] ?? 0) > 0
    );

    if (($storedContext !== $context && $_SESSION !== []) || !$validAuth) {
        //Jangan menghapus session milik konteks lain
        session_abort();

        unset($_COOKIE[$sessionName]);
        session_id('');

        if (!session_start()) {
            throw new RuntimeException('Unable to initialize session');
        }

        $_SESSION = [];
    }

    $_SESSION['_context'] = $context;
}

function renew_auth_session(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        throw new RuntimeException('Session is not active');
    }

    $context = resolve_session_context();

    if (!session_regenerate_id(true)) {
        throw new RuntimeException('Unable to regenerate session ID');
    }

    $_SESSION = ['_context' => $context];
}