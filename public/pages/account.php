<?php
/**
 * Halaman Account / Profil Customer - NovaPS
 *
 * Menampilkan informasi profil customer yang sedang login:
 * - Data dasar (nama, email, telepon)
 * - Status verifikasi KTP (Verified / Pending / Rejected)
 * - Preview gambar KTP (jika sudah upload & verified)
 * - Badge status verifikasi dengan warna & icon
 *
 * Alur:
 * 1. Bootstrap app (session, DB, helpers, auth middleware)
 * 2. require_customer_page() -> redirect ke login jika belum login / bukan customer
 * 3. Ambil data customer dari DB via get_customer_profile()
 * 4. Render HTML dengan data profil
 *
 * Keamanan:
 * - Semua output user-controlled di-escape dengan htmlspecialchars()
 * - Hanya customer yang login bisa akses (role === 'customer')
 * - Gambar KTP di-serving via API private (signed URL / proxy) bukan public URL
 * - Tidak expose data sensitif (password hash, dll)
 *
 * Dependensi:
 * - app/includes/bootstrap.php: Inisialisasi app, session, DB, CORS
 * - app/includes/auth.php: require_customer_page() middleware
 * - app/functions/customers.php: get_customer_profile() query DB
 * - app/partials/auth-navbar.php: Navbar khusus halaman auth
 * - app/partials/popup-assets.php: SweetAlert2 CSS/JS
 * - assets/js/account.js: Logic interaktivitas (edit profile, upload KTP, dll)
 *
 * @package NovaPS\Pages
 * @version 1.0
 */

declare(strict_types=1);

// 1. Load bootstrap aplikasi (config, DB connection, session, helpers)
require_once __DIR__ . '/../../app/includes/bootstrap.php';

// 2. Load fungsi customer (get_customer_profile)
require_once __DIR__ . '/../../app/functions/customers.php';

// 3. Middleware auth: hanya customer yang login bisa akses halaman ini
// Redirect ke /pages/login.php jika belum login atau role bukan customer
$auth = require_customer_page();

// 4. Ambil data profil customer dari database
// Parameter: PDO instance, customer_id (dari session auth)
$profile = get_customer_profile($pdo, (int) $auth['user_id']);

// 5. Helper function lokal untuk escape output HTML (XSS prevention)
function e(mixed $v): string
{
    return htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
}

// 6. Helper function untuk format tanggal Indonesia
function fmt(?string $v): string
{
    if (!$v) return '—';
    return (new DateTimeImmutable($v))
        ->setTimezone(new DateTimeZone('Asia/Jakarta'))
        ->format('d M Y, H:i');
}

// 7. Helper function untuk format status verifikasi KTP
// Return array: ['label' => string, 'class' => string CSS class, 'icon' => string SVG/emoji]
function vStatus(string $status): array
{
    return match ($status) {
        'Verified'   => ['label' => 'Verified',   'class' => 'badge-verified',   'icon' => '✓'],
        'Pending'    => ['label' => 'Pending',    'class' => 'badge-pending',    'icon' => '⏳'],
        'Rejected'   => ['label' => 'Rejected',   'class' => 'badge-rejected',   'icon' => '✗'],
        default      => ['label' => $status,      'class' => 'badge-unknown',    'icon' => '?'],
    };
}

$vs = vStatus($profile['ktp_status'] ?? 'Pending');

// 8. Set variabel untuk partial navbar (halaman aktif = 'account')
$currentPage = 'account';

// 9. Nonaktifkan tombol "Order Now" di navbar (user sudah di halaman account)
$showOrderButton = false;
?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>My Account - NovaPS</title>
    <link rel="icon" type="image/svg+xml" href="/assets/img/favicon.svg">

    <!-- Preconnect ke Google Fonts untuk performa -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

    <!-- Font Inter (UI) + Poppins (Display) -->
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&family=Poppins:wght@600;700&display=swap" rel="stylesheet">

    <!-- Tailwind CSS (compiled) dengan cache busting via asset() -->
    <link rel="stylesheet" href="<?= asset('/assets/css/tailwind.css') ?>">

    <!-- Session management JS (cek login, redirect, dll) -->
    <script src="/assets/js/shared/session.js" data-require-login="/pages/login.php"></script>

    <!-- SweetAlert2 & Custom Popup Assets -->
    <?php require __DIR__ . '/../../app/partials/popup-assets.php'; ?>

    <!-- Navbar JS (dropdown, logout, dll) -->
    <script src="<?= asset('/assets/js/shared/navbar.js') ?>" defer></script>

    <!-- Account page specific JS (edit profile, upload KTP, preview, dll) -->
    <script src="<?= asset('/assets/js/account.js') ?>" defer></script>
</head>

<body class="min-h-screen bg-slate-50 text-slate-800" data-logout-redirect="/index.php">

