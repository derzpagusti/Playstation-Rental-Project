<?php
/**
 * @file users.php
 * @description Halaman admin untuk mengelola data customer/user.
 * Menyediakan fitur pencarian, filter status verifikasi identitas, pagination,
 * dan modal detail customer dengan fitur verifikasi/tolak dokumen identitas (KTP/SIM).
 * Hanya admin dan owner yang dapat mengakses halaman ini.
 */

declare(strict_types=1);

// Load bootstrap aplikasi (konfigurasi DB, session, helper functions)
require_once __DIR__ . '/../../app/includes/bootstrap.php';
// Load layout admin (header, sidebar, fungsi render_admin_header, render_admin_sidebar)
require_once __DIR__ . '/../../app/partials/admin-layout.php';

// Mencegah caching halaman sensitif admin
header('Cache-Control: private, no-store');

// Ambil data autentikasi dari session
$auth = $_SESSION['auth'] ?? null;

// Validasi: Pastikan user sudah login dan memiliki user_id yang valid
if (
    !is_array($auth) ||
    (int) ($auth['user_id'] ?? 0) < 1
) {
    // Redirect ke halaman login jika tidak terautentikasi
    header('Location: /admin/login.php');
    exit;
}

// Validasi role: Hanya admin dan owner yang boleh akses halaman ini
if (!in_array($auth['role'] ?? null, ['admin', 'owner'], true)) {
    http_response_code(403);
    exit('403 Forbidden');
}

// Verifikasi ke database: Pastikan user masih ada dan rolenya konsisten dengan session
$stmt = $pdo->prepare(
    "SELECT full_name, role
     FROM users
     WHERE user_id = :id
       AND role IN ('admin', 'owner')"
);

$stmt->execute(['id' => (int) $auth['user_id']]);
$staff = $stmt->fetch(PDO::FETCH_ASSOC);

