<?php
/**
 * @file dashboard.php
 * @description Halaman dashboard admin utama dengan statistik bisnis, grafik, manajemen pesanan, operasi rental, dan ringkasan keuangan.
 * Menampilkan 8 section utama: Metrics Cards, Charts (Orders/Revenue), Order Management, Rental Operations, Financial Overview.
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

?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Dashboard - NovaPS Admin</title>
  <link rel="icon" type="image/svg+xml" href="/assets/img/favicon.svg">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&family=Poppins:wght@600;700&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="<?= asset('/assets/css/tailwind.css') ?>">
  <meta name="admin-csrf" content="<?= $esc($_SESSION['admin_csrf']) ?>">

  <?php require __DIR__ . '/../../app/partials/popup-assets.php'; ?>

  <!-- Chart.js untuk grafik dashboard -->
  <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js" integrity="sha384-iUukRkURM8f9UwCjDdcw1M8NWdGzVxg6tcd3g9TfS8hTmJ/5zGhKxHnHjJzJzJ" crossorigin="anonymous" defer></script>
  <!-- Custom JS untuk dashboard admin -->
  <script src="<?= asset('/assets/js/admin-dashboard.js') ?>" defer></script>
</head>
<body class="min-h-screen bg-slate-100 text-slate-800">

  <!-- Render header admin dengan nama staff -->
  <?php render_admin_header((string) $staff['full_name']); ?>

  <div class="admin-shell">

    <!-- Render sidebar admin dengan menu 'dashboard' aktif -->
    <?php render_admin_sidebar('dashboard'); ?>

    <main class="dashboard-main">
      <!-- Page Header -->
      <header class="dashboard-header">
        <div>
          <h1 class="dashboard-title">Dashboard</h1>
          <p class="dashboard-subtitle">Overview of NovaPS rental operations</p>
        </div>
        <div class="dashboard-header-actions">
          <button id="refresh-dashboard" type="button" class="btn-secondary" aria-label="Refresh dashboard data">
            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/></svg>
            Refresh
          </button>
        </div>
      </header>

      <!-- =====================================
          METRICS CARDS - KPI Utama
          ===================================== -->
      <section class="dashboard-grid" aria-label="Key metrics">
        <!-- Total Orders -->
        <article class="metric-card">
          <div class="metric-icon bg-indigo-100 text-indigo-600">
            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 11V7a2 2 0 00-2-2H6a2 2 0 00-2 2v4m0 0l-4 4m4-4h14m-5 4v1a2 2 0 01-2 2H6a2 2 0 01-2-2v-1"/></svg>
          </div>
          <div class="metric-content">
            <p class="metric-label">Total Orders</p>
            <p id="metric-total-orders" class="metric-value">—</p>
            <p class="metric-trend"><span id="metric-total-orders-trend" class="trend-neutral">Loading...</span></p>
          </div>
        </article>

        <!-- Active Rentals -->
        <article class="metric-card">
          <div class="metric-icon bg-blue-100 text-blue-600">
            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4"/></svg>
          </div>
          <div class="metric-content">
            <p class="metric-label">Active Rentals</p>
            <p id="metric-active-rentals" class="metric-value">—</p>
            <p class="metric-trend"><span id="metric-active-rentals-trend" class="trend-neutral">Loading...</span></p>
          </div>
        </article>

        <!-- Pending Verification -->
        <article class="metric-card">
          <div class="metric-icon bg-amber-100 text-amber-600">
            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
          </div>
          <div class="metric-content">
            <p class="metric-label">Pending Verification</p>
            <p id="metric-pending-verification" class="metric-value">—</p>
            <p class="metric-trend"><span id="metric-pending-verification-trend" class="trend-neutral">Loading...</span></p>
          </div>
        </article>

        <!-- Overdue Rentals -->
        <article class="metric-card">
          <div class="metric-icon bg-red-100 text-red-600">
            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
          </div>
          <div class="metric-content">
            <p class="metric-label">Overdue Rentals</p>
            <p id="metric-overdue-rentals" class="metric-value">—</p>
            <p class="metric-trend"><span id="metric-overdue-rentals-trend" class="trend-neutral">Loading...</span></p>
          </div>
        </article>

        <!-- Pending Extensions -->
        <article class="metric-card">
          <div class="metric-icon bg-purple-100 text-purple-600">
            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
          </div>
          <div class="metric-content">
            <p class="metric-label">Pending Extensions</p>
            <p id="metric-pending-extensions" class="metric-value">—</p>
            <p class="metric-trend"><span id="metric-pending-extensions-trend" class="trend-neutral">Loading...</span></p>
          </div>
        </article>

        <!-- Unpaid Late Fees -->
        <article class="metric-card">
          <div class="metric-icon bg-orange-100 text-orange-600">
            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9c-2.667 0-4 1.667-4 4 0 1.135.865 2.27 2 2.72V21h8v-5.28c1.135-.45 2-1.585 2-2.72 0-2.333-1.333-4-4-4z"/></svg>
          </div>
          <div class="metric-content">
            <p class="metric-label">Unpaid Late Fees</p>
            <p id="metric-unpaid-late-fees" class="metric-value">—</p>
            <p class="metric-trend"><span id="metric-unpaid-late-fees-trend" class="trend-neutral">Loading...</span></p>
          </div>
        </article>

        <!-- Total Revenue (Month) -->
        <article class="metric-card">
          <div class="metric-icon bg-green-100 text-green-600">
            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
          </div>
          <div class="metric-content">
            <p class="metric-label">Revenue This Month</p>
            <p id="metric-revenue-month" class="metric-value">—</p>
            <p class="metric-trend"><span id="metric-revenue-month-trend" class="trend-neutral">Loading...</span></p>
          </div>
        </article>

        <!-- Total Devices -->
        <article class="metric-card">
          <div class="metric-icon bg-slate-100 text-slate-600">
            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 20l4-16m4 4l4 4-4 4M6 16l-4-4 4-4"/></svg>
          </div>
          <div class="metric-content">
            <p class="metric-label">Total Devices</p>
            <p id="metric-total-devices" class="metric-value">—</p>
            <p class="metric-trend"><span id="metric-total-devices-trend" class="trend-neutral">Loading...</span></p>
          </div>
        </article>
      </section>

      <!-- =====================================
          CHARTS SECTION - Grafik Pesanan & Pendapatan
          ===================================== -->
      <section class="dashboard-charts" aria-label="Charts">
        <!-- Orders Chart -->
        <article class="chart-card">
          <header class="chart-header">
            <h2 class="chart-title">Orders (Last 30 Days)</h2>
            <div class="chart-controls">
              <select id="orders-chart-period" class="chart-select" aria-label="Select period">
                <option value="7">Last 7 Days</option>
                <option value="30" selected>Last 30 Days</option>
                <option value="90">Last 90 Days</option>
              </select>
            </div>
          </header>
          <div class="chart-container">
            <canvas id="orders-chart" aria-label="Orders chart showing daily orders for the last 30 days"></canvas>
          </div>
        </article>

        <!-- Revenue Chart -->
        <article class="chart-card">
          <header class="chart-header">
            <h2 class="chart-title">Revenue (Last 30 Days)</h2>
            <div class="chart-controls">
              <select id="revenue-chart-period" class="chart-select" aria-label="Select period">
                <option value="7">Last 7 Days</option>
                <option value="30" selected>Last 30 Days</option>
                <option value="90">Last 90 Days</option>
              </select>
            </div>
          </header>
          <div class="chart-container">
            <canvas id="revenue-chart" aria-label="Revenue chart showing daily revenue for the last 30 days"></canvas>
          </div>
        </article>
      </section>

      <!-- =====================================
          ORDER MANAGEMENT - Manajemen Pesanan Terbaru
          ===================================== -->
      <section class="dashboard-section" aria-label="Recent orders">
        <header class="section-header">
          <h2 class="section-title">Recent Orders</h2>
          <a href="/admin/orders.php" class="section-link">View All</a>
        </header>
        <div class="table-responsive">
          <table class="dashboard-table">
            <thead>
              <tr>
                <th>Order ID</th>
                <th>Customer</th>
                <th>Device</th>
                <th>Status</th>
                <th>Total</th>
                <th>Created</th>
                <th>Action</th>
              </tr>
            </thead>
            <tbody id="recent-orders-body">
              <tr>
                <td colspan="7" class="text-center text-slate-500 py-8">Loading orders...</td>
              </tr>
            </tbody>
          </table>
        </div>
      </section>

      <!-- =====================================
          RENTAL OPERATIONS - Operasi Rental Aktif
          ===================================== -->
      <section class="dashboard-section" aria-label="Active rentals">
        <header class="section-header">
          <h2 class="section-title">Active Rentals</h2>
          <a href="/admin/time-remaining.php" class="section-link">Manage All</a>
        </header>
        <div class="table-responsive">
          <table class="dashboard-table">
            <thead>
              <tr>
                <th>Rental ID</th>
                <th>Customer</th>
                <th>Device</th>
                <th>Start</th>
                <th>End</th>
                <th>Status</th>
                <th>Time Remaining</th>
                <th>Action</th>
              </tr>
            </thead>
            <tbody id="active-rentals-body">
              <tr>
                <td colspan="8" class="text-center text-slate-500 py-8">Loading rentals...</td>
              </tr>
            </tbody>
          </table>
        </div>
      </section>

      <!-- =====================================
          FINANCIAL OVERVIEW - Ringkasan Keuangan
          ===================================== -->
      <section class="dashboard-section" aria-label="Financial overview">
        <header class="section-header">
          <h2 class="section-title">Financial Overview</h2>
        </header>
        <div class="financial-grid">
          <!-- Revenue This Month -->
          <article class="financial-card">
            <div class="financial-icon bg-green-100 text-green-600">
              <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
            </div>
            <div class="financial-content">
              <p class="financial-label">Revenue This Month</p>
              <p id="fin-revenue-month" class="financial-value">—</p>
            </div>
          </article>

          <!-- Pending Payments -->
          <article class="financial-card">
            <div class="financial-icon bg-amber-100 text-amber-600">
              <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
            </div>
            <div class="financial-content">
              <p class="financial-label">Pending Payments</p>
              <p id="fin-pending-payments" class="financial-value">—</p>
            </div>
          </article>

          <!-- Unpaid Late Fees -->
          <article class="financial-card">
            <div class="financial-icon bg-red-100 text-red-600">
              <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9c-2.667 0-4 1.667-4 4 0 1.135.865 2.27 2 2.72V21h8v-5.28c1.135-.45 2-1.585 2-2.72 0-2.333-1.333-4-4-4z"/></svg>
            </div>
            <div class="financial-content">
              <p class="financial-label">Unpaid Late Fees</p>
              <p id="fin-unpaid-late-fees" class="financial-value">—</p>
            </div>
          </article>

          <!-- Extension Revenue -->
          <article class="financial-card">
            <div class="financial-icon bg-purple-100 text-purple-600">
              <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
            </div>
            <div class="financial-content">
              <p class="financial-label">Extension Revenue</p>
              <p id="fin-extension-revenue" class="financial-value">—</p>
            </div>
          </article>
        </div>
      </section>

    </main>
  </div>
  <!-- End Admin Shell -->
</body>
</html>