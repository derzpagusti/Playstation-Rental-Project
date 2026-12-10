<?php
/**
 * Halaman Forgot Password / Reset Password / Recovery PIN - NovaPS
 *
 * Halaman multi-step untuk recovery akun:
 * Step 1: Forgot Password - Input email, kirim reset link (atau generate PIN)
 * Step 2: Verify PIN - Input 6-digit PIN yang dikirim ke email
 * Step 3: Reset Password - Set password baru (dengan validasi strength)
 *
 * Fitur Recovery PIN System:
 * - Generate 6-digit PIN cryptographically secure (random_int)
 * - PIN hash di database (bcrypt cost 12) + expiry (15 menit)
 * - Rate limiting: max 3 request per jam per email/IP
 * - Attempt limiting: max 5 verifikasi salah per PIN
 * - One-time use: PIN dihapus setelah berhasil digunakan
 * - Secure: tidak expose apakah email terdaftar (generic message)
 *
 * Alur:
 * 1. Bootstrap app
 * 2. Tentukan step dari parameter ?step= (1, 2, 3) atau default 1
 * 3. Handle POST per step dengan validasi CSRF
 * 4. Render form sesuai step
 *
 * Keamanan:
 * - PIN di-hash dengan bcrypt (cost 12) sebelum simpan
 * - PIN expiry 15 menit (created_at + INTERVAL '15 minutes')
 * - Rate limiting di DB (recovery_attempts table)
 * - CSRF protection setiap form
 * - Generic error messages (no email enumeration)
 * - Session tidak dihapus saat request reset (hanya saat reset sukses)
 * - Password baru divalidasi strength sama seperti signup
 *
 * Database:
 * - Table: customers (customer_id, email, password_hash, dll)
 * - Table: recovery_pins (pin_id, customer_id, pin_hash, expires_at, attempts, used_at, created_at)
 * - Table: recovery_attempts (id, ip_address, email, attempts, window_start, blocked_until)
 *
 * Dependensi:
 * - app/includes/bootstrap.php
 * - app/includes/auth.php: generate_csrf_token(), validate_csrf_token()
 * - app/includes/recovery.php:
 *     - request_password_reset() - Step 1: generate & kirim PIN
 *     - verify_recovery_pin() - Step 2: verifikasi PIN
 *     - reset_password_with_pin() - Step 3: update password
 *     - get_recovery_status() - cek status PIN
 * - app/includes/helpers.php: e(), redirect()
 * - app/partials/auth-navbar.php: Navbar auth
 * - app/partials/popup-assets.php: SweetAlert2
 * - assets/js/forgot-password.js: Step navigation, PIN input handling, validation
 *
 * @package NovaPS\Pages\Auth
 * @version 1.0
 */

declare(strict_types=1);

// 1. Load bootstrap aplikasi
require_once __DIR__ . '/../../app/includes/bootstrap.php';

// 2. Load fungsi auth & recovery
require_once __DIR__ . '/../../app/includes/auth.php';
require_once __DIR__ . '/../../app/includes/recovery.php';

// 3. Cek apakah sudah login -> redirect
if (isset($_SESSION['auth']['role']) && $_SESSION['auth']['role'] === 'customer'
    && (int) ($_SESSION['auth']['user_id'] ?? 0) > 0) {
    header('Location: /pages/time-remaining.php');
    exit;
}

// 4. Tentukan step (1, 2, atau 3)
$step = isset($_GET['step']) ? (int) $_GET['step'] : 1;
$step = max(1, min(3, $step)); // Clamp 1-3

// 5. Variabel untuk form
$errors = [];
$formData = [
    'email' => '',
    'pin' => '',
    'password' => '',
    'confirm_password' => '',
];
$emailForStep2 = ''; // Email yang dikirim ke step 2 (dari hidden input)
$pinVerified = false; // Flag apakah PIN sudah verified (untuk step 3)

