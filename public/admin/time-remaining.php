<?php
/**
 * @file time-remaining.php
 * @description Halaman admin untuk manajemen waktu rental (Rental Time Management).
 * Fitur: Menampilkan rental aktif, rental terlambat (overdue), denda keterlambatan (late fees),
 * dan permintaan perpanjangan (extensions) dalam 4 tab terpisah.
 * Termasuk modal detail untuk verifikasi pembayaran denda, approve/reject perpanjangan,
 * dan konfirmasi pembayaran perpanjangan.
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
if (!is_array($auth) || (int)($auth['user_id'] ?? 0) < 1) {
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
  "SELECT full_name, role FROM users WHERE user_id = :id AND role IN ('admin','owner')"
);

$stmt->execute(['id' => (int)$auth['user_id']]);

$staff = $stmt->fetch(PDO::FETCH_ASSOC);

// Jika user tidak ditemukan di DB atau role tidak cocok, hapus session dan redirect ke login
if (!$staff || $staff['role'] !== $auth['role']) {
  unset($_SESSION['auth']);
  header('Location: /admin/login.php');
  exit;
}

// Generate CSRF token untuk admin panel jika belum ada
$_SESSION['admin_csrf'] ??= bin2hex(random_bytes(32));

// Helper function untuk escaping output HTML (mencegah XSS)
$esc = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');

// Helper function untuk format rupiah
$fmt = static fn($n): string => 'Rp ' . number_format((float)$n, 0, ',', '.');

// Helper function untuk format tanggal Indonesia
$date = static fn($ts): string => (new DateTime($ts, new DateTimeZone('Asia/Jakarta')))->format('d M Y H:i');

// Helper function untuk format durasi (jam/menit)
$duration = static fn(int $seconds): string => {
  if ($seconds < 0) return 'Expired';
  $h = floor($seconds / 3600);
  $m = floor(($seconds % 3600) / 60);
  if ($h > 0) return "{$h}h {$m}m";
  return "{$m}m";
};

?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Rental Time - NovaPS Admin</title>
  <link rel="icon" type="image/svg+xml" href="/assets/img/favicon.svg">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&family=Poppins:wght@600;700&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="<?= asset('/assets/css/tailwind.css') ?>">
  <meta name="admin-csrf" content="<?= $esc($_SESSION['admin_csrf']) ?>">

  <?php require __DIR__ . '/../../app/partials/popup-assets.php'; ?>

  <!-- Custom JS untuk halaman Time Remaining (rental aktif, overdue, late fees, extensions) -->
  <script src="<?= asset('/assets/js/admin-time-remaining-ssr.js') ?>" defer></script>
</head>
<body class="min-h-screen bg-slate-100 text-slate-800">

  <!-- Render header admin dengan nama staff -->
  <?php render_admin_header((string) $staff['full_name']); ?>

  <div class="admin-shell">

    <!-- Render sidebar admin dengan menu 'time-remaining' aktif -->
    <?php render_admin_sidebar('time-remaining'); ?>

    <main class="time-main">
      <!-- Page Header -->
      <header class="time-header">
        <div>
          <h1 class="time-title">Rental Time Management</h1>
          <p class="time-subtitle">Monitor active rentals, overdue devices, late fees, and extensions</p>
        </div>
        <div class="time-header-actions">
          <button id="refresh-time" type="button" class="btn-secondary" aria-label="Refresh rental time data">
            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/></svg>
            Refresh
          </button>
        </div>
      </header>

      <!-- Tab Navigation -->
      <nav class="time-tabs" aria-label="Rental time views">
        <button type="button" class="time-tab" data-time-view="active" aria-pressed="true" aria-controls="active-view">Active Rentals</button>
        <button type="button" class="time-tab" data-time-view="overdue" aria-pressed="false" aria-controls="overdue-view">Overdue</button>
        <button type="button" class="time-tab" data-time-view="late-fees" aria-pressed="false" aria-controls="late-fees-view">Late Fees</button>
        <button type="button" class="time-tab" data-time-view="extensions" aria-pressed="false" aria-controls="extensions-view">Extensions</button>
      </nav>

      <!-- =====================================
          TAB 1: ACTIVE RENTALS
          ===================================== -->
      <section id="active-view" class="time-view-content" aria-label="Active rentals">
        <div class="time-toolbar">
          <h2 class="time-section-title">Active Rentals</h2>
          <p class="time-status">Devices currently rented out with time remaining</p>
        </div>

        <p id="active-message" class="time-message" role="status" aria-live="polite">Loading active rentals...</p>

        <div class="table-responsive">
          <table class="time-table">
            <thead>
              <tr>
                <th>Rental ID</th>
                <th>Customer</th>
                <th>Device</th>
                <th>Start Time</th>
                <th>End Time</th>
                <th>Time Remaining</th>
                <th>Status</th>
                <th>Actions</th>
              </tr>
            </thead>
            <tbody id="active-body">
              <tr>
                <td colspan="8" class="text-center text-slate-500 py-8">Loading...</td>
              </tr>
            </tbody>
          </table>
        </div>

        <p id="active-empty" class="time-empty hidden">No active rentals.</p>
      </section>

      <!-- =====================================
          TAB 2: OVERDUE RENTALS
          ===================================== -->
      <section id="overdue-view" class="time-view-content hidden" aria-label="Overdue rentals">
        <div class="time-toolbar">
          <h2 class="time-section-title">Overdue Rentals</h2>
          <p class="time-status">Rentals past their end time - immediate action required</p>
        </div>

        <p id="overdue-message" class="time-message" role="status" aria-live="polite">Loading overdue rentals...</p>

        <div class="table-responsive">
          <table class="time-table">
            <thead>
              <tr>
                <th>Rental ID</th>
                <th>Customer</th>
                <th>Device</th>
                <th>Due Time</th>
                <th>Overdue By</th>
                <th>Late Fee/Day</th>
                <th>Accrued Late Fee</th>
                <th>Actions</th>
              </tr>
            </thead>
            <tbody id="overdue-body">
              <tr>
                <td colspan="8" class="text-center text-slate-500 py-8">Loading...</td>
              </tr>
            </tbody>
          </table>
        </div>

        <p id="overdue-empty" class="time-empty hidden">No overdue rentals.</p>
      </section>

      <!-- =====================================
          TAB 3: LATE FEES (Unpaid)
          ===================================== -->
      <section id="late-fees-view" class="time-view-content hidden" aria-label="Unpaid late fees">
        <div class="time-toolbar">
          <h2 class="time-section-title">Unpaid Late Fees</h2>
          <p class="time-status">Late fees pending payment from customers</p>
        </div>

        <p id="late-fees-message" class="time-message" role="status" aria-live="polite">Loading late fees...</p>

        <div class="table-responsive">
          <table class="time-table">
            <thead>
              <tr>
                <th>Late Fee ID</th>
                <th>Customer</th>
                <th>Rental</th>
                <th>Device</th>
                <th>Days Late</th>
                <th>Fee/Day</th>
                <th>Total Fee</th>
                <th>Status</th>
                <th>Actions</th>
              </tr>
            </thead>
            <tbody id="late-fees-body">
              <tr>
                <td colspan="9" class="text-center text-slate-500 py-8">Loading...</td>
              </tr>
            </tbody>
          </table>
        </div>

        <p id="late-fees-empty" class="time-empty hidden">No unpaid late fees.</p>
      </section>

      <!-- =====================================
          TAB 4: EXTENSIONS (Pending)
          ===================================== -->
      <section id="extensions-view" class="time-view-content hidden" aria-label="Pending extensions">
        <div class="time-toolbar">
          <h2 class="time-section-title">Pending Extensions</h2>
          <p class="time-status">Customer requests for rental extension awaiting approval</p>
        </div>

        <p id="extensions-message" class="time-message" role="status" aria-live="polite">Loading extensions...</p>

        <div class="table-responsive">
          <table class="time-table">
            <thead>
              <tr>
                <th>Extension ID</th>
                <th>Customer</th>
                <th>Rental</th>
                <th>Device</th>
                <th>Current End</th>
                <th>Requested End</th>
                <th>Extra Days</th>
                <th>Extension Fee</th>
                <th>Status</th>
                <th>Actions</th>
              </tr>
            </thead>
            <tbody id="extensions-body">
              <tr>
                <td colspan="10" class="text-center text-slate-500 py-8">Loading...</td>
              </tr>
            </tbody>
          </table>
        </div>

        <p id="extensions-empty" class="time-empty hidden">No pending extensions.</p>
      </section>
    </main>
  </div>
  <!-- End Admin Shell -->

  <!-- =====================================
      MODAL: Late Fee Payment Verification
      ===================================== -->
  <dialog id="late-fee-modal" class="time-modal" aria-labelledby="late-fee-modal-title" aria-modal="true">
    <div class="time-modal-header">
      <h2 id="late-fee-modal-title" class="time-modal-title">Verify Late Fee Payment</h2>
      <button id="late-fee-modal-close" type="button" class="btn-secondary" aria-label="Close modal">&times;</button>
    </div>

    <form id="late-fee-form" class="time-modal-body" novalidate>
      <input type="hidden" name="csrf" value="<?= $esc($_SESSION['admin_csrf']) ?>">
      <input type="hidden" name="late_fee_id" id="late-fee-id">

      <div class="time-modal-info">
        <h3 class="time-modal-info-title">Late Fee Details</h3>
        <dl id="late-fee-details" class="time-modal-details"></dl>
      </div>

      <div class="time-modal-field">
        <label for="late-fee-verified-amount" class="time-modal-label">Verified Amount (Rp) <span class="text-red-500">*</span></label>
        <input
          type="number"
          id="late-fee-verified-amount"
          name="verified_amount"
          class="time-modal-input"
          min="1"
          step="1"
          required
          placeholder="Enter verified payment amount"
        >
      </div>

      <div class="time-modal-field">
        <label for="late-fee-notes" class="time-modal-label">Admin Notes (Optional)</label>
        <textarea
          id="late-fee-notes"
          name="notes"
          class="time-modal-textarea"
          rows="3"
          placeholder="Notes about payment verification..."
          maxlength="500"
        ></textarea>
      </div>

      <p id="late-fee-error" class="time-modal-error hidden" role="alert"></p>

      <div class="time-modal-footer">
        <button type="button" id="late-fee-reject" class="btn-danger">Reject Payment</button>
        <button type="submit" id="late-fee-approve" class="btn-success">Verify Payment</button>
      </div>
    </form>
  </dialog>

  <!-- =====================================
      MODAL: Extension Decision (Approve/Reject)
      ===================================== -->
  <dialog id="extension-decision-modal" class="time-modal" aria-labelledby="extension-decision-modal-title" aria-modal="true">
    <div class="time-modal-header">
      <h2 id="extension-decision-modal-title" class="time-modal-title">Extension Request</h2>
      <button id="extension-decision-modal-close" type="button" class="btn-secondary" aria-label="Close modal">&times;</button>
    </div>

    <div class="time-modal-body">
      <input type="hidden" name="csrf" value="<?= $esc($_SESSION['admin_csrf']) ?>">
      <input type="hidden" name="extension_id" id="extension-decision-id">

      <div class="time-modal-info">
        <h3 class="time-modal-info-title">Extension Details</h3>
        <dl id="extension-decision-details" class="time-modal-details"></dl>
      </div>

      <div class="time-modal-field">
        <label for="extension-decision-notes" class="time-modal-label">Admin Notes (Optional)</label>
        <textarea
          id="extension-decision-notes"
          name="notes"
          class="time-modal-textarea"
          rows="3"
          placeholder="Notes for customer..."
          maxlength="500"
        ></textarea>
      </div>

      <p id="extension-decision-error" class="time-modal-error hidden" role="alert"></p>

      <div class="time-modal-footer">
        <button type="button" id="extension-reject" class="btn-danger">Reject Extension</button>
        <button type="button" id="extension-approve" class="btn-success">Approve Extension</button>
      </div>
    </div>
  </dialog>

  <!-- =====================================
      MODAL: Extension Payment Verification
      ===================================== -->
  <dialog id="extension-payment-modal" class="time-modal" aria-labelledby="extension-payment-modal-title" aria-modal="true">
    <div class="time-modal-header">
      <h2 id="extension-payment-modal-title" class="time-modal-title">Verify Extension Payment</h2>
      <button id="extension-payment-modal-close" type="button" class="btn-secondary" aria-label="Close modal">&times;</button>
    </div>

    <form id="extension-payment-form" class="time-modal-body" novalidate>
      <input type="hidden" name="csrf" value="<?= $esc($_SESSION['admin_csrf']) ?>">
      <input type="hidden" name="extension_id" id="extension-payment-id">

      <div class="time-modal-info">
        <h3 class="time-modal-info-title">Extension Payment Details</h3>
        <dl id="extension-payment-details" class="time-modal-details"></dl>
      </div>

      <div class="time-modal-field">
        <label for="extension-payment-verified-amount" class="time-modal-label">Verified Amount (Rp) <span class="text-red-500">*</span></label>
        <input
          type="number"
          id="extension-payment-verified-amount"
          name="verified_amount"
          class="time-modal-input"
          min="1"
          step="1"
          required
          placeholder="Enter verified payment amount"
        >
      </div>

      <div class="time-modal-field">
        <label for="extension-payment-notes" class="time-modal-label">Admin Notes (Optional)</label>
        <textarea
          id="extension-payment-notes"
          name="notes"
          class="time-modal-textarea"
          rows="3"
          placeholder="Notes about payment verification..."
          maxlength="500"
        ></textarea>
      </div>

      <p id="extension-payment-error" class="time-modal-error hidden" role="alert"></p>

      <div class="time-modal-footer">
        <button type="button" id="extension-payment-reject" class="btn-danger">Reject Payment</button>
        <button type="submit" id="extension-payment-approve" class="btn-success">Verify Payment</button>
      </div>
    </form>
  </dialog>

</body>
</html>