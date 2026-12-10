<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/includes/bootstrap.php';
require_once __DIR__ . '/../../app/partials/admin-layout.php';

header('Cache-Control: private, no-store');

$auth = $_SESSION['auth'] ?? null;

if (!is_array($auth) || !isset($auth['user_id'])) {
    header('Location: /admin/login.php');
    exit;
}

$userId = filter_var(
    $auth['user_id'],
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);

if ($userId === false || $userId === null) {
    unset($_SESSION['auth']);
    header('Location: /admin/login.php');
    exit;
}

if (!in_array($auth['role'] ?? null, ['admin', 'owner'], true)) {
    http_response_code(403);
    exit('403 Forbidden - Akses admin ditolak.');
}

// Validasi ulang terhadap database.
// Session lama dari sebelum TRUNCATE tidak otomatis dipercaya.
$stmt = $pdo->prepare(
    "SELECT user_id, full_name, role
     FROM users
     WHERE user_id = :id
       AND role IN ('admin', 'owner')"
);

$stmt->execute(['id' => $userId]);
$staff = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$staff || $staff['role'] !== $auth['role']) {
    unset($_SESSION['auth']);
    header('Location: /admin/login.php');
    exit;
}

$staffName = htmlspecialchars(
    (string) $staff['full_name'],
    ENT_QUOTES,
    'UTF-8'
);
?>