// Jika user tidak ditemukan di DB atau role tidak cocok, hapus session dan redirect ke login
if (!$staff || $staff['role'] !== $auth['role']) {
    unset($_SESSION['auth']);
    header('Location: /admin/login.php');
    exit;
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Users - NovaPS Admin</title>
    <link rel="icon" href="/assets/img/favicon.svg" type="image/svg+xml">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&family=Poppins:wght@600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="<?= asset('/assets/css/tailwind.css') ?>">

    <?php require __DIR__ . '/../../app/partials/popup-assets.php'; ?>

    <!-- Custom JS untuk halaman Users (CRUD customer, verifikasi identitas) -->
    <script src="<?= asset('/assets/js/admin-users-ssr.js') ?>" defer></script>
</head>
<body class="min-h-screen bg-slate-100 text-slate-800">

    <!-- Render header admin dengan nama staff -->
    <?php render_admin_header((string) $staff['full_name']); ?>

    <div class="admin-shell">

        <!-- Render sidebar admin dengan menu 'users' aktif -->
        <?php render_admin_sidebar('users'); ?>

        <main>
            <div class="users-toolbar">
                <h1 class="users-heading">Users</h1>

                <button id="refresh-users"
                        class="users-btn"
                        type="button">
                    Refresh Data
                </button>
            </div>

            <section class="users-panel">
                <div class="users-toolbar">

                    <!-- Search Input: Pencarian customer by nama, email, WhatsApp -->
                    <input
                        id="search-users"
                        class="users-input"
                        type="search"
                        maxlength="100"
                        aria-label="Search customers"
                        placeholder="Search name, email or WhatsApp..."
                    >

                    <!-- Identity Filter: Filter berdasarkan status verifikasi identitas -->
                    <select
                        id="identity-filter"
                        class="field-input max-w-50"
                        aria-label="Filter identity status"
                    >
                        <option value="">All Identities</option>
                        <option value="Pending">Pending Verification</option>
                        <option value="Verified">Verified</option>
                        <option value="Rejected">Rejected</option>
                        <option value="Missing">Not Uploaded</option>
                    </select>

                </div>
                    <p id="users-message"
                    class="users-muted"
                    role="status"
                    aria-live="polite">
                        Loading customers...
                    </p>

                <div class="users-table-wrap">
                    <table class="users-table">
                        <thead>
                            <tr>
                                <th>Name</th>
                                <th>Email</th>
                                <th>No. WA</th>
                                <th>Total Orders</th>
                                <th>Identity</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody id="users-body"></tbody>
                    </table>
                </div>

                <!-- Empty State: Tampilkan jika tidak ada customer ditemukan -->
                <p id="users-empty" class="users-muted" hidden>
                    No customers found.
                </p>

                <!-- Pagination Controls -->
                <div class="users-pagination">
                    <span id="users-count"
                          class="users-muted"></span>

                    <div class="users-toolbar">
                        <button id="users-prev"
                                class="users-btn users-btn-secondary"
                                type="button">
                            Previous
                        </button>

                        <span id="users-page"
                              class="users-muted"></span>

                        <button id="users-next"
                                class="users-btn users-btn-secondary"
                                type="button">
                            Next
                        </button>
                    </div>
                </div>
            </section>
        </main>
    </div>

    <!-- Customer Detail Modal: Modal detail customer dengan verifikasi identitas -->
    <div id="userModal"
         class="users-modal"
         role="dialog"
         aria-modal="true"
         aria-labelledby="userModalTitle"
         hidden>

        <div class="users-dialog max-h-[90dvh] overflow-y-auto">
            <div class="users-toolbar">
                <h2 id="userModalTitle"
                    class="font-display text-xl font-bold">
                    Customer Detail
                </h2>

                <button id="close-user-modal"
                        class="users-btn users-btn-secondary"
                        type="button"
                        aria-label="Close">
                    ✕
                </button>
            </div>

            <dl id="user-detail" class="users-detail"></dl>

                <section class="mt-6 border-t border-slate-200 pt-5">

                    <h3 class="mb-3 text-base font-semibold">
                        Identity Document
                    </h3>

                    <!-- Status Message untuk verifikasi identitas -->
                    <p
                        id="identity-document-message"
                        class="users-muted mb-3"
                        role="status"
                        aria-live="polite"
                    ></p>

                    <!-- Preview Gambar Dokumen Identitas (KTP/SIM) -->
                    <img
                        id="identity-preview"
                        class="mx-auto max-h-96 w-full rounded-lg border border-slate-200 bg-slate-50 object-contain"
                        alt="Customer identity document"
                        hidden
                    >

                    <!-- Identity Review Actions: Tombol Approve/Reject identitas -->
                    <div
                        id="identity-review-actions"
                        class="mt-4 space-y-4"
                        hidden
                    >

                        <!-- Checkbox Konfirmasi: Admin konfirmasi sudah memeriksa dokumen -->
                        <label class="flex cursor-pointer items-start gap-3 text-sm">

                            <input
                                id="identity-confirmed"
                                type="checkbox"
                                class="mt-0.5 size-4 accent-indigo-600"
                            >

                            <span>
                                Saya sudah memeriksa dokumen dan
                                kesesuaian identitas customer.
                            </span>

                        </label>

                        <div class="flex flex-wrap justify-end gap-2">

                            <!-- Tombol Tolak Identitas -->
                            <button
                                id="reject-identity"
                                type="button"
                                class="users-btn border border-red-200 bg-red-50 text-red-700 hover:bg-red-100"
                                disabled
                            >
                                Reject Identity
                            </button>

                            <!-- Tombol Verifikasi Identitas -->
                            <button
                                id="approve-identity"
                                type="button"
                                class="users-btn"
                                disabled
                            >
                                Verify Identity
                            </button>

                        </div>

                        <!-- Form Alasan Penolakan (muncul saat klik Reject) -->
                        <div
                            id="identity-reject-form"
                            class="space-y-3 rounded-lg border border-red-200 bg-red-50 p-4"
                            hidden
                        >

                            <label
                                for="identity-reject-reason"
                                class="block text-sm font-semibold text-red-800"
                            >
                                Rejection Reason
                            </label>

                            <textarea
                                id="identity-reject-reason"
                                class="w-full resize-y rounded-md border border-red-200 bg-white p-3 text-sm"
                                rows="3"
                                minlength="5"
                                maxlength="255"
                                placeholder="Explain why the identity document was rejected..."
                            ></textarea>

                            <p class="text-xs text-red-700">
                                This reason will be displayed to the customer.
                            </p>

                            <div class="flex flex-wrap justify-end gap-2">

                                <button
                                    id="cancel-identity-reject"
                                    class="users-btn users-btn-secondary"
                                    type="button"
                                >
                                    Cancel
                                </button>

                                <button
                                    id="confirm-identity-reject"
                                    class="users-btn bg-red-600 text-white hover:bg-red-700"
                                    type="button"
                                    disabled
                                >
                                    Confirm Rejection
                                </button>

                            </div>

                        </div>

                    </div>

                    <!-- Error Message Container untuk verifikasi identitas -->
                    <p
                        id="identity-review-error"
                        class="mt-3 text-sm text-red-600"
                        role="alert"
                        hidden
                    ></p>

                </section>

            <div class="users-toolbar mt-6">
                <!-- Link ke halaman Orders untuk customer ini -->
                <a id="user-orders-link"
                   class="users-btn"
                   href="/admin/orders.php">
                    View Orders
                </a>

                <button id="close-user-bottom"
                        class="users-btn users-btn-secondary"
                        type="button">
                    Close
                </button>
            </div>
        </div>
    </div>
</body>
</html>