<!-- Auth Navbar (simplified untuk halaman auth/account) -->
<?php
$authPage = 'account';
require __DIR__ . '/../../app/partials/auth-navbar.php';
?>

<main class="wrap py-10">

    <!-- Back Button -->
    <?php
    $backUrl = '/index.php';
    $backText = 'Back to Home';
    require __DIR__ . '/../../app/partials/back-button.php';
    ?>

    <div class="mt-6 max-w-2xl mx-auto">

        <!-- Page Title -->
        <h1 class="font-display text-3xl font-bold text-slate-900 mb-8">My Account</h1>

        <!-- Profile Card -->
        <section class="bg-white rounded-2xl border border-slate-200 p-6 sm:p-8 space-y-6" aria-labelledby="profile-heading">
            <h2 id="profile-heading" class="text-lg font-semibold text-slate-900">Profile Information</h2>

            <dl class="space-y-5 text-slate-700">
                <!-- Nama Lengkap -->
                <div>
                    <dt class="text-sm font-medium text-slate-500">Full Name</dt>
                    <dd class="mt-1 text-lg font-medium text-slate-900" id="profile-name"><?= e($profile['full_name'] ?? '') ?></dd>
                </div>

                <!-- Email -->
                <div>
                    <dt class="text-sm font-medium text-slate-500">Email</dt>
                    <dd class="mt-1 text-lg font-medium text-slate-900" id="profile-email"><?= e($profile['email'] ?? '') ?></dd>
                </div>

                <!-- Nomor Telepon -->
                <div>
                    <dt class="text-sm font-medium text-slate-500">Phone Number</dt>
                    <dd class="mt-1 text-lg font-medium text-slate-900" id="profile-phone"><?= e($profile['phone'] ?? '—') ?></dd>
                </div>

                <!-- Tanggal Daftar -->
                <div>
                    <dt class="text-sm font-medium text-slate-500">Member Since</dt>
                    <dd class="mt-1 text-lg font-medium text-slate-900" id="profile-joined"><?= fmt($profile['created_at'] ?? null) ?></dd>
                </div>
            </dl>

            <!-- Divider -->
            <hr class="border-slate-200" aria-hidden="true">

            <!-- KTP Verification Section -->
            <div class="space-y-4">
                <div class="flex items-center justify-between">
                    <h3 class="font-semibold text-slate-900">KTP Verification</h3>

                    <!-- Status Badge -->
                    <span class="badge <?= e($vs['class']) ?>" id="ktp-status-badge">
                        <span class="badge-icon" aria-hidden="true"><?= e($vs['icon']) ?></span>
                        <span class="badge-text"><?= e($vs['label']) ?></span>
                    </span>
                </div>

                <!-- KTP Image Preview (hanya tampil jika verified & ada file) -->
                <?php if (($profile['ktp_status'] ?? '') === 'Verified' && !empty($profile['ktp_image'])): ?>
                    <div class="ktp-preview">
                        <p class="text-sm text-slate-500 mb-2">KTP Image</p>
                        <div class="relative aspect-[4/3] max-w-xs rounded-lg overflow-hidden border border-slate-200 bg-slate-50">
                            <!-- Gambar KTP di-serve via API endpoint (private bucket proxy) -->
                            <img
                                id="ktp-image"
                                src="/api/customers/ktp-image.php"
                                alt="Your verified KTP"
                                class="w-full h-full object-cover"
                                loading="lazy"
                                referrerpolicy="no-referrer"
                            >
                        </div>
                        <p class="text-xs text-slate-400 mt-1">Verified on <?= fmt($profile['ktp_verified_at'] ?? null) ?></p>
                    </div>
                <?php elseif (($profile['ktp_status'] ?? '') === 'Pending'): ?>
                    <p class="text-sm text-slate-500">Your KTP is under review. You'll be notified once verified.</p>
                <?php elseif (($profile['ktp_status'] ?? '') === 'Rejected'): ?>
                    <p class="text-sm text-red-600">Your KTP was rejected. Please re-upload a clear, valid KTP image.</p>
                <?php else: ?>
                    <p class="text-sm text-slate-500">No KTP uploaded yet. Verification is required for rentals.</p>
                <?php endif; ?>
            </div>
        </section>

        <!-- Edit Profile Section (hidden by default, shown via JS) -->
        <section id="edit-profile-section" class="mt-6 hidden bg-white rounded-2xl border border-slate-200 p-6 sm:p-8 space-y-6" aria-labelledby="edit-heading">
            <div class="flex items-center justify-between">
                <h2 id="edit-heading" class="text-lg font-semibold text-slate-900">Edit Profile</h2>
                <button type="button" id="cancel-edit-btn" class="text-sm text-slate-500 hover:text-slate-700">Cancel</button>
            </div>

            <form id="edit-profile-form" class="space-y-5" novalidate>
                <!-- Nama Field -->
                <div>
                    <label for="edit-name" class="block text-sm font-medium text-slate-700 mb-1">Full Name</label>
                    <input type="text" id="edit-name" name="full_name" required maxlength="100"
                        class="w-full rounded-lg border border-slate-300 px-4 py-2.5 text-slate-900 placeholder-slate-400 focus:border-cyan-500 focus:ring-2 focus:ring-cyan-500/20 transition"
                        value="<?= e($profile['full_name'] ?? '') ?>">
                    <p id="edit-name-error" class="mt-1 text-sm text-red-600 hidden" aria-live="polite"></p>
                </div>

                <!-- Telepon Field -->
                <div>
                    <label for="edit-phone" class="block text-sm font-medium text-slate-700 mb-1">Phone Number</label>
                    <input type="tel" id="edit-phone" name="phone" maxlength="20"
                        class="w-full rounded-lg border border-slate-300 px-4 py-2.5 text-slate-900 placeholder-slate-400 focus:border-cyan-500 focus:ring-2 focus:ring-cyan-500/20 transition"
                        value="<?= e($profile['phone'] ?? '') ?>">
                    <p id="edit-phone-error" class="mt-1 text-sm text-red-600 hidden" aria-live="polite"></p>
                </div>

                <!-- Submit Button -->
                <div class="flex justify-end pt-2">
                    <button type="submit" id="save-profile-btn" class="btn btn-indigo px-6 py-2.5" disabled>
                        <span class="btn-text">Save Changes</span>
                        <span class="btn-loading hidden" aria-hidden="true">Saving...</span>
                    </button>
                </div>
            </form>
        </section>

        <!-- KTP Upload Section (hidden by default, shown via JS) -->
        <section id="upload-ktp-section" class="mt-6 hidden bg-white rounded-2xl border border-slate-200 p-6 sm:p-8 space-y-6" aria-labelledby="ktp-heading">
            <div class="flex items-center justify-between">
                <h2 id="ktp-heading" class="text-lg font-semibold text-slate-900">Upload KTP</h2>
                <button type="button" id="cancel-ktp-btn" class="text-sm text-slate-500 hover:text-slate-700">Cancel</button>
            </div>

            <form id="upload-ktp-form" class="space-y-5" enctype="multipart/form-data" novalidate>
                <p class="text-sm text-slate-600">Upload a clear photo of your KTP (Indonesian ID card). JPG or PNG, max 2 MB.</p>

                <!-- File Input Wrapper -->
                <div class="relative">
                    <label for="ktp-file" class="upload-area block cursor-pointer" tabindex="0" role="button" aria-label="Choose KTP image">
                        <span class="upload-icon" aria-hidden="true">↑</span>
                        <span class="upload-title">Choose KTP Image</span>
                        <span class="upload-hint">JPG or PNG, maximum 2 MB</span>
                    </label>
                    <input type="file" id="ktp-file" name="ktp_image" accept="image/jpeg,image/png" required
                        class="absolute inset-0 opacity-0 cursor-pointer" aria-hidden="true">
                </div>

                <!-- Preview Selected Image -->
                <div id="ktp-preview-wrapper" class="hidden space-y-2">
                    <div class="flex items-center justify-between">
                        <span class="font-medium text-slate-900">Preview</span>
                        <button type="button" id="remove-ktp-btn" class="text-sm text-red-600 hover:text-red-700">Remove</button>
                    </div>
                    <div class="relative aspect-[4/3] max-w-xs rounded-lg overflow-hidden border border-slate-200 bg-slate-50">
                        <img id="ktp-preview-image" src="" alt="KTP preview" class="w-full h-full object-cover">
                    </div>
                    <p id="ktp-file-name" class="text-sm text-slate-500"></p>
                </div>

                <p id="ktp-error" class="text-sm text-red-600 hidden" aria-live="polite"></p>

                <div class="flex justify-end pt-2">
                    <button type="submit" id="submit-ktp-btn" class="btn btn-indigo px-6 py-2.5" disabled>
                        <span class="btn-text">Upload KTP</span>
                        <span class="btn-loading hidden" aria-hidden="true">Uploading...</span>
                    </button>
                </div>
            </form>
        </section>

        <!-- Action Buttons (Edit Profile / Upload KTP) -->
        <div class="mt-6 flex flex-wrap gap-3" id="action-buttons">
            <button type="button" id="edit-profile-btn" class="btn btn-outline px-5 py-2.5">
                Edit Profile
            </button>

            <!-- Tombol Upload KTP hanya tampil jika status bukan Verified -->
            <?php if (($profile['ktp_status'] ?? '') !== 'Verified'): ?>
                <button type="button" id="upload-ktp-btn" class="btn btn-cyan px-5 py-2.5">
                    Upload KTP
                </button>
            <?php endif; ?>
        </div>

    </div>
</main>

</body>
</html>