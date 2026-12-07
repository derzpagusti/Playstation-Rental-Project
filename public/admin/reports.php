
<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/includes/bootstrap.php';
require_once __DIR__ . '/../../app/partials/admin-layout.php';

header('Cache-Control: private, no-store');

$auth = $_SESSION['auth'] ?? null;

if (
    !is_array($auth) ||
    (int) ($auth['user_id'] ?? 0) < 1
) {
    header('Location: /admin/login.php');
    exit;
}

if (!in_array($auth['role'] ?? null, ['admin', 'owner'], true)) {
    http_response_code(403);
    exit('403 Forbidden');
}

$stmt = $pdo->prepare(
    "SELECT full_name, role
     FROM users
     WHERE user_id = :id
       AND role IN ('admin', 'owner')"
);

$stmt->execute(['id' => (int) $auth['user_id']]);
$staff = $stmt->fetch(PDO::FETCH_ASSOC);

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
    <title>Reports - NovaPS Admin</title>
    <link rel="icon" href="/assets/img/favicon.svg" type="image/svg+xml">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&family=Poppins:wght@600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="<?= asset('/assets/css/tailwind.css') ?>">

    <?php require __DIR__ . '/../../app/partials/popup-assets.php'; ?>

    <script src="<?= asset('/assets/vendor/chartjs/chart.umd.min.js') ?>" defer></script>
    <script src="<?= asset('/assets/js/admin-reports.js') ?>" defer></script>
</head>

<body class="min-h-screen bg-slate-100 text-slate-800">

    <?php render_admin_header((string) $staff['full_name']); ?>

    <div class="admin-shell">

        <?php render_admin_sidebar('reports'); ?>

        <main>

            <!-- Page Header -->
            <header class="mb-5">
                <h1 class="font-display text-[32px] font-bold">
                    Business Reports
                </h1>

                <p class="mt-1 text-sm text-slate-500">
                    Overview of rental business performance.
                </p>
            </header>

            <!-- Preview Notice -->
            <p class="mb-5 rounded-lg border border-amber-200
                      bg-amber-50 px-4 py-3 text-sm text-amber-800">
                Preview mode — the following figures are sample data,
                not actual rental transactions.
            </p>

            <!-- Summary Cards -->
            <section
                aria-label="Business summary"
                class="grid grid-cols-2 gap-4 xl:grid-cols-4"
            >
                <article class="min-w-0 rounded-xl border
                                border-slate-200 bg-white p-5">
                    <h2 class="text-sm text-slate-500">
                        Total Receipts
                    </h2>

                    <p class="mt-3 font-display text-xl
                              font-bold wrap-anywhere
                              text-indigo-600">
                        Rp8.750.000
                    </p>
                </article>

                <article class="min-w-0 rounded-xl border
                                border-slate-200 bg-white p-5">
                    <h2 class="text-sm text-slate-500">
                        Total Bookings
                    </h2>

                    <p class="mt-3 font-display text-2xl font-bold">
                        85
                    </p>
                </article>

                <article class="min-w-0 rounded-xl border
                                border-slate-200 bg-white p-5">
                    <h2 class="text-sm text-slate-500">
                        Units Rented
                    </h2>

                    <p class="mt-3 font-display text-2xl font-bold">
                        102
                    </p>
                </article>

                <article class="min-w-0 rounded-xl border
                                border-slate-200 bg-white p-5">
                    <h2 class="text-sm text-slate-500">
                        Extensions
                    </h2>

                    <p class="mt-3 font-display text-2xl font-bold">
                        19
                    </p>
                </article>
            </section>

            <!-- Chart Error Message -->
            <p id="report-chart-error"
               class="mt-5 rounded-lg bg-red-50 p-3
                      text-sm text-red-700"
               role="alert"
               hidden>
            </p>

            <!-- Revenue Chart -->
            <section class="mt-5 min-w-0 rounded-xl border
                            border-slate-200 bg-white p-5">

                <h2 class="font-display text-lg font-semibold">
                    Revenue Overview
                </h2>

                <p class="mt-1 text-sm text-slate-500">
                    Monthly confirmed receipts.
                </p>

                <div class="relative mt-5 h-72 w-full">
                    <canvas id="revenue-chart"
                            role="img"
                            aria-label="Monthly revenue preview">
                        Sample monthly receipts from June to November.
                    </canvas>
                </div>
            </section>

            <!-- Secondary Charts -->
            <div class="mt-5 grid gap-5 xl:grid-cols-2">

                <!-- Console Popularity -->
                <section class="min-w-0 rounded-xl border
                                border-slate-200 bg-white p-5">

                    <h2 class="font-display text-lg font-semibold">
                        Console Popularity
                    </h2>

                    <p class="mt-1 text-sm text-slate-500">
                        Number of rentals by console category.
                    </p>

                    <div class="relative mt-5 h-64 w-full">
                        <canvas id="console-chart"
                                role="img"
                                aria-label="PS3 and PS4 rental comparison">
                            PS3: 38 rentals. PS4: 64 rentals.
                        </canvas>
                    </div>
                </section>

                <!-- Payment Methods -->
                <section class="min-w-0 rounded-xl border
                                border-slate-200 bg-white p-5">

                    <h2 class="font-display text-lg font-semibold">
                        Payment Methods
                    </h2>

                    <p class="mt-1 text-sm text-slate-500">
                        Distribution of confirmed receipts.
                    </p>

                    <div class="relative mt-5 h-64 w-full">
                        <canvas id="payment-chart"
                                role="img"
                                aria-label="Cash and QRIS payment distribution">
                            QRIS: 68 percent. Cash: 32 percent.
                        </canvas>
                    </div>
                </section>

            </div>

        </main>
    </div>
</body>
</html>
