<?php
/**
 * Halaman Signup / Registrasi Customer - NovaPS
 *
 * Menangani registrasi customer baru dengan validasi lengkap:
 * - Email unik (cek database)
 * - Password strength (min 8 char, uppercase, lowercase, number, special)
 * - Konfirmasi password
 * - Nama lengkap & nomor telepon (opsional tapi validasi format)
 * - CSRF protection
 * - Rate limiting (max 3 registrasi per IP per jam)
 * - Auto-login setelah registrasi sukses (optional)
 *
 * Alur:
 * 1. Bootstrap app
 * 2. Jika sudah login -> redirect ke time-remaining.php
 * 3. Jika POST: validasi CSRF, rate limit, validasi input, insert ke DB
 * 4. Jika sukses: set session, redirect ke time-remaining.php (atau next param)
 * 5. Render form dengan error/success messages
 *
 * Keamanan:
 * - Password di-hash dengan bcrypt (cost 12) + HMAC + pepper sebelum simpan
 * - Email unique constraint di DB + check aplikasi
 * - CSRF token validation
 * - Rate limiting by IP (signup_attempts table)
 * - Input sanitization & validation (server-side + client-side)
 * - XSS prevention: semua output di-escape
 * - No SQL injection: prepared statements
 *
 * Database:
 * - Table: customers (customer_id, email, password_hash, full_name, phone, ktp_status, created_at, dll)
 * - Table: signup_attempts (id, ip_address, attempts, window_start, blocked_until)
 *
 * Dependensi:
 * - app/includes/bootstrap.php
 * - app/includes/auth.php: generate_csrf_token(), validate_csrf_token(), register_customer()
 * - app/includes/helpers.php: e(), redirect(), json_response()
 * - app/partials/auth-navbar.php: Navbar auth (tombol Login)
 * - app/partials/popup-assets.php: SweetAlert2
 * - assets/js/signup.js: Client-side validation, password strength meter
 *
 * @package NovaPS\Pages\Auth
 * @version 1.0
 */

declare(strict_types=1);

// 1. Load bootstrap aplikasi
require_once __DIR__ . '/../../app/includes/bootstrap.php';

// 2. Load fungsi auth
require_once __DIR__ . '/../../app/includes/auth.php';

// 3. Cek apakah sudah login
if (isset($_SESSION['auth']['role']) && $_SESSION['auth']['role'] === 'customer'
    && (int) ($_SESSION['auth']['user_id'] ?? 0) > 0) {
    header('Location: /pages/time-remaining.php');
    exit;
}

// 4. Inisialisasi variabel
$errors = [];
$formData = [
    'full_name' => '',
    'email' => '',
    'phone' => '',
];
$showSuccess = false;

