<?php
/**
 * Halaman Login Customer - NovaPS
 *
 * Menangani autentikasi customer dengan email & password.
 * Fitur:
 * - Form login dengan validasi client-side & server-side
 * - Remember me (extended session cookie)
 * - Link ke signup & forgot password
 * - Redirect ke halaman sebelumnya (via ?next=) atau time-remaining.php
 * - Rate limiting via login_attempts table (5 attempts per 15 menit per IP)
 * - Session regeneration setelah login sukses (prevent session fixation)
 *
 * Alur:
 * 1. Bootstrap app (session, DB, helpers, CORS)
 * 2. Jika sudah login (role customer) -> redirect ke time-remaining.php
 * 3. Jika POST: validasi CSRF, cek rate limit, verifikasi password, set session
 * 4. Render form login dengan error/success message
 *
 * Keamanan:
 * - Password di-hash dengan bcrypt (cost 12) + HMAC + pepper (di DB)
 * - Verifikasi via password_verify() (constant-time)
 * - CSRF token validation pada POST
 * - Rate limiting by IP (login_attempts table)
 * - Session ID regeneration setelah login
 * - HttpOnly, Secure, SameSite=Lax cookies
 * - Semua output di-escape (XSS prevention)
 * - No user enumeration (generic error message)
 *
 * Database:
 * - Table: customers (customer_id, email, password_hash, full_name, phone, ktp_status, dll)
 * - Table: login_attempts (id, ip_address, attempts, window_start, blocked_until)
 *
 * Dependensi:
 * - app/includes/bootstrap.php: Inisialisasi app
 * - app/includes/auth.php: generate_csrf_token(), validate_csrf_token(), login_customer()
 * - app/includes/helpers.php: e(), redirect(), json_response(), dll
 * - app/partials/auth-navbar.php: Navbar auth (tombol Sign Up)
 * - app/partials/popup-assets.php: SweetAlert2
 * - assets/js/login.js: Client-side validation, form handling
 *
 * @package NovaPS\Pages\Auth
 * @version 1.0
 */

declare(strict_types=1);

// 1. Load bootstrap aplikasi
require_once __DIR__ . '/../../app/includes/bootstrap.php';

// 2. Load fungsi auth (login_customer, generate_csrf_token, validate_csrf_token)
require_once __DIR__ . '/../../app/includes/auth.php';

// 3. Cek apakah user sudah login sebagai customer
// Jika ya, redirect ke halaman tujuan atau time-remaining.php
if (isset($_SESSION['auth']['role']) && $_SESSION['auth']['role'] === 'customer'
    && (int) ($_SESSION['auth']['user_id'] ?? 0) > 0) {

    $next = $_GET['next'] ?? '/pages/time-remaining.php';
    // Validasi redirect URL (hanya internal path, no external)
    if (str_starts_with($next, '/') && !str_starts_with($next, '//')) {
        header('Location: ' . $next);
    } else {
        header('Location: /pages/time-remaining.php');
    }
    exit;
}

// 4. Inisialisasi variabel
$errors = [];
$email = '';
$remember = false;
$showSuccess = false;