// 6. Handle POST request
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postStep = isset($_POST['step']) ? (int) $_POST['step'] : 1;

    // Validasi CSRF untuk semua step
    if (!validate_csrf_token($_POST['csrf_token'] ?? '')) {
        $errors['general'] = 'Invalid request. Please refresh the page and try again.';
    } else {
        // === STEP 1: Request Reset (Kirim PIN ke Email) ===
        if ($postStep === 1) {
            $formData['email'] = strtolower(trim($_POST['email'] ?? ''));

            if ($formData['email'] === '') {
                $errors['email'] = 'Email is required.';
            } elseif (!filter_var($formData['email'], FILTER_VALIDATE_EMAIL)) {
                $errors['email'] = 'Invalid email format.';
            }

            if (empty($errors)) {
                try {
                    // request_password_reset() handle: rate limit, generate PIN, kirim email
                    // Return: ['success' => bool, 'message' => string, 'email_sent' => bool]
                    // Note: Selalu return success=true (generic message) tapi email_sent=true jika email terdaftar
                    $result = request_password_reset($pdo, $formData['email']);

                    if ($result['success']) {
                        // Redirect ke step 2 dengan email di query string (atau session)
                        // Untuk keamanan, simpan email di session sementara
                        $_SESSION['reset_email'] = $formData['email'];
                        header('Location: /pages/forgot-password.php?step=2&sent=1');
                        exit;
                    } else {
                        $errors['general'] = $result['message'] ?? 'Failed to process request.';
                    }
                } catch (Throwable $e) {
                    error_log('Forgot Password Step 1 Error: ' . $e->getMessage());
                    $errors['general'] = 'An error occurred. Please try again later.';
                }
            }
        }

        // === STEP 2: Verify PIN ===
        elseif ($postStep === 2) {
            $emailForStep2 = strtolower(trim($_POST['email'] ?? ''));
            $formData['pin'] = trim($_POST['pin'] ?? '');

            // Validasi PIN format (6 digit angka)
            if ($formData['pin'] === '') {
                $errors['pin'] = 'PIN is required.';
            } elseif (!preg_match('/^\d{6}$/', $formData['pin'])) {
                $errors['pin'] = 'PIN must be 6 digits.';
            }

            if (empty($errors)) {
                try {
                    // verify_recovery_pin() cek PIN hash, expiry, attempts
                    // Return: ['success' => bool, 'message' => string, 'customer_id' => int?]
                    $result = verify_recovery_pin($pdo, $emailForStep2, $formData['pin']);

                    if ($result['success']) {
                        // PIN valid - simpan customer_id di session untuk step 3
                        $_SESSION['reset_customer_id'] = $result['customer_id'];
                        $_SESSION['reset_pin_verified'] = true;
                        header('Location: /pages/forgot-password.php?step=3');
                        exit;
                    } else {
                        $errors['pin'] = $result['message'] ?? 'Invalid or expired PIN.';
                    }
                } catch (Throwable $e) {
                    error_log('Forgot Password Step 2 Error: ' . $e->getMessage());
                    $errors['general'] = 'An error occurred. Please try again later.';
                }
            }
        }

        // === STEP 3: Reset Password ===
        elseif ($postStep === 3) {
            // Cek apakah PIN sudah verified (via session)
            if (empty($_SESSION['reset_pin_verified']) || empty($_SESSION['reset_customer_id'])) {
                // Belum verifikasi PIN, redirect ke step 1
                header('Location: /pages/forgot-password.php?step=1');
                exit;
            }

            $formData['password'] = $_POST['password'] ?? '';
            $formData['confirm_password'] = $_POST['confirm_password'] ?? '';

            // Validasi password strength (sama seperti signup)
            if ($formData['password'] === '') {
                $errors['password'] = 'Password is required.';
            } elseif (mb_strlen($formData['password']) < 8) {
                $errors['password'] = 'Password must be at least 8 characters.';
            } elseif (!preg_match('/[A-Z]/', $formData['password'])) {
                $errors['password'] = 'Password must contain at least one uppercase letter.';
            } elseif (!preg_match('/[a-z]/', $formData['password'])) {
                $errors['password'] = 'Password must contain at least one lowercase letter.';
            } elseif (!preg_match('/[0-9]/', $formData['password'])) {
                $errors['password'] = 'Password must contain at least one number.';
            } elseif (!preg_match('/[\W_]/', $formData['password'])) {
                $errors['password'] = 'Password must contain at least one special character.';
            }

            if ($formData['confirm_password'] === '') {
                $errors['confirm_password'] = 'Please confirm your password.';
            } elseif ($formData['password'] !== $formData['confirm_password']) {
                $errors['confirm_password'] = 'Passwords do not match.';
            }

            if (empty($errors)) {
                try {
                    // reset_password_with_pin() update password hash di DB, hapus PIN
                    // Return: ['success' => bool, 'message' => string]
                    $result = reset_password_with_pin(
                        $pdo,
                        (int) $_SESSION['reset_customer_id'],
                        $formData['password']
                    );

                    if ($result['success']) {
                        // Reset sukses - clear session data
                        unset($_SESSION['reset_email']);
                        unset($_SESSION['reset_customer_id']);
                        unset($_SESSION['reset_pin_verified']);

                        // Redirect ke login dengan success message
                        header('Location: /pages/login.php?success=' . urlencode('Password has been reset. Please sign in with your new password.'));
                        exit;
                    } else {
                        $errors['general'] = $result['message'] ?? 'Failed to reset password.';
                    }
                } catch (Throwable $e) {
                    error_log('Forgot Password Step 3 Error: ' . $e->getMessage());
                    $errors['general'] = 'An error occurred. Please try again later.';
                }
            }
        }
    }
}