// 5. Handle POST
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // 5a. Validasi CSRF
    if (!validate_csrf_token($_POST['csrf_token'] ?? '')) {
        $errors[] = 'Invalid request. Please refresh the page and try again.';
    } else {
        // 5b. Sanitasi & ambil input
        $formData['full_name'] = trim($_POST['full_name'] ?? '');
        $formData['email'] = strtolower(trim($_POST['email'] ?? ''));
        $formData['phone'] = trim($_POST['phone'] ?? '');
        $password = $_POST['password'] ?? '';
        $confirmPassword = $_POST['confirm_password'] ?? '';

        // 5c. Validasi server-side
        // Full Name
        if ($formData['full_name'] === '') {
            $errors['full_name'] = 'Full name is required.';
        } elseif (mb_strlen($formData['full_name']) > 100) {
            $errors['full_name'] = 'Full name must be 100 characters or less.';
        } elseif (!preg_match('/^[\p{L}\s\.\-\']+$/u', $formData['full_name'])) {
            $errors['full_name'] = 'Full name contains invalid characters.';
        }

        // Email
        if ($formData['email'] === '') {
            $errors['email'] = 'Email is required.';
        } elseif (!filter_var($formData['email'], FILTER_VALIDATE_EMAIL)) {
            $errors['email'] = 'Invalid email format.';
        } elseif (mb_strlen($formData['email']) > 255) {
            $errors['email'] = 'Email is too long.';
        }

        // Phone (opsional tapi jika diisi harus valid)
        if ($formData['phone'] !== '' && !preg_match('/^[\+]?[0-9\s\-\(\)]{8,20}$/', $formData['phone'])) {
            $errors['phone'] = 'Invalid phone number format.';
        }

        // Password
        if ($password === '') {
            $errors['password'] = 'Password is required.';
        } elseif (mb_strlen($password) < 8) {
            $errors['password'] = 'Password must be at least 8 characters.';
        } elseif (!preg_match('/[A-Z]/', $password)) {
            $errors['password'] = 'Password must contain at least one uppercase letter.';
        } elseif (!preg_match('/[a-z]/', $password)) {
            $errors['password'] = 'Password must contain at least one lowercase letter.';
        } elseif (!preg_match('/[0-9]/', $password)) {
            $errors['password'] = 'Password must contain at least one number.';
        } elseif (!preg_match('/[\W_]/', $password)) {
            $errors['password'] = 'Password must contain at least one special character.';
        }

        // Confirm Password
        if ($confirmPassword === '') {
            $errors['confirm_password'] = 'Please confirm your password.';
        } elseif ($password !== $confirmPassword) {
            $errors['confirm_password'] = 'Passwords do not match.';
        }

        // 5d. Jika validasi lolos, coba register
        if (empty($errors)) {
            try {
                // register_customer() handle: rate limit, email unique check, hash password, insert DB
                // Return: ['success' => bool, 'message' => string, 'customer_id' => int?, 'redirect' => string?]
                $result = register_customer(
                    $pdo,
                    $formData['email'],
                    $password,
                    $formData['full_name'],
                    $formData['phone'] ?: null
                );

                if ($result['success']) {
                    // Registrasi berhasil - set session & redirect
                    $_SESSION['auth'] = [
                        'user_id' => $result['customer_id'],
                        'role' => 'customer',
                        'email' => $formData['email'],
                        'name' => $formData['full_name'],
                    ];
                    // Regenerate session ID (security)
                    session_regenerate_id(true);

                    $next = $_GET['next'] ?? $result['redirect'] ?? '/pages/time-remaining.php';
                    if (str_starts_with($next, '/') && !str_starts_with($next, '//')) {
                        header('Location: ' . $next);
                    } else {
                        header('Location: /pages/time-remaining.php');
                    }
                    exit;
                } else {
                    // Error dari fungsi (email sudah terdaftar, rate limit, dll)
                    $errors['general'] = $result['message'] ?? 'Registration failed. Please try again.';
                }
            } catch (Throwable $e) {
                error_log('Signup Error: ' . $e->getMessage());
                $errors['general'] = 'An error occurred. Please try again later.';
            }
        }
    }
}

// 6. Generate CSRF token
$csrfToken = generate_csrf_token();

// 7. Variabel untuk navbar
$currentPage = 'signup';
$showOrderButton = false;
?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>Sign Up - NovaPS</title>
    <link rel="icon" type="image/svg+xml" href="/assets/img/favicon.svg">

    <!-- Preconnect Google Fonts -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&family=Poppins:wght@600;700&display=swap" rel="stylesheet">

    <!-- Tailwind CSS -->
    <link rel="stylesheet" href="<?= asset('/assets/css/tailwind.css') ?>">

    <!-- Session JS -->
    <script src="/assets/js/shared/session.js" data-require-login="/pages/login.php"></script>

    <!-- SweetAlert2 Assets -->
    <?php require __DIR__ . '/../../app/partials/popup-assets.php'; ?>

    <!-- Navbar JS -->
    <script src="<?= asset('/assets/js/shared/navbar.js') ?>" defer></script>

    <!-- Signup page JS (password strength, validation) -->
    <script src="<?= asset('/assets/js/signup.js') ?>" defer></script>
</head>

<body class="min-h-screen bg-slate-50 text-slate-800" data-logout-redirect="/index.php">

