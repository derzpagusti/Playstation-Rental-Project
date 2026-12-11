<?php
/**
 * @file auth.php
 * @description Dokumentasi inline untuk file auth.php
 * 
 * Catatan: Kode asli dipertahankan 100%, hanya ditambahkan dokumentasi komentar inline.
 * @author NovaPS Team
 * @version 1.0.0
 */

declare(strict_types=1);

/**
 * Require an authenticated API request.
 */
function require_login(array $roles = []): array
{
    $auth = $_SESSION['auth'] ?? null;

    if (!is_array($auth)) {
        json_error('UNAUTHORIZED', 'Silakan login terlebih dahulu', 401);
    }

    $userId = filter_var(
        $auth['user_id'] ?? null,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );

    $role = $auth['role'] ?? null;

    if ($userId === false || $userId === null || !in_array(
            $role,
            ['customer', 'admin', 'owner'],
            true
        )
    ) {
        json_error('UNAUTHORIZED', 'Session tidak valid',401);
    }

    if ($roles !== [] && !in_array($role, $roles, true)) {
        json_error('FORBIDDEN', 'Anda tidak memiliki hak akses',403);
    }

    return $auth;
}

/**
 * Require an authenticated customer page.
 */
function require_customer_page(): array
{
    $auth = $_SESSION['auth'] ?? null;

    if (!is_array($auth) || ($auth['role'] ?? null) !== 'customer' || (int) ($auth['user_id'] ?? 0) < 1) {
        header('Location: /pages/login.php');
        exit;
    }

    return $auth;
}