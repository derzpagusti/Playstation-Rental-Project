<?php
/**
 * @file orders.php
 * @description Halaman admin untuk manajemen pesanan/booking (Order Management).
 * Fitur: Pencarian, filter status, pagination, detail order modal, verifikasi pembayaran,
 * pengiriman (ship/deliver), pengembalian (return), pembatalan, dan refund.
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

// Helper function untuk badge status order
$statusBadge = static fn(string $status): string => match ($status) {
  'Pending Payment' => '<span class="badge badge-warning">Pending Payment</span>',
  'Awaiting Verification' => '<span class="badge badge-info">Awaiting Verification</span>',
  'Confirmed' => '<span class="badge badge-success">Confirmed</span>',
  'Delayed Delivery' => '<span class="badge badge-warning">Delayed Delivery</span>',
  'On Delivery' => '<span class="badge badge-info">On Delivery</span>',
  'Shipped' => '<span class="badge badge-primary">Shipped</span>',
  'Delivered' => '<span class="badge badge-success">Delivered</span>',
  'Rented' => '<span class="badge badge-primary">Rented</span>',
  'Completed' => '<span class="badge badge-success">Completed</span>',
  'Returned' => '<span class="badge badge-secondary">Returned</span>',
  'Cancelled' => '<span class="badge badge-danger">Cancelled</span>',
  'Refunded' => '<span class="badge badge-secondary">Refunded</span>',
  default => '<span class="badge badge-secondary">' . $esc($status) . '</span>',
};

?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Orders - NovaPS Admin</title>
  <link rel="icon" type="image/svg+xml" href="/assets/img/favicon.svg">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&family=Poppins:wght@600;700&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="<?= asset('/assets/css/tailwind.css') ?>">
  <meta name="admin-csrf" content="<?= $esc($_SESSION['admin_csrf']) ?>">

  <?php require __DIR__ . '/../../app/partials/popup-assets.php'; ?>

  <!-- Custom JS untuk halaman Orders (CRUD booking, verifikasi, ship, deliver, return, cancel, refund) -->
  <script src="<?= asset('/assets/js/admin-orders-ssr.js') ?>" defer></script>
</head>
<body class="min-h-screen bg-slate-100 text-slate-800">

  <!-- Render header admin dengan nama staff -->
  <?php render_admin_header((string) $staff['full_name']); ?>

  <div class="admin-shell">

    <!-- Render sidebar admin dengan menu 'orders' aktif -->
    <?php render_admin_sidebar('orders'); ?>

    <main class="orders-main">
      <!-- Page Header -->
      <header class="orders-header">
        <div>
          <h1 class="orders-title">Orders</h1>
          <p class="orders-subtitle">Manage customer bookings and rental orders</p>
        </div>
        <div class="orders-header-actions">
          <button id="refresh-orders" type="button" class="btn-secondary" aria-label="Refresh orders data">
            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/></svg>
            Refresh
          </button>
        </div>
      </header>

      <!-- Search & Filter Bar -->
      <section class="orders-filters" aria-label="Order filters">
        <div class="orders-search-wrap">
          <label for="orders-search" class="sr-only">Search orders</label>
          <input
            type="search"
            id="orders-search"
            class="orders-search-input"
            placeholder="Search order ID, customer, device..."
            aria-label="Search orders"
            maxlength="100"
          >
        </div>

        <div class="orders-filter-group">
          <label for="status-filter" class="sr-only">Filter by status</label>
          <select id="status-filter" class="orders-filter-select" aria-label="Filter by status">
            <option value="all">All Status</option>
            <option value="Pending Payment">Pending Payment</option>
            <option value="Awaiting Verification">Awaiting Verification</option>
            <option value="Confirmed">Confirmed</option>
            <option value="Delayed Delivery">Delayed Delivery</option>
            <option value="On Delivery">On Delivery</option>
            <option value="Shipped">Shipped</option>
            <option value="Delivered">Delivered</option>
            <option value="Rented">Rented</option>
            <option value="Completed">Completed</option>
            <option value="Returned">Returned</option>
            <option value="Cancelled">Cancelled</option>
            <option value="Refunded">Refunded</option>
          </select>

          <label for="date-filter" class="sr-only">Filter by date range</label>
          <select id="date-filter" class="orders-filter-select" aria-label="Filter by date range">
            <option value="all">All Time</option>
            <option value="today">Today</option>
            <option value="7">Last 7 Days</option>
            <option value="30">Last 30 Days</option>
            <option value="90">Last 90 Days</option>
            <option value="this-month">This Month</option>
            <option value="last-month">Last Month</option>
          </select>
        </div>
      </section>

      <!-- Orders Table -->
      <section class="orders-table-section" aria-label="Orders list">
        <div class="table-responsive">
          <table class="orders-table">
            <thead>
              <tr>
                <th>Order ID</th>
                <th>Customer</th>
                <th>Device</th>
                <th>Rental Period</th>
                <th>Total</th>
                <th>Status</th>
                <th>Payment</th>
                <th>Created</th>
                <th>Actions</th>
              </tr>
            </thead>
            <tbody id="orders-body">
              <tr>
                <td colspan="9" class="text-center text-slate-500 py-8">Loading orders...</td>
              </tr>
            </tbody>
          </table>
        </div>

        <!-- Empty State -->
        <p id="orders-empty" class="text-center text-slate-500 py-8 hidden">No orders found.</p>

        <!-- Pagination -->
        <div class="orders-pagination">
          <p id="orders-count" class="orders-count" aria-live="polite"></p>
          <div class="orders-pagination-actions">
            <button id="orders-prev" type="button" class="btn-secondary" aria-label="Previous page" disabled>&lsaquo; Previous</button>
            <span id="orders-page" class="orders-page" aria-live="polite">1 / 1</span>
            <button id="orders-next" type="button" class="btn-secondary" aria-label="Next page" disabled>Next &rsaquo;</button>
          </div>
        </div>
      </section>
    </main>
  </div>
  <!-- End Admin Shell -->

  <!-- Order Detail Modal -->
  <dialog id="order-modal" class="order-modal" aria-labelledby="order-modal-title" aria-modal="true">
    <div class="order-modal-header">
      <h2 id="order-modal-title" class="order-modal-title">Order Details</h2>
      <button id="order-modal-close" type="button" class="btn-secondary" aria-label="Close modal">&times;</button>
    </div>

    <div class="order-modal-body">
      <!-- Order Info Section -->
      <section class="order-section">
        <h3 class="order-section-title">Order Information</h3>
        <dl id="order-info" class="order-info-grid"></dl>
      </section>

      <!-- Customer Info Section -->
      <section class="order-section">
        <h3 class="order-section-title">Customer Information</h3>
        <dl id="customer-info" class="order-info-grid"></dl>
      </section>

      <!-- Device Info Section -->
      <section class="order-section">
        <h3 class="order-section-title">Device Information</h3>
        <dl id="device-info" class="order-info-grid"></dl>
      </section>

      <!-- Payment Proof Section -->
      <section class="order-section">
        <h3 class="order-section-title">Payment Proof</h3>
        <div id="payment-proof-container">
          <p id="payment-proof-message" class="text-slate-500 text-sm">Loading...</p>
          <div id="payment-proof-image" class="hidden">
            <img id="payment-proof-img" src="" alt="Payment proof" class="max-w-full h-auto rounded-lg border border-slate-200">
            <p class="mt-2 text-sm text-slate-500">Click image to view full size</p>
          </div>
        </div>
      </section>

      <!-- Delivery Info Section -->
      <section class="order-section">
        <h3 class="order-section-title">Delivery Information</h3>
        <dl id="delivery-info" class="order-info-grid"></dl>
      </section>

      <!-- Timeline/History Section -->
      <section class="order-section">
        <h3 class="order-section-title">Order Timeline</h3>
        <div id="order-timeline" class="order-timeline">
          <p class="text-slate-500 text-sm">Loading timeline...</p>
        </div>
      </section>
    </div>

    <!-- Modal Actions -->
    <div class="order-modal-footer">
      <div id="order-modal-actions" class="order-modal-actions">
        <!-- Action buttons akan di-generate dinamis berdasarkan status order -->
      </div>
      <button id="order-modal-dismiss" type="button" class="btn-primary">Close</button>
    </div>
  </dialog>

  <!-- Verification Modal (untuk verifikasi pembayaran) -->
  <dialog id="verify-modal" class="verify-modal" aria-labelledby="verify-modal-title" aria-modal="true">
    <div class="verify-modal-header">
      <h2 id="verify-modal-title" class="verify-modal-title">Verify Payment</h2>
      <button id="verify-modal-close" type="button" class="btn-secondary" aria-label="Close modal">&times;</button>
    </div>

    <form id="verify-form" class="verify-modal-body" novalidate>
      <input type="hidden" name="csrf" value="<?= $esc($_SESSION['admin_csrf']) ?>">
      <input type="hidden" name="booking_id" id="verify-booking-id">

      <div class="verify-proof-section">
        <h3 class="verify-section-title">Payment Proof</h3>
        <div id="verify-proof-image" class="verify-proof-image">
          <img id="verify-proof-img" src="" alt="Payment proof" class="max-w-full h-auto rounded-lg border border-slate-200">
        </div>
      </div>

      <div class="verify-fields">
        <div class="verify-field">
          <label for="verify-amount" class="verify-label">Verified Amount (Rp)</label>
          <input
            type="number"
            id="verify-amount"
            name="amount"
            class="verify-input"
            min="1"
            step="1"
            required
            placeholder="Enter verified amount"
          >
        </div>

        <div class="verify-field">
          <label for="verify-notes" class="verify-label">Admin Notes (Optional)</label>
          <textarea
            id="verify-notes"
            name="notes"
            class="verify-textarea"
            rows="3"
            placeholder="Additional notes for customer..."
            maxlength="500"
          ></textarea>
        </div>
      </div>

      <p id="verify-error" class="verify-error hidden" role="alert"></p>

      <div class="verify-modal-footer">
        <button type="button" id="verify-reject" class="btn-danger">Reject Payment</button>
        <button type="submit" id="verify-approve" class="btn-success">Approve Payment</button>
      </div>
    </form>
  </dialog>

  <!-- Ship Modal (untuk konfirmasi pengiriman) -->
  <dialog id="ship-modal" class="ship-modal" aria-labelledby="ship-modal-title" aria-modal="true">
    <div class="ship-modal-header">
      <h2 id="ship-modal-title" class="ship-modal-title">Confirm Shipment</h2>
      <button id="ship-modal-close" type="button" class="btn-secondary" aria-label="Close modal">&times;</button>
    </div>

    <form id="ship-form" class="ship-modal-body" novalidate>
      <input type="hidden" name="csrf" value="<?= $esc($_SESSION['admin_csrf']) ?>">
      <input type="hidden" name="booking_id" id="ship-booking-id">

      <div class="ship-field">
        <label for="ship-tracking" class="ship-label">Tracking Number (Optional)</label>
        <input
          type="text"
          id="ship-tracking"
          name="tracking_number"
          class="ship-input"
          placeholder="Enter tracking number if available"
          maxlength="100"
        >
      </div>

      <div class="ship-field">
        <label for="ship-courier" class="ship-label">Courier (Optional)</label>
        <input
          type="text"
          id="ship-courier"
          name="courier"
          class="ship-input"
          placeholder="e.g., JNE, J&T, SiCepat"
          maxlength="50"
        >
      </div>

      <div class="ship-field">
        <label for="ship-notes" class="ship-label">Shipping Notes (Optional)</label>
        <textarea
          id="ship-notes"
          name="notes"
          class="ship-textarea"
          rows="3"
          placeholder="Additional shipping notes..."
          maxlength="500"
        ></textarea>
      </div>

      <p id="ship-error" class="ship-error hidden" role="alert"></p>

      <div class="ship-modal-footer">
        <button type="button" id="ship-cancel" class="btn-secondary">Cancel</button>
        <button type="submit" id="ship-confirm" class="btn-primary">Confirm Shipment</button>
      </div>
    </form>
  </dialog>

  <!-- Deliver Modal (untuk konfirmasi pengiriman sampai) -->
  <dialog id="deliver-modal" class="deliver-modal" aria-labelledby="deliver-modal-title" aria-modal="true">
    <div class="deliver-modal-header">
      <h2 id="deliver-modal-title" class="deliver-modal-title">Confirm Delivery</h2>
      <button id="deliver-modal-close" type="button" class="btn-secondary" aria-label="Close modal">&times;</button>
    </div>

    <form id="deliver-form" class="deliver-modal-body" novalidate>
      <input type="hidden" name="csrf" value="<?= $esc($_SESSION['admin_csrf']) ?>">
      <input type="hidden" name="booking_id" id="deliver-booking-id">

      <div class="deliver-field">
        <label for="deliver-notes" class="deliver-label">Delivery Notes (Optional)</label>
        <textarea
          id="deliver-notes"
          name="notes"
          class="deliver-textarea"
          rows="3"
          placeholder="Delivery confirmation notes..."
          maxlength="500"
        ></textarea>
      </div>

      <p id="deliver-error" class="deliver-error hidden" role="alert"></p>

      <div class="deliver-modal-footer">
        <button type="button" id="deliver-cancel" class="btn-secondary">Cancel</button>
        <button type="submit" id="deliver-confirm" class="btn-primary">Confirm Delivery</button>
      </div>
    </form>
  </dialog>

  <!-- Return Modal (untuk konfirmasi pengembalian) -->
  <dialog id="return-modal" class="return-modal" aria-labelledby="return-modal-title" aria-modal="true">
    <div class="return-modal-header">
      <h2 id="return-modal-title" class="return-modal-title">Confirm Return</h2>
      <button id="return-modal-close" type="button" class="btn-secondary" aria-label="Close modal">&times;</button>
    </div>

    <form id="return-form" class="return-modal-body" novalidate>
      <input type="hidden" name="csrf" value="<?= $esc($_SESSION['admin_csrf']) ?>">
      <input type="hidden" name="booking_id" id="return-booking-id">
      <input type="hidden" name="rental_id" id="return-rental-id">

      <div class="return-field">
        <label for="return-condition" class="return-label">Device Condition</label>
        <select id="return-condition" name="condition" class="return-select" required>
          <option value="">Select condition</option>
          <option value="Good">Good - No issues</option>
          <option value="Minor Damage">Minor Damage</option>
          <option value="Major Damage">Major Damage</option>
        </select>
      </div>

      <div class="return-field">
        <label for="return-notes" class="return-label">Return Notes (Optional)</label>
        <textarea
          id="return-notes"
          name="notes"
          class="return-textarea"
          rows="3"
          placeholder="Notes about device condition, accessories, etc."
          maxlength="500"
        ></textarea>
      </div>

      <p id="return-error" class="return-error hidden" role="alert"></p>

      <div class="return-modal-footer">
        <button type="button" id="return-cancel" class="btn-secondary">Cancel</button>
        <button type="submit" id="return-confirm" class="btn-primary">Confirm Return</button>
      </div>
    </form>
  </dialog>

  <!-- Cancel Modal (untuk pembatalan order) -->
  <dialog id="cancel-modal" class="cancel-modal" aria-labelledby="cancel-modal-title" aria-modal="true">
    <div class="cancel-modal-header">
      <h2 id="cancel-modal-title" class="cancel-modal-title">Cancel Order</h2>
      <button id="cancel-modal-close" type="button" class="btn-secondary" aria-label="Close modal">&times;</button>
    </div>

    <form id="cancel-form" class="cancel-modal-body" novalidate>
      <input type="hidden" name="csrf" value="<?= $esc($_SESSION['admin_csrf']) ?>">
      <input type="hidden" name="booking_id" id="cancel-booking-id">

      <div class="cancel-field">
        <label for="cancel-reason" class="cancel-label">Cancellation Reason <span class="text-red-500">*</span></label>
        <textarea
          id="cancel-reason"
          name="reason"
          class="cancel-textarea"
          rows="4"
          required
          minlength="10"
          maxlength="500"
          placeholder="Explain why this order is being cancelled..."
        ></textarea>
      </div>

      <p class="text-xs text-slate-500 mb-4">This action cannot be undone. The customer will be notified.</p>

      <p id="cancel-error" class="cancel-error hidden" role="alert"></p>

      <div class="cancel-modal-footer">
        <button type="button" id="cancel-cancel" class="btn-secondary">Keep Order</button>
        <button type="submit" id="cancel-confirm" class="btn-danger">Cancel Order</button>
      </div>
    </form>
  </dialog>

  <!-- Refund Modal (untuk proses refund) -->
  <dialog id="refund-modal" class="refund-modal" aria-labelledby="refund-modal-title" aria-modal="true">
    <div class="refund-modal-header">
      <h2 id="refund-modal-title" class="refund-modal-title">Process Refund</h2>
      <button id="refund-modal-close" type="button" class="btn-secondary" aria-label="Close modal">&times;</button>
    </div>

    <form id="refund-form" class="refund-modal-body" novalidate>
      <input type="hidden" name="csrf" value="<?= $esc($_SESSION['admin_csrf']) ?>">
      <input type="hidden" name="booking_id" id="refund-booking-id">

      <div class="refund-field">
        <label for="refund-amount" class="refund-label">Refund Amount (Rp) <span class="text-red-500">*</span></label>
        <input
          type="number"
          id="refund-amount"
          name="amount"
          class="refund-input"
          min="1"
          step="1"
          required
          placeholder="Enter refund amount"
        >
        <p id="refund-max-hint" class="text-xs text-slate-500 mt-1"></p>
      </div>

      <div class="refund-field">
        <label for="refund-reason" class="refund-label">Refund Reason <span class="text-red-500">*</span></label>
        <textarea
          id="refund-reason"
          name="reason"
          class="refund-textarea"
          rows="4"
          required
          minlength="10"
          maxlength="500"
          placeholder="Explain the reason for this refund..."
        ></textarea>
      </div>

      <p class="text-xs text-slate-500 mb-4">This action cannot be undone. The customer will be notified.</p>

      <p id="refund-error" class="refund-error hidden" role="alert"></p>

      <div class="refund-modal-footer">
        <button type="button" id="refund-cancel" class="btn-secondary">Cancel</button>
        <button type="submit" id="refund-confirm" class="btn-danger">Process Refund</button>
      </div>
    </form>
  </dialog>

</body>
</html>