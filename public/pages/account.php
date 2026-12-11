<?php
/**
 * @file account.php
 * @description Halaman manajemen profil pelanggan (My Profile) untuk aplikasi NovaPS PlayStation Rental.
 *              Menampilkan informasi pribadi, status verifikasi identitas, dan keamanan akun (password & PIN recovery).
 *              Memungkinkan pelanggan mengedit profil dan mengupload dokumen identitas (KTP, SIM, KTM, Kartu Pelajar).
 *
 * Catatan: Kode asli dipertahankan 100%, hanya ditambahkan dokumentasi komentar inline.
 * @author NovaPS Team
 * @version 1.0.0
 */

declare(strict_types=1);

// Load bootstrap aplikasi (konfigurasi DB, session, helper functions, dsb.)
require_once __DIR__ . '/../../app/includes/bootstrap.php';
// Load fungsi customer (get_customer_profile)
require_once __DIR__ . '/../../app/functions/customers.php';

// Middleware: Memastikan user sudah login sebagai customer, redirect ke login jika belum
$auth = require_customer_page();

// Header cache control: private + no-store agar halaman profil tidak di-cache browser/proxy
header('Cache-Control: private, no-store');

// Variabel untuk navbar/active state
$currentPage = 'account';
$showOrderButton = true;

try {
    // Ambil profil customer dari database berdasarkan user_id dari session
    $profile = get_customer_profile($pdo, (int) $auth['user_id']);

    // Jika profil tidak ditemukan (misal user dihapus), hapus session dan redirect ke login
    if ($profile === null) {
        unset($_SESSION['auth']);
        header('Location: /pages/login.php');
        exit;
    }

} catch (PDOException $e) {
    // Log error database dan tampilkan pesan error generic ke user
    error_log('Account Page Error: ' . $e->getMessage());
    http_response_code(500);
    exit('Unable to load your profile. Please try again later.');
}

/* ---------- Profile presentation ---------- */

// Mapping status identitas dari database ke state internal untuk UI
// 'Verified' -> 'verified', 'Pending' -> 'pending', 'Rejected' -> 'rejected', else -> 'missing'
$identityState = match ($profile['identity_status']) {
    'Verified' => 'verified',
    'Pending' => 'pending',
    'Rejected' => 'rejected',
    default => 'missing'
};

// Label tampilan untuk badge status identitas
$identityLabel = match ($identityState) {
    'verified' => 'Verified',
    'pending' => 'Pending Verification',
    'rejected' => 'Rejected',
    default => 'Not Uploaded'
};

// Pesan deskriptif untuk setiap state identitas
$identityMessage = match ($identityState) {
    'verified' => 'Your identity has been verified. You can now place an order.',
    'pending' => 'Your identity is waiting for admin verification. You can place an order once your identity has been verified.',
    'rejected' => 'Your identity could not be verified. Please correct your information or upload a new document.',
    default => 'Upload your identity document before placing an order.'
};

// Generate URL WhatsApp admin untuk bantuan verifikasi identitas
$identitySupportUrl = admin_whatsapp_url(
    'Halo admin NovaPS, saya membutuhkan bantuan terkait verifikasi identitas akun saya.'
);

// Ekstrak inisial nama untuk avatar (maksimal 2 kata pertama)
$nameParts = preg_split(
    '/\s+/u',           // Regex: split by whitespace (Unicode-aware)
    trim($profile['full_name'] ?? ''),  // Trim nama dan handle null
    -1,                 // Limit: -1 = no limit
    PREG_SPLIT_NO_EMPTY // Jangan include empty strings
) ?: [];

$initials = '';

// Ambil huruf pertama dari maksimal 2 kata nama, ubah ke uppercase
foreach (array_slice($nameParts, 0, 2) as $part) {
    $initials .= mb_strtoupper(
        mb_substr($part, 0, 1)
    );
}

// Fallback inisial jika nama kosong
$initials = $initials ?: 'NP';

?>