<!-- Auth Navbar (tombol Login) -->
<?php
$authPage = 'signup';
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

        <!-- Signup Card -->
        <div class="mt-6 bg-white rounded-2xl border border-slate-200 p-6 sm:p-8">

            <!-- Header -->
            <div class="text-center mb-8">
                <h1 class="font-display text-2xl sm:text-3xl font-bold text-slate-900">Create Account</h1>
                <p class="mt-2 text-slate-500">Join NovaPS and start renting PlayStation</p>
            </div>

            <!-- General Error -->
            <?php if (!empty($errors['general'])): ?>
                <div class="mb-6 p-4 rounded-lg bg-red-50 border border-red-200" role="alert" aria-live="polite">
                    <p class="text-sm text-red-700"><?= htmlspecialchars($errors['general'], ENT_QUOTES, 'UTF-8') ?></p>
                </div>
            <?php endif; ?>

            <!-- Success Message (dari redirect) -->
            <?php if (isset($_GET['success'])): ?>
                <div class="mb-6 p-4 rounded-lg bg-green-50 border border-green-200" role="status" aria-live="polite">
                    <p class="text-sm text-green-700"><?= htmlspecialchars($_GET['success'], ENT_QUOTES, 'UTF-8') ?></p>
                </div>
            <?php endif; ?>

            <!-- Signup Form -->
            <form id="signup-form" method="POST" action="" novalidate class="space-y-5">

                <!-- CSRF Token -->
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="next" value="<?= htmlspecialchars($_GET['next'] ?? '', ENT_QUOTES, 'UTF-8') ?>">

                <!-- Full Name -->
                <div>
                    <label for="full_name" class="block text-sm font-medium text-slate-700 mb-1">Full Name</label>
                    <input
                        type="text"
                        id="full_name"
                        name="full_name"
                        required
                        autocomplete="name"
                        maxlength="100"
                        class="w-full rounded-lg border border-slate-300 px-4 py-2.5 text-slate-900 placeholder-slate-400 focus:border-cyan-500 focus:ring-2 focus:ring-cyan-500/20 transition <?= !empty($errors['full_name']) ? 'border-red-500 focus:border-red-500' : '' ?>"
                        value="<?= htmlspecialchars($formData['full_name'], ENT_QUOTES, 'UTF-8') ?>"
                        aria-describedby="full_name-error"
                        aria-invalid="<?= !empty($errors['full_name']) ? 'true' : 'false' ?>"
                    >
                    <?php if (!empty($errors['full_name'])): ?>
                        <p id="full_name-error" class="mt-1 text-sm text-red-600" aria-live="polite"><?= htmlspecialchars($errors['full_name'], ENT_QUOTES, 'UTF-8') ?></p>
                    <?php else: ?>
                        <p id="full_name-error" class="mt-1 text-sm text-red-600 hidden" aria-live="polite"></p>
                    <?php endif; ?>
                </div>

                <!-- Email -->
                <div>
                    <label for="email" class="block text-sm font-medium text-slate-700 mb-1">Email Address</label>
                    <input
                        type="email"
                        id="email"
                        name="email"
                        required
                        autocomplete="email"
                        maxlength="255"
                        class="w-full rounded-lg border border-slate-300 px-4 py-2.5 text-slate-900 placeholder-slate-400 focus:border-cyan-500 focus:ring-2 focus:ring-cyan-500/20 transition <?= !empty($errors['email']) ? 'border-red-500 focus:border-red-500' : '' ?>"
                        value="<?= htmlspecialchars($formData['email'], ENT_QUOTES, 'UTF-8') ?>"
                        aria-describedby="email-error"
                        aria-invalid="<?= !empty($errors['email']) ? 'true' : 'false' ?>"
                    >
                    <?php if (!empty($errors['email'])): ?>
                        <p id="email-error" class="mt-1 text-sm text-red-600" aria-live="polite"><?= htmlspecialchars($errors['email'], ENT_QUOTES, 'UTF-8') ?></p>
                    <?php else: ?>
                        <p id="email-error" class="mt-1 text-sm text-red-600 hidden" aria-live="polite"></p>
                    <?php endif; ?>
                </div>

                <!-- Phone (Optional) -->
                <div>
                    <label for="phone" class="block text-sm font-medium text-slate-700 mb-1">Phone Number <span class="text-slate-400">(optional)</span></label>
                    <input
                        type="tel"
                        id="phone"
                        name="phone"
                        autocomplete="tel"
                        maxlength="20"
                        class="w-full rounded-lg border border-slate-300 px-4 py-2.5 text-slate-900 placeholder-slate-400 focus:border-cyan-500 focus:ring-2 focus:ring-cyan-500/20 transition <?= !empty($errors['phone']) ? 'border-red-500 focus:border-red-500' : '' ?>"
                        value="<?= htmlspecialchars($formData['phone'], ENT_QUOTES, 'UTF-8') ?>"
                        aria-describedby="phone-error"
                        aria-invalid="<?= !empty($errors['phone']) ? 'true' : 'false' ?>"
                    >
                    <?php if (!empty($errors['phone'])): ?>
                        <p id="phone-error" class="mt-1 text-sm text-red-600" aria-live="polite"><?= htmlspecialchars($errors['phone'], ENT_QUOTES, 'UTF-8') ?></p>
                    <?php else: ?>
                        <p id="phone-error" class="mt-1 text-sm text-red-600 hidden" aria-live="polite"></p>
                    <?php endif; ?>
                </div>

                <!-- Password -->
                <div>
                    <label for="password" class="block text-sm font-medium text-slate-700 mb-1">Password</label>
                    <div class="relative">
                        <input
                            type="password"
                            id="password"
                            name="password"
                            required
                            autocomplete="new-password"
                            class="w-full rounded-lg border border-slate-300 px-4 py-2.5 text-slate-900 placeholder-slate-400 focus:border-cyan-500 focus:ring-2 focus:ring-cyan-500/20 transition pr-12 <?= !empty($errors['password']) ? 'border-red-500 focus:border-red-500' : '' ?>"
                            aria-describedby="password-error password-hint"
                            aria-invalid="<?= !empty($errors['password']) ? 'true' : 'false' ?>"
                        >
                        <!-- Toggle Visibility -->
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
                    <!-- Password Strength Meter (JS) -->
                    <div id="password-strength" class="mt-2 h-1.5 bg-slate-200 rounded-full overflow-hidden" aria-hidden="true">
                        <div id="password-strength-bar" class="h-full w-0 bg-red-500 transition-all duration-300"></div>
                    </div>
                    <p id="password-hint" class="mt-1 text-xs text-slate-500">Min 8 chars: uppercase, lowercase, number, special</p>
                    <?php if (!empty($errors['password'])): ?>
                        <p id="password-error" class="mt-1 text-sm text-red-600" aria-live="polite"><?= htmlspecialchars($errors['password'], ENT_QUOTES, 'UTF-8') ?></p>
                    <?php else: ?>
                        <p id="password-error" class="mt-1 text-sm text-red-600 hidden" aria-live="polite"></p>
                    <?php endif; ?>
                </div>

                <!-- Confirm Password -->
                <div>
                    <label for="confirm_password" class="block text-sm font-medium text-slate-700 mb-1">Confirm Password</label>
                    <div class="relative">
                        <input
                            type="password"
                            id="confirm_password"
                            name="confirm_password"
                            required
                            autocomplete="new-password"
                            class="w-full rounded-lg border border-slate-300 px-4 py-2.5 text-slate-900 placeholder-slate-400 focus:border-cyan-500 focus:ring-2 focus:ring-cyan-500/20 transition pr-12 <?= !empty($errors['confirm_password']) ? 'border-red-500 focus:border-red-500' : '' ?>"
                            aria-describedby="confirm_password-error"
                            aria-invalid="<?= !empty($errors['confirm_password']) ? 'true' : 'false' ?>"
                        >
                        <button
                            type="button"
                            id="toggle-confirm-password"
                            class="absolute right-3 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600"
                            aria-label="Toggle confirm password visibility"
                            aria-pressed="false"
                        >
                            <svg id="eye-open-2" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/>
                                <circle cx="12" cy="12" r="3"/>
                            </svg>
                            <svg id="eye-closed-2" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" class="hidden">
                                <path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"/>
                                <line x1="1" y1="1" x2="23" y2="23"/>
                            </svg>
                        </button>
                    </div>
                    <?php if (!empty($errors['confirm_password'])): ?>
                        <p id="confirm_password-error" class="mt-1 text-sm text-red-600" aria-live="polite"><?= htmlspecialchars($errors['confirm_password'], ENT_QUOTES, 'UTF-8') ?></p>
                    <?php else: ?>
                        <p id="confirm_password-error" class="mt-1 text-sm text-red-600 hidden" aria-live="polite"></p>
                    <?php endif; ?>
                </div>

                <!-- Submit Button -->
                <button
                    type="submit"
                    id="signup-submit"
                    class="btn btn-cyan w-full py-3 text-lg font-semibold"
                >
                    <span class="btn-text">Create Account</span>
                    <span class="btn-loading hidden" aria-hidden="true">Creating...</span>
                </button>
            </form>

            <!-- Divider -->
            <div class="mt-6 relative">
                <div class="absolute inset-0 flex items-center">
                    <div class="w-full border-t border-slate-200"></div>
                </div>
                <div class="relative flex justify-center text-sm">
                    <span class="px-2 bg-white text-slate-400">Already have an account?</span>
                </div>
            </div>

            <!-- Login Link -->
            <p class="mt-6 text-center text-slate-600">
                <a href="/pages/login.php<?= $_GET['next'] ? '?next=' . urlencode($_GET['next']) : '' ?>" class="font-semibold text-cyan-600 hover:text-cyan-700">Sign in</a>
            </p>
        </div>
    </div>
</main>

</body>
</html>