// 5. Handle POST request (form submit)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // 5a. Validasi CSRF token
    if (!validate_csrf_token($_POST['csrf_token'] ?? '')) {
        $errors[] = 'Invalid request. Please refresh the page and try again.';
    } else {
        // 5b. Sanitasi input
        $email = trim($_POST['email'] ?? '');
        $password = $_POST['password'] ?? '';
        $remember = isset($_POST['remember']);

        // 5c. Validasi basic
        if ($email === '') {
            $errors[] = 'Email is required.';
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Invalid email format.';
        }

        if ($password === '') {
            $errors[] = 'Password is required.';
        }

        // 5d. Jika validasi lolos, coba login
        if (empty($errors)) {
            try {
                // login_customer() handle: rate limit check, password verify, session set
                // Return: ['success' => bool, 'message' => string, 'redirect' => string?]
                $result = login_customer($pdo, $email, $password, $remember);

                if ($result['success']) {
                    // Login berhasil - redirect
                    $next = $_GET['next'] ?? $result['redirect'] ?? '/pages/time-remaining.php';
                    if (str_starts_with($next, '/') && !str_starts_with($next, '//')) {
                        header('Location: ' . $next);
                    } else {
                        header('Location: /pages/time-remaining.php');
                    }
                    exit;
                } else {
                    // Login gagal - tampilkan error generic (no user enumeration)
                    $errors[] = $result['message'] ?? 'Invalid email or password.';
                }
            } catch (Throwable $e) {
                error_log('Login Error: ' . $e->getMessage());
                $errors[] = 'An error occurred. Please try again later.';
            }
        }
    }
}

// 6. Generate CSRF token untuk form
$csrfToken = generate_csrf_token();

// 7. Variabel untuk partial navbar
$currentPage = 'login';
$showOrderButton = false;
?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>Login - NovaPS</title>
    <link rel="icon" type="image/svg+xml" href="/assets/img/favicon.svg">

    <!-- Preconnect Google Fonts -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&family=Poppins:wght@600;700&display=swap" rel="stylesheet">

    <!-- Tailwind CSS -->
    <link rel="stylesheet" href="<?= asset('/assets/css/tailwind.css') ?>">

    <!-- Session JS (cek login status, dll) -->
    <script src="/assets/js/shared/session.js" data-require-login="/pages/login.php"></script>

    <!-- SweetAlert2 Assets -->
    <?php require __DIR__ . '/../../app/partials/popup-assets.php'; ?>

    <!-- Navbar JS -->
    <script src="<?= asset('/assets/js/shared/navbar.js') ?>" defer></script>

    <!-- Login page JS -->
    <script src="<?= asset('/assets/js/login.js') ?>" defer></script>
</head>

<body class="min-h-screen bg-slate-50 text-slate-800" data-logout-redirect="/index.php">

<!-- Auth Navbar (tombol Sign Up) -->
<?php
$authPage = 'login';
require __DIR__ . '/../../app/partials/auth-navbar.php';
?>

