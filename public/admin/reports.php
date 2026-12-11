<?php
/**
 * @file reports.php
 * @description Halaman admin untuk laporan bisnis (Business Reports).
 * Fitur: Filter periode (7/30/90 hari, custom), load laporan via AJAX,
 * tampilkan ringkasan metrik (total pesanan, pendapatan, rata-rata order, dll),
 * grafik tren pesanan & pendapatan (Chart.js), tabel detail pesanan dengan pagination,
 * dan export CSV/PDF.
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
$date = static fn($ts): string => (new DateTime($ts, new DateTimeZone('Asia/Jakarta')))->format('d M Y');

?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Reports - NovaPS Admin</title>
  <link rel="icon" type="image/svg+xml" href="/assets/img/favicon.svg">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&family=Poppins:wght@600;700&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="<?= asset('/assets/css/tailwind.css') ?>">
  <meta name="admin-csrf" content="<?= $esc($_SESSION['admin_csrf']) ?>">

  <?php require __DIR__ . '/../../app/partials/popup-assets.php'; ?>

  <!-- Chart.js untuk grafik laporan -->
  <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js" integrity="sha384-iUukRkURM8f9UwCjDdcw1M8NWdGzVxg6tcd3g9TfS8hTmJ/5zGhKxHnHjJzJzJ" crossorigin="anonymous" defer></script>
  <!-- Custom JS untuk halaman Reports -->
  <script src="<?= asset('/assets/js/admin-reports-ssr.js') ?>" defer></script>
</head>
<body class="min-h-screen bg-slate-100 text-slate-800">

  <!-- Render header admin dengan nama staff -->
  <?php render_admin_header((string) $staff['full_name']); ?>

  <div class="admin-shell">

    <!-- Render sidebar admin dengan menu 'reports' aktif -->
    <?php render_admin_sidebar('reports'); ?>

    <main class="reports-main">
      <!-- Page Header -->
      <header class="reports-header">
        <div>
          <h1 class="reports-title">Business Reports</h1>
          <p class="reports-subtitle">Analyze rental performance and revenue trends</p>
        </div>
      </header>

      <!-- Period Filter Section -->
      <section class="reports-filters" aria-label="Report period filter">
        <div class="reports-filter-group">
          <label for="period-preset" class="sr-only">Select period preset</label>
          <select id="period-preset" class="reports-filter-select" aria-label="Select period preset">
            <option value="7">Last 7 Days</option>
            <option value="30" selected>Last 30 Days</option>
            <option value="90">Last 90 Days</option>
            <option value="custom">Custom Range</option>
          </select>
        </div>

        <!-- Custom Date Range (hidden by default, shown when 'custom' selected) -->
        <div id="custom-date-range" class="reports-custom-date hidden">
          <div class="reports-date-input">
            <label for="date-from" class="sr-only">From date</label>
            <input
              type="date"
              id="date-from"
              class="reports-filter-select"
              aria-label="From date"
              max="<?= (new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta')))->format('Y-m-d') ?>"
            >
          </div>
          <span class="reports-date-separator" aria-hidden="true">to</span>
          <div class="reports-date-input">
            <label for="date-to" class="sr-only">To date</label>
            <input
              type="date"
              id="date-to"
              class="reports-filter-select"
              aria-label="To date"
              max="<?= (new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta')))->format('Y-m-d') ?>"
            >
          </div>
        </div>

        <button id="load-report" type="button" class="btn-primary" aria-label="Load report">
          <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"/></svg>
          Load Report
        </button>

        <div class="reports-export-group">
          <button id="export-csv" type="button" class="btn-secondary" aria-label="Export to CSV" disabled>
            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/></svg>
            CSV
          </button>
          <button id="export-pdf" type="button" class="btn-secondary" aria-label="Export to PDF" disabled>
            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 21h10a2 2 0 002-2V9.414a1 1 0 00-.293-.707l-5.414-5.414A1 1 0 0012.586 3H7a2 2 0 00-2 2v14a2 2 0 002 2z"/></svg>
            PDF
          </button>
        </div>
      </section>

      <!-- Report Status Message -->
      <p id="reports-message" class="reports-message" role="status" aria-live="polite" hidden></p>

      <!-- Summary Metrics Cards -->
      <section id="reports-summary" class="reports-summary hidden" aria-label="Report summary metrics">
        <article class="summary-card">
          <div class="summary-icon bg-indigo-100 text-indigo-600">
            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4"/></svg>
          </div>
          <div class="summary-content">
            <p class="summary-label">Total Orders</p>
            <p id="summary-total-orders" class="summary-value">—</p>
          </div>
        </article>

        <article class="summary-card">
          <div class="summary-icon bg-green-100 text-green-600">
            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
          </div>
          <div class="summary-content">
            <p class="summary-label">Total Revenue</p>
            <p id="summary-total-revenue" class="summary-value">—</p>
          </div>
        </article>

        <article class="summary-card">
          <div class="summary-icon bg-blue-100 text-blue-600">
            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
          </div>
          <div class="summary-content">
            <p class="summary-label">Avg. Order Value</p>
            <p id="summary-avg-order" class="summary-value">—</p>
          </div>
        </article>

        <article class="summary-card">
          <div class="summary-icon bg-purple-100 text-purple-600">
            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
          </div>
          <div class="summary-content">
            <p class="summary-label">Extension Revenue</p>
            <p id="summary-ext-revenue" class="summary-value">—</p>
          </div>
        </article>

        <article class="summary-card">
          <div class="summary-icon bg-amber-100 text-amber-600">
            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
          </div>
          <div class="summary-content">
            <p class="summary-label">Late Fee Revenue</p>
            <p id="summary-late-revenue" class="summary-value">—</p>
          </div>
        </article>

        <article class="summary-card">
          <div class="summary-icon bg-red-100 text-red-600">
            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9c-2.667 0-4 1.667-4 4 0 1.135.865 2.27 2 2.72V21h8v-5.28c1.135-.45 2-1.585 2-2.72 0-2.333-1.333-4-4-4z"/></svg>
          </div>
          <div class="summary-content">
            <p class="summary-label">Refund Amount</p>
            <p id="summary-refund" class="summary-value">—</p>
          </div>
        </article>
      </section>

      <!-- Charts Section -->
      <section id="reports-charts" class="reports-charts hidden" aria-label="Report charts">
        <!-- Orders Trend Chart -->
        <article class="chart-card">
          <header class="chart-header">
            <h2 class="chart-title">Orders Trend</h2>
          </header>
          <div class="chart-container">
            <canvas id="orders-trend-chart" aria-label="Orders trend chart showing daily orders"></canvas>
          </div>
        </article>

        <!-- Revenue Trend Chart -->
        <article class="chart-card">
          <header class="chart-header">
            <h2 class="chart-title">Revenue Trend</h2>
          </header>
          <div class="chart-container">
            <canvas id="revenue-trend-chart" aria-label="Revenue trend chart showing daily revenue"></canvas>
          </div>
        </article>
      </section>

      <!-- Orders Detail Table -->
      <section id="reports-table-section" class="reports-table-section hidden" aria-label="Orders detail table">
        <header class="reports-table-header">
          <h2 class="reports-table-title">Order Details</h2>
          <div class="reports-table-search">
            <label for="reports-search" class="sr-only">Search orders</label>
            <input
              type="search"
              id="reports-search"
              class="reports-search-input"
              placeholder="Search order ID, customer, device..."
              aria-label="Search orders"
              maxlength="100"
            >
          </div>
        </header>

        <div class="table-responsive">
          <table class="reports-table">
            <thead>
              <tr>
                <th>Order ID</th>
                <th>Date</th>
                <th>Customer</th>
                <th>Device</th>
                <th>Rental Days</th>
                <th>Rental Fee</th>
                <th>Delivery Fee</th>
                <th>Late Fees</th>
                <th>Extension Fees</th>
                <th>Refunds</th>
                <th>Net Total</th>
                <th>Status</th>
              </tr>
            </thead>
            <tbody id="reports-table-body">
              <tr>
                <td colspan="12" class="text-center text-slate-500 py-8">No data loaded</td>
              </tr>
            </tbody>
          </table>
        </div>

        <!-- Empty State -->
        <p id="reports-table-empty" class="text-center text-slate-500 py-8 hidden">No orders found for this period.</p>

        <!-- Pagination -->
        <div class="reports-pagination">
          <p id="reports-table-count" class="reports-count" aria-live="polite"></p>
          <div class="reports-pagination-actions">
            <button id="reports-prev" type="button" class="btn-secondary" aria-label="Previous page" disabled>&lsaquo; Previous</button>
            <span id="reports-page" class="reports-page" aria-live="polite">1 / 1</span>
            <button id="reports-next" type="button" class="btn-secondary" aria-label="Next page" disabled>Next &rsaquo;</button>
          </div>
        </div>
      </section>

      <!-- Initial State: Belum load report -->
      <section id="reports-initial" class="reports-initial" aria-label="Initial state">
        <div class="reports-empty-state">
          <svg class="reports-empty-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"/></svg>
          <h2 class="reports-empty-title">No Report Loaded</h2>
          <p class="reports-empty-text">Select a period and click "Load Report" to view business analytics.</p>
        </div>
      </section>
    </main>
  </div>
  <!-- End Admin Shell -->
</body>
</html>