<!doctype html>
<html lang="en">
<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />

    <title>My Profile - NovaPS</title>

    <link rel="icon" type="image/svg+xml" href="/assets/img/favicon.svg">
    <link rel="preconnect" href="https://fonts.googleapis.com" />
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&family=Poppins:wght@600;700&display=swap" rel="stylesheet"/>
    <link rel="stylesheet" href="<?= asset('/assets/css/tailwind.css') ?>" />

    <!-- Session checker: redirect ke login jika session expired -->
    <script src="/assets/js/shared/session.js" data-require-login="/pages/login.php"></script>

    <?php require __DIR__ . '/../../app/partials/popup-assets.php'; ?>

    <script src="<?= asset('/assets/js/shared/navbar.js') ?>" defer></script>
    <script src="/assets/js/shared/validation.js" defer></script>
    <script src="/assets/js/shared/image.js" defer></script>
    <script src="<?= asset('/assets/js/account.js') ?>" defer></script>
</head>

<body
    class="min-h-screen bg-slate-50 text-slate-800"
    data-logout-redirect="/index.php"
>

    <?php require __DIR__ . '/../../app/partials/navbar.php'; ?>

    <main class="mx-auto w-160 max-w-[calc(100%-2rem)] pt-5 pb-16">

        <?php require __DIR__ . '/../../app/partials/back-button.php'; ?>

        <h1
            class="my-6 text-center font-display text-[32px] font-bold text-black"
        >
            My Profile
        </h1>

        <!-- Profile Overview -->

        <section class="mb-5 flex items-center gap-4
                rounded-xl border border-slate-200
                bg-white p-5.5 max-[480px]:p-4">

            <div
                id="profile-avatar"
                class="grid size-16 shrink-0 place-items-center
                    rounded-full bg-indigo-100
                    font-display text-2xl font-bold text-indigo-600
                    max-[480px]:size-13 max-[480px]:text-xl"
                aria-hidden="true"
            >
                <?= htmlspecialchars($initials, ENT_QUOTES, 'UTF-8') ?>
            </div>

            <div class="min-w-0">

                <h2 id="profile-display-name" class="wrap-anywhere text-[19px] font-semibold text-slate-900 max-[480px]:text-base">
                    <?= htmlspecialchars(
                        $profile['full_name'] ?? '',
                        ENT_QUOTES,
                        'UTF-8'
                    ) ?>
                </h2>

                <p class="mt-0.75 text-[13px] text-slate-500">NovaPS Customer</p>

            </div>

        </section>

        <!-- Profile Form -->

        <form
            id="profile-form"
            method="post"
            enctype="multipart/form-data"  // Diperlukan untuk upload file (idcard)
            novalidate
            class="profile-form"
        >

            <!-- Personal Information -->

            <section
                id="account-card"
                class="profile-card"
            >

                <div class="profile-card-header">

                    <div>
                        <h2>Personal Information</h2>
                        <p>Manage your personal details.</p>
                    </div>

                    <button
                        type="button"
                        id="edit-profile"
                        class="btn btn-edit"
                    >
                        Edit Profile
                    </button>

                </div>

                <p
                    id="edit-banner"
                    role="status"
                    class="profile-edit-banner"
                    hidden
                ></p>

                <div class="profile-fields">

                    <!-- Full Name -->

                    <div data-field="fullname" class="group/field mb-2.5">

                        <div class="mb-0.5 flex items-center justify-between">

                            <label for="fullname" class="text-base">
                                Full Name
                            </label>

                        </div>

                        <input
                            type="text"
                            id="fullname"
                            name="fullname"
                            autocomplete="name"
                            data-validate="required"
                            readonly  // Default readonly, di-enable via JS saat klik Edit
                            placeholder="Not set yet"
                            class="field-input"
                            value="<?= htmlspecialchars(
                                $profile['full_name'] ?? '',
                                ENT_QUOTES,
                                'UTF-8'
                            ) ?>"
                        />

                        <p
                            data-error
                            role="alert"
                            class="mt-0.5 text-[11px] text-red-600 empty:hidden"
                        ></p>

                    </div>

                    <!-- Phone Number -->

                    <div data-field="phone" class="group/field mb-2.5">

                        <div class="mb-0.5 flex items-center justify-between">

                            <label for="phone" class="text-base">
                                Phone Number (WA)
                            </label>

                        </div>

                        <input
                            type="tel"
                            id="phone"
                            name="phone"
                            autocomplete="tel"
                            data-validate="phone"
                            readonly
                            placeholder="Not set yet"
                            class="field-input"
                            value="<?= htmlspecialchars(
                                $profile['phone'] ?? '',
                                ENT_QUOTES,
                                'UTF-8'
                            ) ?>"
                        />

                        <p
                            data-error
                            role="alert"
                            class="mt-0.5 text-[11px] text-red-600 empty:hidden"
                        ></p>

                    </div>

                    <!-- Email -->

                    <div data-field="email" class="group/field mb-2.5">

                        <div class="mb-0.5 flex items-center justify-between">

                            <label for="email" class="text-base">
                                Email
                            </label>

                        </div>

                        <input
                            type="email"
                            id="email"
                            name="email"
                            autocomplete="email"
                            data-validate="email"
                            readonly
                            placeholder="Not set yet"
                            class="field-input"
                            value="<?= htmlspecialchars(
                                $profile['email'] ?? '',
                                ENT_QUOTES,
                                'UTF-8'
                            ) ?>"
                        />

                        <p
                            data-error
                            role="alert"
                            class="mt-0.5 text-[11px] text-red-600 empty:hidden"
                        ></p>

                    </div>

                    <!-- Address -->

                    <div data-field="address" class="group/field mb-2.5">

                        <div class="mb-0.5 flex items-center justify-between">

                            <label for="address" class="text-base">
                                Address
                            </label>

                        </div>

                        <input
                            type="text"
                            id="address"
                            name="address"
                            autocomplete="street-address"
                            data-validate="required"
                            readonly
                            placeholder="Not set yet"
                            class="field-input"
                            value="<?= htmlspecialchars(
                                $profile['address'] ?? '',
                                ENT_QUOTES,
                                'UTF-8'
                            ) ?>"
                        />

                        <p
                            data-error
                            role="alert"
                            class="mt-0.5 text-[11px] text-red-600 empty:hidden"
                        ></p>

                    </div>

                </div>

            </section>

            <!-- Identity Verification -->

            <section class="profile-card">

                <div class="profile-card-header">

                    <div>
                        <h2>Identity Verification</h2>
                        <p>Manage your identity document.</p>
                    </div>

                </div>

                <!-- Identity Status Badge -->

                <span
                    id="identity-badge"
                    class="identity-badge is-<?= htmlspecialchars(
                        $identityState,
                        ENT_QUOTES,
                        'UTF-8'
                    ) ?>"
                >
                    <?= htmlspecialchars(
                        $identityLabel,
                        ENT_QUOTES,
                        'UTF-8'
                    ) ?>
                </span>

                <!-- Identity Document -->

                <div data-field="idcard" class="group/field mb-2.5">

                    <label
                        for="identity_doc_type"
                        class="mb-1 block text-sm font-medium"
                    >
                        Identity Document Type
                    </label>

                    <select
                        id="identity_doc_type"
                        name="identity_doc_type"
                        disabled  // Default disabled, di-enable via JS saat klik Edit Identity
                        class="field-input mb-3
                            enabled:bg-white enabled:text-slate-800
                            enabled:border-slate-300"
                    >

                        <option value="">
                            Select Document Type
                        </option>

                        <?php foreach (['KTP', 'SIM', 'KTM', 'Kartu Pelajar'] as $type): ?>

                            <option
                                value="<?= htmlspecialchars(
                                    $type,
                                    ENT_QUOTES,
                                    'UTF-8'
                                ) ?>"
                                <?= $profile['identity_doc_type'] === $type
                                    ? 'selected'
                                    : '' ?>
                            >
                                <?= htmlspecialchars(
                                    $type,
                                    ENT_QUOTES,
                                    'UTF-8'
                                ) ?>
                            </option>

                        <?php endforeach; ?>

                    </select>

                    <!-- ID Card Upload -->

                    <div class="mb-0.5 flex items-center justify-between">

                        <label for="idcard" class="text-base">
                            ID Card
                        </label>

                    </div>

                    <label
                        for="idcard"
                        data-upload
                        class="group/upload relative grid h-16 cursor-default place-items-center overflow-hidden rounded-md border-[1.5px] border-dashed border-slate-300 bg-slate-100 text-slate-400 transition-all duration-150 group-data-editing/field:cursor-pointer group-data-editing/field:bg-slate-50 group-data-editing/field:hover:border-indigo-500 group-data-editing/field:hover:bg-indigo-50 group-data-editing/field:hover:text-indigo-500 group-data-editing/field:focus-within:ring-[3px] group-data-editing/field:focus-within:ring-indigo-500/20 group-data-invalid/field:border-red-600 data-has-image:h-40"
                    >

                        <svg
                            class="group-data-has-image/upload:hidden"
                            width="28"
                            height="28"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="1.5"
                            stroke-linecap="round"
                            stroke-linejoin="round"
                            aria-hidden="true"
                        >
                            <rect
                                x="3"
                                y="4"
                                width="18"
                                height="16"
                                rx="2"
                            />
                            <circle cx="9" cy="10" r="1.5" />
                            <path d="m21 16-5-5-9 9" />
                        </svg>

                        <img
                            id="idcard-preview"
                            alt="ID card preview"
                            class="hidden h-full w-full object-contain"
                        />

                        <input
                            type="file"
                            id="idcard"
                            name="idcard"
                            accept="image/jpeg,image/png"  // Hanya JPG/PNG
                            disabled  // Default disabled
                            class="absolute inset-0 cursor-pointer opacity-0"
                        />

                    </label>

                    <!-- Upload Hint -->

                    <p
                        class="mt-0.5 hidden text-[10px] text-slate-400 group-data-editing/field:block"
                    >
                        Upload your ID card in JPG or PNG format, maximum 2 MB.
                    </p>

                    <!-- Identity Status Description -->

                    <p
                        id="identity-status"
                        class="profile-identity-status"
                        role="status"
                        aria-live="polite"
                    >
                        <?= htmlspecialchars(
                            $identityMessage,
                            ENT_QUOTES,
                            'UTF-8'
                        ) ?>
                    </p>

                    <div
                        id="identity-rejection"
                        class="mt-3 rounded-lg border border-red-200 bg-red-50 p-3"
                        <?= $identityState !== 'rejected' ? 'hidden' : '' ?>
                    >
                        <p class="mb-1 text-sm font-semibold text-red-800">
                            Rejection Reason
                        </p>

                        <p
                            id="identity-rejection-reason"
                            class="wrap-anywhere text-sm text-red-700"
                        >
                            <?= htmlspecialchars(
                                $profile['identity_reject_reason'] ?? '',
                                ENT_QUOTES,
                                'UTF-8'
                            ) ?>
                        </p>
                    </div>

                    <p
                        data-error
                        role="alert"
                        class="mt-0.5 text-[11px] text-red-600 empty:hidden"
                    ></p>

                </div>

                <!-- Edit Identity Button -->

                <button
                    type="button"
                    id="edit-identity"
                    class="btn btn-edit mt-3.5 min-h-10 w-full"
                >
                    <?= $profile['identity_doc_uploaded']
                        ? 'Replace ID Card'
                        : 'Upload ID Card' ?>
                </button>

                <?php if ($identitySupportUrl !== null): ?>

                    <div class="mt-4 border-t border-slate-200 pt-3 text-center">

                        <p class="mb-2 text-xs text-slate-500">
                            Need help with identity verification?
                        </p>

                        <a
                            href="<?= htmlspecialchars(
                                $identitySupportUrl,
                                ENT_QUOTES,
                                'UTF-8'
                            ) ?>"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="inline-flex items-center justify-center gap-2 text-sm font-semibold text-green-700 hover:underline"
                        >
                            Contact Admin via WhatsApp
                        </a>

                    </div>

                <?php endif; ?>

            </section>

            <!-- Form Actions -->

            <div
                id="account-actions"
                class="flex items-center justify-end gap-3"
                hidden  // Default hidden, ditampilkan saat mode edit
            >

                <button
                    type="button"
                    id="cancel-field"
                    class="btn min-h-10.5 border-slate-300
                        bg-white px-5 py-2.5 text-slate-600
                        hover:bg-slate-100 max-[480px]:flex-1"
                >
                    Cancel
                </button>

                <button
                    type="submit"
                    form="profile-form"
                    class="btn btn-indigo min-h-10.5 px-5 py-2.5 max-[480px]:flex-1"
                >
                    Save Changes
                </button>

            </div>

        </form>

        <!-- Account Security -->

        <section
            id="password-view"
            class="profile-card mt-5"
        >

            <div class="profile-card-header">

                <div>
                    <h2>Account Security</h2>
                    <p>Keep your account protected.</p>
                </div>

            </div>

            <!-- Password -->

            <div class="profile-security-row">

                <div class="profile-security-icon">

                    <svg
                        width="22"
                        height="22"
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke="currentColor"
                        stroke-width="1.7"
                        stroke-linecap="round"
                        stroke-linejoin="round"
                        aria-hidden="true"
                    >

                        <rect
                            x="4"
                            y="11"
                            width="16"
                            height="10"
                            rx="2"
                        />

                        <path d="M8 11V7a4 4 0 0 1 8 0v4"/>

                    </svg>

                </div>

                <div class="profile-security-info">

                    <h3>Password</h3>

                    <p
                        class="tracking-widest"
                        aria-label="Hidden password"
                    >
                        ••••••••••
                    </p>

                </div>

                <a
                    href="/pages/forgot-password.php"
                    class="btn btn-edit"
                >
                    Change Password
                </a>

            </div>

            <!-- Recovery PIN -->

            <div class="profile-security-row">

                <div class="profile-security-icon">

                    <svg
                        width="22"
                        height="22"
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke="currentColor"
                        stroke-width="1.7"
                        stroke-linecap="round"
                        stroke-linejoin="round"
                        aria-hidden="true"
                    >

                        <circle cx="8" cy="15" r="5"/>

                        <path d="m11.5 11.5 9-9"/>
                        <path d="m16 7 3 3"/>
                        <path d="m18 5 3 3"/>

                    </svg>

                </div>

                <div class="profile-security-info">

                    <h3>Recovery PIN</h3>

                    <p>
                        Recover access to your account.
                    </p>

                </div>

                <a
                    href="/pages/forgot-password.php?mode=pin"
                    class="btn btn-edit"
                >
                    Manage PIN
                </a>

            </div>

        </section>

    </main>

    <!-- Toast Notification -->

    <div
        id="toast"
        role="status"
        aria-live="polite"
        class="pointer-events-none fixed bottom-6 left-1/2 z-50 -translate-x-1/2 translate-y-4 rounded-lg bg-slate-900 px-4 py-2.5 text-sm text-white opacity-0 shadow-lg transition-all duration-300 data-open:translate-y-0 data-open:opacity-100"
    ></div>

    <!-- Initial SSR Profile Data -->
    <!-- Data profil di-inject sebagai JSON untuk digunakan oleh account.js (client-side) -->
    <!-- Flag JSON_HEX_* mencegah XSS saat JSON di-embed di HTML -->

    <script type="application/json" id="initial-profile">
        <?= json_encode(
            $profile,
            JSON_HEX_TAG |
            JSON_HEX_AMP |
            JSON_HEX_APOS |
            JSON_HEX_QUOT |
            JSON_INVALID_UTF8_SUBSTITUTE
        ) ?>
    </script>

</body>
</html>