<!doctype html>
<html lang="en">
  <head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title>Dashboard - NovaPS Admin</title>
    <link rel="icon" type="image/svg+xml" href="/assets/img/favicon.svg">
    <link rel="preconnect" href="https://fonts.googleapis.com" />
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
    <link
      href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&family=Poppins:wght@600;700&display=swap"
      rel="stylesheet"
    />
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
    <link rel="stylesheet" href="<?= asset('/assets/css/tailwind.css') ?>">
    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" defer></script>

    <?php require __DIR__ . '/../../app/partials/popup-assets.php'; ?>

  <script src="<?= asset('/assets/vendor/chartjs/chart.umd.min.js') ?>" defer></script>
  <script src="<?= asset('/assets/js/admin-order-detail.js') ?>" defer></script>
  <script src="<?= asset('/assets/js/admin-dashboard-ssr.js') ?>" defer></script>
  </head>
  <body class="min-h-screen bg-slate-100 text-slate-800">
  <?php render_admin_header((string) $staff['full_name']); ?>
    <div class="admin-shell">

      <?php render_admin_sidebar('dashboard'); ?>

      <main>

      <div class="flex flex-wrap items-center justify-between gap-3">
        <h1 class="font-display text-[32px] font-bold text-slate-800">
          Dashboard
        </h1>

        <div class="flex items-center gap-3">
          <span id="dashboard-refresh-status"
                class="text-sm text-slate-500"
                aria-live="polite">
            Menunggu data...
          </span>

          <button
            type="button"
            id="refresh-dashboard"
            class="btn btn-indigo px-4 py-2 text-sm font-semibold">
            Refresh Data
          </button>
        </div>
      </div>

    <section
        class="mt-6"
        aria-labelledby="order-management-title"
    >

        <h2
            id="order-management-title"
            class="mb-3 font-display text-lg font-semibold text-slate-800"
        >
            Order Management
        </h2>

        <div
            class="grid gap-4 grid-cols-2
                  md:grid-cols-3 2xl:grid-cols-6"
        >

            <!-- Awaiting Payment -->

            <div class="min-w-0 rounded-xl bg-white p-5">

                <p class="text-sm font-medium text-slate-500">
                    Awaiting Payment
                </p>

                <p
                    data-order-metric="awaiting_payment"
                    class="mt-3 font-display text-3xl font-bold text-amber-600"
                >
                    —
                </p>

                <p class="mt-1 text-xs text-slate-500">
                    Waiting for QRIS payment
                </p>

            </div>


            <!-- Need Verification -->

            <div class="min-w-0 rounded-xl bg-white p-5">

                <p class="text-sm font-medium text-slate-500">
                    Need Verification
                </p>

                <p
                    data-order-metric="need_verification"
                    class="mt-3 font-display text-3xl font-bold text-indigo-600"
                >
                    —
                </p>

                <p class="mt-1 text-xs text-slate-500">
                    Payments to review
                </p>

            </div>


            <!-- Ready to Ship -->

            <div class="min-w-0 rounded-xl bg-white p-5">

                <p class="text-sm font-medium text-slate-500">
                    Ready to Ship
                </p>

                <p
                    data-order-metric="ready_to_ship"
                    class="mt-3 font-display text-3xl font-bold text-blue-600"
                >
                    —
                </p>

                <p class="mt-1 text-xs text-slate-500">
                    Paid orders ready for delivery
                </p>

            </div>


            <!-- On Delivery -->

            <div class="min-w-0 rounded-xl bg-white p-5">

                <p class="text-sm font-medium text-slate-500">
                    On Delivery
                </p>

                <p
                    data-order-metric="on_delivery"
                    class="mt-3 font-display text-3xl font-bold text-cyan-600"
                >
                    —
                </p>

                <p class="mt-1 text-xs text-slate-500">
                    Orders being delivered
                </p>

            </div>


            <!-- Scheduled Orders -->

            <div class="min-w-0 rounded-xl bg-white p-5">

                <p class="text-sm font-medium text-slate-500">
                    Scheduled Orders
                </p>

                <p
                    data-order-metric="scheduled_orders"
                    class="mt-3 font-display text-3xl font-bold text-violet-600"
                >
                    —
                </p>

                <p class="mt-1 text-xs text-slate-500">
                    Upcoming paid reservations
                </p>

            </div>


            <!-- Completed -->

            <div class="min-w-0 rounded-xl bg-white p-5">

                <p class="text-sm font-medium text-slate-500">
                    Completed
                </p>

                <p
                    data-order-metric="completed"
                    class="mt-3 font-display text-3xl font-bold text-emerald-600"
                >
                    —
                </p>

                <p class="mt-1 text-xs text-slate-500">
                    All completed deliveries
                </p>

            </div>

        </div>

    </section>

    <section class="mt-6 rounded-lg bg-white p-6">

        <div class="flex flex-wrap items-center justify-between gap-3">

            <div>
                <div class="flex flex-wrap items-center gap-2">

                    <h2 class="font-display text-xl font-bold text-slate-800">
                        Action Required
                    </h2>

                    <span
                        id="dashboard-queue-count"
                        class="rounded-full bg-indigo-100 px-2.5 py-1
                              text-xs font-semibold text-indigo-700"
                    >
                        —
                    </span>

                </div>
                <p class="mt-1 text-sm text-slate-500">
                    Review payments and manage orders that
                    require your attention.
                </p>

            </div>

            <a
                href="/admin/orders.php"
                class="btn btn-indigo px-3 py-2 text-sm font-semibold"
            >
                View All Orders
            </a>

        </div>


        <!-- Delayed Delivery Summary -->

        <div
            id="dashboard-delayed-alert"
            class="mt-4 rounded-lg border border-amber-200
                  bg-amber-50 p-3"
            hidden
        >

            <p class="text-sm font-semibold text-amber-800">

                Delayed Deliveries:

                <span data-order-metric="delayed_delivery">
                    —
                </span>

            </p>

            <p class="mt-1 text-xs text-amber-700">
                Scheduled delivery time has passed.
                Review these orders as soon as possible.
            </p>

        </div>


        <!-- Action Queue -->

        <div class="mt-4 overflow-x-auto">

            <table class="w-full min-w-190 text-left">

                <thead id="queue-head"></thead>

                <tbody id="queue-body"></tbody>

            </table>

        </div>

        <p
            id="queue-empty"
            hidden
            class="py-8 text-center text-slate-500"
        >
            No orders require attention right now.
        </p>

        <p
            id="dashboard-queue-info"
            class="mt-3 text-xs text-slate-500"
            aria-live="polite"
        ></p>

    </section>

      <section
          class="mt-6"
          aria-labelledby="rental-operations-title"
      >

          <h2
              id="rental-operations-title"
              class="mb-3 font-display text-lg font-semibold text-slate-800"
          >
              Rental Operations
          </h2>

          <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">

              <!-- Active Rentals -->

              <div class="rounded-lg bg-white p-5">

                  <p class="text-sm font-medium text-slate-500">
                      Active Rentals
                  </p>

                  <p
                      data-operation-metric="active_rentals"
                      class="mt-2 font-display text-3xl font-bold text-indigo-600"
                  >
                      —
                  </p>

                  <p class="mt-1 text-xs text-slate-500">
                      Units currently rented, not overdue
                  </p>

                  <a
                      href="/admin/time-remaining.php"
                      class="mt-3 inline-block text-sm font-medium
                            text-indigo-600 hover:underline"
                  >
                      View Rentals
                  </a>

              </div>


              <!-- Overdue Rentals -->

              <div class="rounded-lg bg-white p-5">

                  <p class="text-sm font-medium text-slate-500">
                      Overdue Rentals
                  </p>

                  <p
                      data-operation-metric="overdue_rentals"
                      class="mt-2 font-display text-3xl font-bold text-red-600"
                  >
                      —
                  </p>

                  <p class="mt-1 text-xs text-slate-500">
                      Units past their return deadline
                  </p>

                  <a
                      href="/admin/time-remaining.php"
                      class="mt-3 inline-block text-sm font-medium
                            text-indigo-600 hover:underline"
                  >
                      Manage Rentals
                  </a>

              </div>


              <!-- Identity Verification -->

              <div class="rounded-lg bg-white p-5">

                  <p class="text-sm font-medium text-slate-500">
                      Identity Verification
                  </p>

                  <p
                      data-operation-metric="pending_identity_verifications"
                      class="mt-2 font-display text-3xl font-bold text-amber-600"
                  >
                      —
                  </p>

                  <p class="mt-1 text-xs text-slate-500">
                      Customer identities awaiting review
                  </p>

                  <a
                      href="/admin/users.php"
                      class="mt-3 inline-block text-sm font-medium
                            text-indigo-600 hover:underline"
                  >
                      Manage Users
                  </a>

              </div>


              <!-- Refunds to Process -->

              <div class="rounded-lg bg-white p-5">

                  <p class="text-sm font-medium text-slate-500">
                      Refunds to Process
                  </p>

                  <p
                      data-operation-metric="refunds_to_process"
                      class="mt-2 font-display text-3xl font-bold text-amber-600"
                  >
                      —
                  </p>

                  <p class="mt-1 text-xs text-slate-500">
                      Refunds awaiting review or transfer
                  </p>

                  <a
                      href="/admin/orders.php"
                      class="mt-3 inline-block text-sm font-medium
                            text-indigo-600 hover:underline"
                  >
                      Manage Orders
                  </a>

              </div>

          </div>

      </section>

        <section
            class="mt-6 rounded-lg bg-white p-6"
            aria-labelledby="financial-overview-title"
        >

            <div class="flex flex-wrap items-start justify-between gap-3">

                <div>

                    <h2
                        id="financial-overview-title"
                        class="font-display text-xl font-bold text-slate-800"
                    >
                        Monthly Financial Overview
                    </h2>

                    <p
                        id="dashboard-financial-period"
                        class="mt-1 text-sm text-slate-500"
                    >
                        Current month
                    </p>

                </div>

                <a
                    href="/admin/reports.php?period=month"
                    class="btn btn-indigo px-3 py-2 text-sm font-semibold"
                >
                    View Reports
                </a>

            </div>


            <!-- Financial Summary Cards -->

            <div class="mt-5 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">

                <div class="min-w-0 rounded-lg bg-slate-50 p-4">

                    <p class="text-sm text-slate-500">
                        Gross Receipts
                    </p>

                    <p
                        data-financial-metric="gross_receipts"
                        class="mt-2 font-display text-2xl
                              font-bold text-slate-800 wrap-break-word"
                    >
                        —
                    </p>

                    <p class="mt-1 text-xs text-slate-500">
                        All recorded receipts this month
                    </p>

                </div>


                <div class="min-w-0 rounded-lg bg-slate-50 p-4">

                    <p class="text-sm text-slate-500">
                        Total Refunds
                    </p>

                    <p
                        data-financial-metric="total_refunds"
                        class="mt-2 font-display text-2xl
                              font-bold text-red-600 wrap-break-word"
                    >
                        —
                    </p>

                    <p class="mt-1 text-xs text-slate-500">
                        Funds returned to customers
                    </p>

                </div>


                <div class="min-w-0 rounded-lg bg-slate-50 p-4">

                    <p class="text-sm text-slate-500">
                        Net Receipts
                    </p>

                    <p
                        data-financial-metric="net_receipts"
                        class="mt-2 font-display text-2xl
                              font-bold text-slate-800 wrap-break-word"
                    >
                        —
                    </p>

                    <p class="mt-1 text-xs text-slate-500">
                        Gross receipts minus refunds
                    </p>

                </div>


                <div class="min-w-0 rounded-lg bg-slate-50 p-4">

                    <p class="text-sm text-slate-500">
                        Units Rented
                    </p>

                    <p
                        data-financial-metric="units_rented"
                        class="mt-2 font-display text-2xl font-bold text-indigo-600"
                    >
                        —
                    </p>

                    <p class="mt-1 text-xs text-slate-500">
                        Units rented during this month
                    </p>

                </div>

            </div>


            <!-- Monthly Cash Flow Chart -->

            <div class="mt-6 border-t border-slate-200 pt-5">

                <h3 class="font-display text-base font-semibold text-slate-800">
                    Monthly Cash Flow
                </h3>

                <p class="mt-1 text-xs text-slate-500">
                    Daily receipts, refunds and net receipts.
                </p>

                <p
                    id="dashboard-chart-error"
                    class="mt-3 rounded-lg bg-amber-50 p-3
                          text-sm text-amber-700"
                    role="status"
                    hidden
                >
                    Unable to display the cash flow chart.
                    Financial summaries are still available.
                </p>

                <div
                    id="dashboard-chart-container"
                    class="relative mt-4 h-65 min-w-0 w-full"
                >

                    <canvas
                        id="dashboard-revenue-chart"
                        role="img"
                        aria-label="Monthly cash flow chart"
                    ></canvas>

                </div>

            </div>

        </section>
      </main>
    </div>
    <div
      id="orderModal"
      role="dialog"
      aria-modal="true"
      aria-labelledby="orderModalTitle"
      aria-hidden="true"
      class="group invisible fixed inset-0 z-50 grid place-items-center bg-slate-950/60 p-4 opacity-0 transition-all duration-200 data-open:visible data-open:opacity-100"
    >
      <div
        class="max-h-[92vh] w-full max-w-145 translate-y-4 scale-95 overflow-y-auto rounded-xl bg-white p-6 transition-transform duration-300 ease-[cubic-bezier(.2,.9,.3,1.2)] group-data-open:translate-y-0 group-data-open:scale-100"
      >
        <div class="flex items-start justify-between gap-4">
          <h2
            id="orderModalTitle"
            class="font-display text-xl font-bold text-black"
          >
            Order Detail
          </h2>
          <button
            type="button"
            data-close
            aria-label="Close"
            class="grid size-8 shrink-0 cursor-pointer place-items-center rounded-md text-slate-500 transition-all duration-150 hover:scale-110 hover:bg-slate-100 hover:text-slate-900 active:scale-90"
          >
            <svg
              width="20"
              height="20"
              viewBox="0 0 24 24"
              fill="none"
              stroke="currentColor"
              stroke-width="1.6"
              stroke-linecap="round"
              stroke-linejoin="round"
              aria-hidden="true"
            >
              <path d="M6 6l12 12M18 6L6 18" />
            </svg>
          </button>
        </div>
        <div id="orderBody" class="mt-3"></div>
        <div id="rejectBox" hidden class="mt-4 rounded-md bg-red-50 p-3">
          <label
            for="rejectReason"
            class="mb-0.5 block text-sm font-medium text-red-800"
            >Why is this order rejected?</label
          >
          <textarea
            id="rejectReason"
            rows="2"
            maxlength="200"
            placeholder="The customer will see this reason"
            class="field-input h-auto resize-none py-2"
          ></textarea>
          <p
            id="rejectError"
            role="alert"
            class="mt-0.5 text-[11px] text-red-600 empty:hidden"
          ></p>
          <button
            type="button"
            id="confirmReject"
            class="btn mt-2 bg-red-600 px-4 py-2 text-sm font-semibold text-white"
          >
            Confirm reject
          </button>
        </div>
        <div
          id="orderActions"
          class="mt-5 flex flex-wrap justify-end gap-3"
        ></div>
      </div>
    </div>
    <div
      id="toast"
      role="status"
      aria-live="polite"
      class="pointer-events-none fixed bottom-6 left-1/2 z-60 -translate-x-1/2 translate-y-4 rounded-lg bg-slate-900 px-4 py-2.5 text-sm text-white opacity-0 shadow-lg transition-all duration-300 data-open:translate-y-0 data-open:opacity-100"
    ></div>
  </body>
</html>