// 7. Handle GET parameter untuk step 2 (email sent confirmation)
$showSentMessage = isset($_GET['sent']) && $_GET['sent'] === '1';

// 8. Untuk step 2 & 3, ambil email dari session (jika ada)
if ($step >= 2) {
    $emailForStep2 = $_SESSION['reset_email'] ?? '';

    // Jika step 3 tapi belum verify PIN, redirect ke step 2
    if ($step === 3 && (empty($_SESSION['reset_pin_verified']) || empty($_SESSION['reset_customer_id']))) {
        header('Location: /pages/forgot-password.php?step=2');
        exit;
    }
}

// 9. Generate CSRF token
$csrfToken = generate_csrf_token();

// 10. Variabel untuk navbar
$currentPage = 'login'; // Gunakan navbar login style
$showOrderButton = false;
?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>Reset Password - NovaPS</title>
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

    <!-- Forgot Password JS (step navigation, PIN inputs, validation) -->
    <script src="<?= asset('/assets/js/forgot-password.js') ?>" defer></script>
</head>

<body class="min-h-screen bg-slate-50 text-slate-800" data-logout-redirect="/index.php">

<!-- Auth Navbar (style login: tombol Sign Up) -->
<?php
$authPage = 'login';
require __DIR__ . '/../../app/partials/auth-navbar.php';
?>