<main class="wrap py-10 sm:py-16 flex items-center min-h-[calc(100vh-68px)]">
    <div class="w-full max-w-md mx-auto">

        <!-- Back Button -->
        <?php
        $backUrl = '/index.php';
        $backText = 'Back to Home';
        require __DIR__ . '/../../app/partials/back-button.php';
        ?>

        <!-- Login Card -->
        <div class="mt-6 bg-white rounded-2xl border border-slate-200 p-6 sm:p-8">

            <!-- Header -->
            <div class="text-center mb-8">
                <h1 class="font-display text-2xl sm:text-3xl font-bold text-slate-900">Welcome Back</h1>
                <p class="mt-2 text-slate-500">Sign in to your NovaPS account</p>
            </div>

            <!-- Error Messages -->
            <?php if (!empty($errors)): ?>
                <div class="mb-6 p-4 rounded-lg bg-red-50 border border-red-200" role="alert" aria-live="polite">
                    <ul class="text-sm text-red-700 space-y-1">
                        <?php foreach ($errors as $error): ?>
                            <li class="flex items-start gap-2">
                                <span aria-hidden="true">✕</span>
                                <span><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <!-- Success Message (dari redirect after signup/forgot password) -->
            <?php if (isset($_GET['success'])): ?>
                <div class="mb-6 p-4 rounded-lg bg-green-50 border border-green-200" role="status" aria-live="polite">
                    <p class="text-sm text-green-700">
                        <?= htmlspecialchars($_GET['success'], ENT_QUOTES, 'UTF-8') ?>
                    </p>
                </div>
            <?php endif; ?>

            <!-- Login Form -->
            <form id="login-form" method="POST" action="" novalidate class="space-y-5">

                <!-- CSRF Token -->
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">

                <!-- Redirect Target -->
                <input type="hidden" name="next" value="<?= htmlspecialchars($_GET['next'] ?? '', ENT_QUOTES, 'UTF-8') ?>">

                <!-- Email Field -->
                <div>
                    <label for="email" class="block text-sm font-medium text-slate-700 mb-1">Email Address</label>
                    <input
                        type="email"
                        id="email"
                        name="email"
                        required
                        autocomplete="email"
                        maxlength="255"
                        class="w-full rounded-lg border border-slate-300 px-4 py-2.5 text-slate-900 placeholder-slate-400 focus:border-cyan-500 focus:ring-2 focus:ring-cyan-500/20 transition"
                        value="<?= htmlspecialchars($email, ENT_QUOTES, 'UTF-8') ?>"
                        aria-describedby="email-error"
                    >
                    <p id="email-error" class="mt-1 text-sm text-red-600 hidden" aria-live="polite"></p>
                </div>

                <!-- Password Field -->
                <div>
                    <div class="flex items-center justify-between mb-1">
                        <label for="password" class="block text-sm font-medium text-slate-700">Password</label>
                        <a href="/pages/forgot-password.php" class="text-sm text-cyan-600 hover:text-cyan-700 font-medium">Forgot password?</a>
                    </div>
                    <div class="relative">
                        <input
                            type="password"
                            id="password"
                            name="password"
                            required
                            autocomplete="current-password"
                            class="w-full rounded-lg border border-slate-300 px-4 py-2.5 text-slate-900 placeholder-slate-400 focus:border-cyan-500 focus:ring-2 focus:ring-cyan-500/20 transition pr-12"
                            aria-describedby="password-error"
                        >
                        <!-- Toggle Password Visibility -->
                        <button
                            type="button"
                            id="toggle-password"
                            class="absolute right-3 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600"
                            aria-label="Toggle password visibility"
                            aria-pressed="false"
                        >
                            <svg id="eye-open" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/>
                                <circle cx="12" cy="12" r="3"/>
                            </svg>
                            <svg id="eye-closed" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" class="hidden">
                                <path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"/>
                                <line x1="1" y1="1" x2="23" y2="23"/>
                            </svg>
                        </button>
                    </div>
                    <p id="password-error" class="mt-1 text-sm text-red-600 hidden" aria-live="polite"></p>
                </div>

                <!-- Remember Me & Submit -->
                <div class="flex items-center justify-between">
                    <label class="flex items-center gap-2 cursor-pointer">
                        <input
                            type="checkbox"
                            id="remember"
                            name="remember"
                            class="w-4 h-4 rounded border-slate-300 text-cyan-600 focus:ring-cyan-500 focus:ring-2"
                            <?= $remember ? 'checked' : '' ?>
                        >
                        <span class="text-sm text-slate-700">Remember me</span>
                    </label>
                </div>

                <!-- Submit Button -->
                <button
                    type="submit"
                    id="login-submit"
                    class="btn btn-cyan w-full py-3 text-lg font-semibold"
                >
                    <span class="btn-text">Sign In</span>
                    <span class="btn-loading hidden" aria-hidden="true">Signing in...</span>
                </button>
            </form>

            <!-- Divider -->
            <div class="mt-6 relative">
                <div class="absolute inset-0 flex items-center">
                    <div class="w-full border-t border-slate-200"></div>
                </div>
                <div class="relative flex justify-center text-sm">
                    <span class="px-2 bg-white text-slate-400">Or</span>
                </div>
            </div>

            <!-- Sign Up Link -->
            <p class="mt-6 text-center text-slate-600">
                Don't have an account?
                <a href="/pages/signup.php" class="font-semibold text-cyan-600 hover:text-cyan-700">Sign up</a>
            </p>
        </div>
    </div>
</main>

</body>
</html>