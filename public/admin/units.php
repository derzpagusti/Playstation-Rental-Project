<?php
/**
 * @file units.php
 * @description Halaman admin untuk mengelola unit/inventaris perangkat PlayStation (PS3, PS4) dan jadwal penyewaan.
 * Halaman ini menyediakan dua view utama: Inventory (untuk mengelola stok, harga, status perangkat)
 * dan Schedule (untuk memantau jadwal reservasi menggunakan DayPilot Scheduler).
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

// Generate CSRF token untuk admin panel jika belum ada (digunakan untuk proteksi form)
$_SESSION['admin_csrf'] ??= bin2hex(random_bytes(32));

// Helper function untuk escaping output HTML (mencegah XSS)
$esc = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');

?>

<!doctype html>
<html lang="en">

<head>
  <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Manage Unit - NovaPS Admin</title>
        <link rel="icon" type="image/svg+xml" href="/assets/img/favicon.svg">
        <link rel="preconnect" href="https://fonts.googleapis.com">
        <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
        <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&family=Poppins:wght@600;700&display=swap" rel="stylesheet">
        <link rel="stylesheet" href="<?= asset('/assets/css/tailwind.css') ?>">
    <!-- CSRF token disimpan di meta tag untuk diakses JavaScript -->
    <meta name="admin-csrf" content="<?= $esc($_SESSION['admin_csrf']) ?>">

  <?php require __DIR__ . '/../../app/partials/popup-assets.php'; ?>

<!-- Day Pilot Lite - Library untuk scheduler/timeline view -->
  <script src="<?= asset('/assets/vendor/daypilot/daypilot-all.min.js') ?>" defer></script>

<!-- Custom JS untuk halaman Manage Units (inventory & schedule) -->
  <script src="<?= asset('/assets/js/admin-units-ssr.js') ?>" defer></script>

</head>

<body class="min-h-screen bg-slate-100 text-slate-800">

  <!-- Render header admin dengan nama staff -->
  <?php render_admin_header((string) $staff['full_name']); ?>

  <div class="admin-shell">

    <!-- Render sidebar admin dengan menu 'units' aktif -->
    <?php render_admin_sidebar('units'); ?>


  <main>

      <div class="units-page">

          <!-- Page Header -->
          <div class="units-toolbar">

              <div>
                  <h1 class="units-title">Manage Units</h1>

                  <p class="units-status">
                      Manage inventory and category pricing.
                  </p>
              </div>

              <button
                  id="add-device"
                  type="button"
                  class="units-primary"
                  disabled
              >
                  + Add Devices
              </button>

          </div>

          <!-- View Navigation: Toggle antara Inventory View dan Schedule View -->
           <nav class="units-view-tabs" aria-label="Inventory view">

            <button type="button" class="units-view-tab" data-units-view="inventory" aria-pressed="true" aria-controls="inventory-view">Inventory</button>

            <button type="button" class="units-view-tab" data-units-view="schedule" aria-pressed="false" aria-controls="schedule-view">Schedule</button>

           </nav>

        <!-- Inventory View -->
        <div id="inventory-view" class="units-view-content">

          <!-- Inventory Statistics: Ringkasan jumlah unit per status -->
          <section
              class="units-grid"
              aria-label="Device summary"
          >

              <div class="units-stat">
                  <span class="units-status">Total units</span>
                  <strong id="stat-total" class="units-number">—</strong>
              </div>

              <div class="units-stat">
                  <span class="units-status">Available now</span>
                  <strong id="stat-available" class="units-number">—</strong>
              </div>

              <div class="units-stat">
                  <span class="units-status">Booked / rented now</span>
                  <strong id="stat-rented" class="units-number">—</strong>
              </div>

              <div class="units-stat">
                  <span class="units-status">Maintenance</span>
                  <strong id="stat-maintenance" class="units-number">—</strong>
              </div>

          </section>


          <!-- Category Pricing: Kelola harga sewa harian per kategori (PS3, PS4) -->
          <section class="units-panel">

              <h2 class="units-heading">
                  Category Pricing
              </h2>

              <p class="units-status">
                  Manage the daily rental rate for each PlayStation category.
              </p>

              <div class="units-pricing-grid">

                  <?php foreach (['PS3', 'PS4'] as $category): ?>

                      <article
                          class="units-price-card"
                          data-price-card="<?= $category ?>"
                      >

                          <div class="units-toolbar">

                              <strong class="units-category-name">
                                  <?= $category ?>
                              </strong>

                              <span
                                  class="units-tag"
                                  data-price-count
                              >
                                  — units
                              </span>

                          </div>

                          <strong
                              class="units-category-price"
                              data-price-value
                          >
                              —
                          </strong>

                          <p
                              class="units-status"
                              data-price-note
                          >
                              Daily rental rate
                          </p>

                          <button
                              type="button"
                              class="units-secondary"
                              data-update-price="<?= $category ?>"
                              disabled
                          >
                              Update Price
                          </button>

                      </article>

                  <?php endforeach; ?>

              </div>

          </section>


          <!-- Device Inventory: Tabel daftar perangkat dengan search, filter, pagination -->
          <section class="units-panel">

              <div class="units-toolbar">

                  <h2 class="units-heading">
                      Device Inventory
                  </h2>

                  <button
                      id="reload-units"
                      type="button"
                      class="units-secondary"
                  >
                      Refresh
                  </button>

              </div>

              <!-- Search and Filter -->
              <div class="units-filter-bar">

                  <input
                      id="units-search"
                      type="search"
                      class="units-field units-search"
                      placeholder="Search device or inventory code..."
                      aria-label="Search devices"
                  />

                  <select
                      id="units-status-filter"
                      class="units-field"
                      aria-label="Filter device status"
                  >
                      <option value="all">All Status</option>
                      <option value="Available">Available now</option>
                      <option value="Rented">Booked / rented now</option>
                      <option value="Maintenance">Maintenance</option>
                  </select>

              </div>

              <!-- Category Filter: Tab filter kategori PS3/PS4/All -->
              <div
                  class="units-tabs"
                  role="group"
                  aria-label="Filter category"
              >

                  <button
                      type="button"
                      data-category-filter="all"
                      aria-pressed="true"
                  >
                      All Units
                  </button>

                  <button
                      type="button"
                      data-category-filter="PS3"
                      aria-pressed="false"
                  >
                      PS3
                  </button>

                  <button
                      type="button"
                      data-category-filter="PS4"
                      aria-pressed="false"
                  >
                      PS4
                  </button>

              </div>


              <!-- Inventory Table: Tabel daftar perangkat -->
              <div class="units-table-wrap">

                  <table class="units-table">

                      <thead>
                          <tr>
                              <th>Device</th>
                              <th>Category</th>
                              <th>Price/day</th>
                              <th>Status</th>
                              <th>Action</th>
                          </tr>
                      </thead>

                      <tbody id="units-body"></tbody>

                  </table>

              </div>


              <!-- Pagination -->
              <div class="units-pagination">

                  <p
                      id="units-message"
                      class="units-status"
                      role="status"
                      aria-live="polite"
                  >
                      Loading devices...
                  </p>

                  <div class="units-pagination-actions">

                      <button
                          id="units-prev"
                          type="button"
                          class="units-secondary"
                          aria-label="Previous page"
                          disabled
                      >
                          &lsaquo;
                      </button>

                      <span id="units-page-label">
                          1 / 1
                      </span>

                      <button
                          id="units-next"
                          type="button"
                          class="units-secondary"
                          aria-label="Next page"
                          disabled
                      >
                          &rsaquo;
                      </button>

                  </div>

              </div>

          </section>

            </div>
            <!-- End Inventory View -->


            <!-- =====================================
                Device Schedule View
                ===================================== -->

            <section
                id="schedule-view"
                class="units-panel units-schedule-panel"
                hidden
            >

                <!-- Scheduler Header -->
                <div class="units-toolbar">

                    <div>
                        <h2 class="units-heading">
                            Device Schedule
                        </h2>

                        <p class="units-status">
                            Monitor rental reservations and device availability.
                        </p>
                    </div>

                    <button
                        id="schedule-refresh"
                        type="button"
                        class="units-secondary"
                    >
                        Refresh
                    </button>

                </div>


                <!-- Schedule Filters: Filter kategori, tanggal mulai, rentang tampilan -->
                <div class="units-schedule-filters">

                    <div class="units-schedule-field">

                        <label for="schedule-category">
                            Category
                        </label>

                        <select
                            id="schedule-category"
                            class="units-field"
                        >
                            <option value="all">All Categories</option>
                            <option value="PS3">PlayStation 3</option>
                            <option value="PS4">PlayStation 4</option>
                        </select>

                    </div>

                    <div class="units-schedule-field">

                        <label for="schedule-start">
                            Start Date
                        </label>

                        <input
                            id="schedule-start"
                            type="date"
                            class="units-field"
                            value="<?= (new DateTimeImmutable(
                                'now',
                                new DateTimeZone('Asia/Jakarta')
                            ))->format('Y-m-d') ?>"
                        />

                    </div>

                    <div class="units-schedule-field">

                        <label for="schedule-days">
                            Display Range
                        </label>

                        <select
                            id="schedule-days"
                            class="units-field"
                        >
                            <option value="7" selected>7 Days</option>
                            <option value="14">14 Days</option>
                            <option value="31">31 Days</option>
                        </select>

                    </div>

                </div>

            <!-- Schedule Navigation: Tombol navigasi previous/next/today -->
            <div class="units-schedule-navigation">

                <div class="units-schedule-nav-buttons">

                    <button
                        id="schedule-prev"
                        type="button"
                        class="units-secondary"
                        aria-label="Previous 7 days"
                    >
                        <span aria-hidden="true">&lsaquo;</span>
                        <span id="schedule-prev-label">
                            Previous 7 Days
                        </span>
                    </button>

                    <button
                        id="schedule-today"
                        type="button"
                        class="units-secondary"
                        title="Reset the start date to today in WIB"
                    >
                        Back to Today
                    </button>

                    <button
                        id="schedule-next"
                        type="button"
                        class="units-secondary"
                        aria-label="Next 7 days"
                    >
                        <span id="schedule-next-label">
                            Next 7 Days
                        </span>
                        <span aria-hidden="true">&rsaquo;</span>
                    </button>

                </div>

                <div class="units-schedule-period">

                    <span
                        id="schedule-view-caption"
                        class="units-status"
                    >
                        Viewing 7-day schedule
                    </span>

                    <strong
                        id="schedule-range-label"
                        class="units-schedule-range"
                    >
                        —
                    </strong>

                    <span
                        id="schedule-today-label"
                        class="units-status"
                    ></span>

                </div>

            </div>


                <!-- Schedule Legend: Keterangan warna status pada scheduler -->
                <div class="units-schedule-legend">

                    <?php
                    // Array legend: [Label tampilan, State internal untuk CSS class]
                    $scheduleLegend = [
                        ['Pending Payment', 'pending'],
                        ['Awaiting Verification', 'verification'],
                        ['Confirmed', 'confirmed'],
                        ['Delayed Delivery', 'delayed'],
                        ['On Delivery', 'delivery'],
                        ['Rented', 'rented'],
                        ['Overdue', 'overdue'],
                        ['Maintenance', 'maintenance'],
                        ['Returned', 'returned']
                    ];
                    ?>

                    <?php foreach ($scheduleLegend as [$label, $state]): ?>

                        <span class="units-legend-item">

                            <span
                                class="units-legend-dot"
                                data-state="<?= $state ?>"
                            ></span>

                            <?= $esc($label) ?>

                        </span>

                    <?php endforeach; ?>

                </div>


                <!-- Scheduler Status: Pesan loading/error -->
                <p
                    id="schedule-message"
                    class="units-status"
                    role="status"
                    aria-live="polite"
                >
                    Loading device schedule...
                </p>


                <!-- DayPilot Scheduler Container -->
                <div class="units-scheduler-container">

                    <div id="device-scheduler"></div>

                </div>

                <p class="units-schedule-note">
                    All times are displayed in WIB (UTC+7).
                    Open-ended events indicate devices that are still
                    unavailable. Empty slots are not a guarantee of
                    availability.
                </p>
            <!-- End Schedule View -->
            </section>

            <!-- Rental Schedule Detail Modal: Modal detail jadwal penyewaan -->
            <dialog
                id="schedule-detail"
                class="units-schedule-detail-modal"
                aria-labelledby="schedule-detail-title"
            >

                <div class="units-toolbar">

                    <h2
                        id="schedule-detail-title"
                        class="units-heading"
                    >
                        Rental Schedule Details
                    </h2>

                    <button
                        id="schedule-detail-close"
                        type="button"
                        class="units-secondary"
                        aria-label="Close schedule details"
                    >
                        &times;
                    </button>

                </div>

                <dl
                    id="schedule-detail-content"
                    class="units-schedule-detail-grid"
                ></dl>

                <p
                    id="schedule-detail-note"
                    class="units-schedule-detail-note"
                ></p>

                <div class="units-modal-actions">

                    <button
                        id="schedule-detail-dismiss"
                        type="button"
                        class="units-primary"
                    >
                        Close Details
                    </button>

                </div>

            </dialog>

      </div>

  </main>

  </div>
  <!-- End Admin Shell -->


  <!-- Shared Device Management Modal: Modal tambah/edit perangkat -->
  <dialog
      id="unitModal"
      class="units-dialog"
      aria-labelledby="unitModalTitle"
  >

      <div class="units-toolbar">

          <h2 id="unitModalTitle" class="units-heading">
              Add Devices
          </h2>

          <button
              id="modal-close"
              type="button"
              class="units-secondary"
              aria-label="Close dialog"
          >
              &times;
          </button>

      </div>

      <form
          id="unit-form"
          class="units-form-grid"
          novalidate
      >

          <!-- Selected Device: Ringkasan perangkat yang diedit (jika edit) -->
          <div
              id="device-summary"
              class="units-modal-summary"
              hidden
          >

              <strong id="device-summary-name"></strong>

              <p
                  id="device-summary-code"
                  class="units-status"
              ></p>

          </div>


          <!-- Category: Pilih kategori PlayStation -->
          <div id="category-field">

              <label for="f-category">
                  PlayStation Category
              </label>

              <select
                  id="f-category"
                  class="units-field"
              >
                  <option value="PS3">PlayStation 3</option>
                  <option value="PS4">PlayStation 4</option>
              </select>

          </div>


          <!-- Quantity: Jumlah unit yang ditambah (max 50) -->
          <div id="quantity-field">

              <label for="f-quantity">
                  Quantity
              </label>

              <input
                  id="f-quantity"
                  class="units-field"
                  type="number"
                  min="1"
                  max="50"
                  step="1"
                  value="1"
              />

              <p class="units-status">
                  Add up to 50 devices at once.
              </p>

          </div>


          <!-- Price Input: Harga per hari (opsional, muncul saat perlu) -->
          <div id="price-field" hidden>

              <label id="price-label" for="f-price">
                  Price per Day (Rp)
              </label>

              <input
                  id="f-price"
                  class="units-field"
                  type="number"
                  min="1"
                  max="99999999"
                  step="1"
                  placeholder="Enter daily rental rate"
              />

          </div>


          <!-- Device Status: Status awal perangkat (Available/Maintenance) -->
          <div id="status-field">

              <label for="f-status">
                  Device Status
              </label>

              <select
                  id="f-status"
                  class="units-field"
              >
                  <option value="Available">Available</option>
                  <option value="Maintenance">Maintenance</option>
              </select>

          </div>


          <!-- Dynamic Modal Information: Ringkasan harga dan kode inventory -->
          <div class="units-modal-summary">

              <strong id="modal-price-summary"></strong>

              <p
                  id="inventory-code-hint"
                  class="units-status"
              ></p>

          </div>


          <!-- Error Message Container -->
          <p
              id="unit-error"
              class="units-error"
              role="alert"
          ></p>


          <!-- Modal Actions: Tombol Cancel dan Save -->
          <div class="units-modal-actions">

              <button
                  id="cancel-unit"
                  type="button"
                  class="units-secondary"
              >
                  Cancel
              </button>

              <button
                  id="save-unit"
                  type="submit"
                  class="units-primary"
              >
                  Add Devices
              </button>
          </div>
      </form>
  </dialog>
  </body>
  </html>