<main class="wrap py-10 sm:py-16 flex items-center min-h-[calc(100vh-68px)]">
    <div class="w-full max-w-md mx-auto">

        <!-- Back Button -->
        <?php
        $backUrl = '/pages/login.php';
        $backText = 'Back to Login';
        require __DIR__ . '/../../app/partials/back-button.php';
        ?>

        <!-- Progress Steps Indicator -->
        <div class="mt-6 mb-8" role="navigation" aria-label="Reset password progress">
            <div class="flex items-center justify-between">
                <!-- Step 1: Email -->
                <div class="flex items-center flex-1">
                    <div class="flex items-center">
                        <span class="step-indicator <?= $step >= 1 ? 'active' : '' ?>" data-step="1">
                            <span class="step-number">1</span>
                        </span>
                        <span class="step-label ml-2 text-sm font-medium <?= $step >= 1 ? 'text-slate-900' : 'text-slate-400' ?>">Email</span>
                    </div>
                    <div class="step-connector flex-1 h-0.5 bg-slate-200 <?= $step > 1 ? 'bg-cyan-500' : '' ?> mx-2"></div>
                </div>

                <!-- Step 2: PIN -->
                <div class="flex items-center flex-1">
                    <div class="flex items-center">
                        <span class="step-indicator <?= $step >= 2 ? 'active' : '' ?>" data-step="2">
                            <span class="step-number">2</span>
                        </span>
                        <span class="step-label ml-2 text-sm font-medium <?= $step >= 2 ? 'text-slate-900' : 'text-slate-400' ?>">Verify PIN</span>
                    </div>
                    <div class="step-connector flex-1 h-0.5 bg-slate-200 <?= $step > 2 ? 'bg-cyan-500' : '' ?> mx-2"></div>
                </div>

                <!-- Step 3: New Password -->
                <div class="flex items-center flex-1">
                    <div class="flex items-center justify-end">
                        <span class="step-indicator <?= $step >= 3 ? 'active' : '' ?>" data-step="3">
                            <span class="step-number">3</span>
                        </span>
                        <span class="step-label mr-2 text-sm font-medium <?= $step >= 3 ? 'text-slate-900' : 'text-slate-400' ?>">New Password</span>
                    </div>
                </div>
            </div>
        </div>

        <!-- Reset Card -->
        <div class="bg-white rounded-2xl border border-slate-200 p-6 sm:p-8">

            <!-- Header -->
            <div class="text-center mb-8">
                <h1 class="font-display text-2xl sm:text-3xl font-bold text-slate-900">
                    <?= $step === 1 ? 'Forgot Password' : ($step === 2 ? 'Verify PIN' : 'New Password') ?>
                </h1>
                <p class="mt-2 text-slate-500">
                    <?php if ($step === 1): ?>
                        Enter your email to receive a 6-digit recovery PIN
                    <?php elseif ($step === 2): ?>
                        Enter the 6-digit PIN sent to your email
                    <?php else: ?>
                        Create a new secure password
                    <?php endif; ?>
                </p>
            </div>

            <!-- Success Message (Step 2: Email sent) -->
            <?php if ($step === 2 && $showSentMessage): ?>
                <div class="mb-6 p-4 rounded-lg bg-green-50 border border-green-200" role="status" aria-live="polite">
                    <div class="flex items-start gap-3">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#16a34a" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" class="flex-shrink-0 mt-0.5">
                            <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/>
                            <polyline points="22 4 12 14.01 9 11.01"/>
                        </svg>
                        <div>
                            <p class="font-medium text-green-800">PIN Sent!</p>
                            <p class="text-sm text-green-700 mt-1">
                                We've sent a 6-digit PIN to <strong><?= htmlspecialchars($emailForStep2, ENT_QUOTES, 'UTF-8') ?></strong>.
                                Check your inbox (and spam folder).
                            </p>
                        </div>
                    </div>
                </div>
            <?php endif; ?>

            <!-- General Error -->
            <?php if (!empty($errors['general'])): ?>
                <div class="mb-6 p-4 rounded-lg bg-red-50 border border-red-200" role="alert" aria-live="polite">
                    <p class="text-sm text-red-700"><?= htmlspecialchars($errors['general'], ENT_QUOTES, 'UTF-8') ?></p>
                </div>
            <?php endif; ?>

            <!-- === STEP 1: EMAIL FORM === -->
            <?php if ($step === 1): ?>
            <form id="step1-form" method="POST" action="" novalidate class="space-y-5">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="step" value="1">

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

                <p class="text-sm text-slate-500">We'll send a 6-digit PIN to this email (valid for 15 minutes).</p>

                <button
                    type="submit"
                    id="step1-submit"
                    class="btn btn-cyan w-full py-3 text-lg font-semibold"
                >
                    <span class="btn-text">Send PIN</span>
                    <span class="btn-loading hidden" aria-hidden="true">Sending...</span>
                </button>
            </form>

            <!-- Back to Login -->
            <p class="mt-6 text-center text-slate-600">
                <a href="/pages/login.php" class="font-semibold text-cyan-600 hover:text-cyan-700">Back to Sign In</a>
            </p>

            <!-- === STEP 2: PIN VERIFICATION === -->
            <?php elseif ($step === 2): ?>
            <form id="step2-form" method="POST" action="" novalidate class="space-y-5">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="step" value="2">
                <input type="hidden" name="email" value="<?= htmlspecialchars($emailForStep2, ENT_QUOTES, 'UTF-8') ?>">

                <!-- PIN Input (6 digit boxes) -->
                <div>
                    <label class="block text-sm font-medium text-slate-700 mb-1">Enter 6-Digit PIN</label>
                    <div class="pin-inputs flex gap-2" role="group" aria-label="6-digit PIN">
                        <?php for ($i = 1; $i <= 6; $i++): ?>
                            <input
                                type="text"
                                class="pin-digit w-10 h-12 text-center text-2xl font-bold rounded-lg border-2 border-slate-300 focus:border-cyan-500 focus:ring-2 focus:ring-cyan-500/20 transition"
                                maxlength="1"
                                inputmode="numeric"
                                pattern="[0-9]"
                                autocomplete="one-time-code"
                                aria-label="Digit <?= $i ?> of PIN"
                                data-index="<?= $i ?>"
                            >
                        <?php endfor; ?>
                    </div>
                    <!-- Hidden field untuk submit PIN lengkap -->
                    <input type="hidden" name="pin" id="pin-combined" value="">
                    <?php if (!empty($errors['pin'])): ?>
                        <p id="pin-error" class="mt-2 text-sm text-red-600" aria-live="polite"><?= htmlspecialchars($errors['pin'], ENT_QUOTES, 'UTF-8') ?></p>
                    <?php else: ?>
                        <p id="pin-error" class="mt-2 text-sm text-red-600 hidden" aria-live="polite"></p>
                    <?php endif; ?>
                </div>

                <p class="text-sm text-slate-500 text-center">PIN expires in 15 minutes. Didn't receive it?</p>

                <div class="flex justify-center gap-4">
                    <button
                        type="submit"
                        id="step2-submit"
                        class="btn btn-cyan px-8 py-2.5"
                        disabled
                    >
                        <span class="btn-text">Verify PIN</span>
                        <span class="btn-loading hidden" aria-hidden="true">Verifying...</span>
                    </button>

                    <button
                        type="button"
                        id="resend-pin-btn"
                        class="btn btn-outline px-8 py-2.5"
                    >
                        Resend PIN
                    </button>
                </div>
            </form>

            <!-- Back to Step 1 -->
            <p class="mt-6 text-center text-slate-600">
                <a href="/pages/forgot-password.php?step=1" class="font-semibold text-cyan-600 hover:text-cyan-700">Change Email</a>
            </p>

            <!-- === STEP 3: NEW PASSWORD === -->
            <?php else: ?>
            <form id="step3-form" method="POST" action="" novalidate class="space-y-5">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="step" value="3">

                <!-- New Password -->
                <div>
                    <label for="password" class="block text-sm font-medium text-slate-700 mb-1">New Password</label>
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
                    <label for="confirm_password" class="block text-sm font-medium text-slate-700 mb-1">Confirm New Password</label>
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

                <button
                    type="submit"
                    id="step3-submit"
                    class="btn btn-cyan w-full py-3 text-lg font-semibold"
                >
                    <span class="btn-text">Reset Password</span>
                    <span class="btn-loading hidden" aria-hidden="true">Resetting...</span>
                </button>
            </form>

            <!-- Back to Step 2 -->
            <p class="mt-6 text-center text-slate-600">
                <a href="/pages/forgot-password.php?step=2" class="font-semibold text-cyan-600 hover:text-cyan-700">Back to PIN</a>
            </p>
            <?php endif; ?>
        </div>
    </div>
</main>

<!-- Step Indicator Styles (inline untuk simplicity) -->
<style>
.step-indicator {
    width: 32px;
    height: 32px;
    border-radius: 50%;
    border: 2px solid #cbd5e1;
    background: white;
    display: flex;
    align-items: center;
    justify-content: center;
    color: #94a3b8;
    font-weight: 600;
    font-size: 14px;
    transition: all 0.2s;
}
.step-indicator.active {
    border-color: #06b6d4;
    background: #06b6d4;
    color: white;
}
.step-connector {
    transition: background-color 0.3s;
}
.pin-digit {
    -moz-appearance: textfield;
}
.pin-digit::-webkit-outer-spin-button,
.pin-digit::-webkit-inner-spin-button {
    -webkit-appearance: none;
    margin: 0;
}
.pin-digit:focus {
    outline: none;
    box-shadow: 0 0 0 3px rgba(6, 182, 212, 0.15);
}
</style>

</body>
</html>