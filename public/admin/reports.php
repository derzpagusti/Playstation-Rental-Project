<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/includes/bootstrap.php';
require_once __DIR__ . '/../../app/partials/admin-layout.php';
require_once __DIR__ . '/../../app/functions/reports.php';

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


/* ========================================
   Report Period
   ======================================== */

$timezone = new DateTimeZone('Asia/Jakarta');
$today = new DateTimeImmutable('today', $timezone);

$periods = [
    'today' => 'Today',
    'week' => 'This Week',
    'month' => 'This Month',
    'year' => 'This Year',
    'custom' => 'Custom Range',
];

$period = $_GET['period'] ?? 'month';

if (!is_string($period) || !isset($periods[$period])) {
    $period = 'month';
}

$startDate = match ($period) {
    'today' => $today,
    'week' => $today->modify('monday this week'),
    'year' => $today->modify('first day of january this year'),
    default => $today->modify('first day of this month'),
};

$endDate = $today;
$periodError = '';

function parse_report_date(
    mixed $value,
    DateTimeZone $timezone
): ?DateTimeImmutable {
    if (!is_string($value)) {
        return null;
    }

    $date = DateTimeImmutable::createFromFormat(
        '!Y-m-d',
        $value,
        $timezone
    );

    if (!$date || $date->format('Y-m-d') !== $value) {
        return null;
    }

    return $date;
}

if ($period === 'custom') {
    $customStart = parse_report_date(
        $_GET['start_date'] ?? null,
        $timezone
    );

    $customEnd = parse_report_date(
        $_GET['end_date'] ?? null,
        $timezone
    );

    if (!$customStart || !$customEnd) {
        $periodError = 'Please enter valid dates.';

    } elseif ($customStart > $customEnd) {
        $periodError = 'Start date cannot be after end date.';

    } elseif ($customEnd > $today) {
        $periodError = 'Report dates cannot be in the future.';

    } else {
        $startDate = $customStart;
        $endDate = $customEnd;
    }
}

/* Database query boundaries for the next stage. */

$reportStart = $startDate;
$reportEnd = $endDate->modify('+1 day');

$periodLabel = $startDate->format('d M Y');

if ($startDate != $endDate) {
    $periodLabel .= ' - ' . $endDate->format('d M Y');
}

/* ========================================
   Load Business Report
   ======================================== */

$report = null;
$reportError = '';

if ($periodError === '') {
    try {
        $pdo->beginTransaction();

        $pdo->exec(
            'SET TRANSACTION ISOLATION LEVEL
             REPEATABLE READ, READ ONLY'
        );

        $report = get_business_report(
            $pdo,
            $reportStart,
            $reportEnd
        );

        $pdo->commit();

        $report['period'] = [
            'start' => $startDate->format('Y-m-d'),
            'end' => $endDate->format('Y-m-d'),
            'label' => $periodLabel
        ];

    } catch (Throwable $e) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        error_log(
            'Report error: ' . $e->getMessage()
        );

        $report = null;
        $reportError = 'Unable to load report data.';
    }
}

function report_rupiah(float $amount): string
{
    return 'Rp' . number_format($amount, 0, ',', '.');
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

<body class="reports-page min-h-screen bg-slate-100 text-slate-800">

    <?php render_admin_header((string) $staff['full_name']); ?>

    <div class="admin-shell">

        <?php render_admin_sidebar('reports'); ?>

        <main>

        <!-- Page Header -->
        <header class="mb-5 flex flex-wrap
                    items-center justify-between gap-4
                    print:hidden">

            <div>
                <h1 class="font-display text-[32px] font-bold">
                    Business Reports
                </h1>

                <p class="mt-1 text-sm text-slate-500">
                    Overview of rental business performance.
                </p>
            </div>

            <?php if ($report !== null): ?>
                <div class="flex flex-wrap gap-2">

                    <button
                        id="export-csv"
                        type="button"
                        class="btn btn-ghost inline-flex h-10
                            items-center justify-center
                            gap-2 px-4 py-0 text-sm"
                    >
                        <svg width="18" height="18"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="1.8"
                            stroke-linecap="round"
                            stroke-linejoin="round"
                            aria-hidden="true">

                            <path d="M12 3v12"/>
                            <path d="m7 10 5 5 5-5"/>
                            <path d="M5 16v4h14v-4"/>
                        </svg>

                        Export CSV
                    </button>

                    <button
                        id="print-report"
                        type="button"
                        class="btn btn-indigo inline-flex h-10
                            items-center justify-center
                            gap-2 px-4 py-0 text-sm"
                    >
                        <svg width="18" height="18"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="1.8"
                            stroke-linecap="round"
                            stroke-linejoin="round"
                            aria-hidden="true">

                            <path d="M6 9V3h12v6"/>
                            <rect x="3" y="9"
                                width="18" height="9" rx="2"/>
                            <path d="M6 14h12v7H6z"/>
                        </svg>

                        Print / PDF
                    </button>

                </div>
            <?php endif; ?>

        </header>

            <!-- Report Period Filter -->
            <section class="mb-5 rounded-xl border
                            border-slate-200 bg-white p-5 print:hidden">

                <form
                    id="report-filter"
                    method="GET"
                    action="/admin/reports.php"
                    class="flex flex-wrap items-end gap-4"
                >
                    <div class="w-full sm:w-48">
                        <label
                            for="report-period"
                            class="mb-1.5 block text-sm
                                font-medium text-slate-600"
                        >
                            Reporting Period
                        </label>

                        <select
                            id="report-period"
                            name="period"
                            class="field-input h-10"
                        >
                            <?php foreach ($periods as $value => $label): ?>
                                <option
                                    value="<?= htmlspecialchars($value) ?>"
                                    <?= $period === $value ? 'selected' : '' ?>
                                >
                                    <?= htmlspecialchars($label) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <!-- Custom Date Range -->
                    <div
                        id="custom-date-range"
                        class="flex w-full flex-wrap
                            gap-4 sm:w-auto"
                        <?= $period !== 'custom' ? 'hidden' : '' ?>
                    >
                        <div class="min-w-0 flex-1 sm:w-44">
                            <label
                                for="start-date"
                                class="mb-1.5 block text-sm
                                    font-medium text-slate-600"
                            >
                                Start Date
                            </label>

                            <input
                                type="date"
                                id="start-date"
                                name="start_date"
                                class="field-input h-10"
                                value="<?= $startDate->format('Y-m-d') ?>"
                                max="<?= $today->format('Y-m-d') ?>"
                                <?= $period !== 'custom' ? 'disabled' : '' ?>
                                required
                            >
                        </div>

                        <div class="min-w-0 flex-1 sm:w-44">
                            <label
                                for="end-date"
                                class="mb-1.5 block text-sm
                                    font-medium text-slate-600"
                            >
                                End Date
                            </label>

                            <input
                                type="date"
                                id="end-date"
                                name="end_date"
                                class="field-input h-10"
                                value="<?= $endDate->format('Y-m-d') ?>"
                                max="<?= $today->format('Y-m-d') ?>"
                                <?= $period !== 'custom' ? 'disabled' : '' ?>
                                required
                            >
                        </div>
                    </div>

                    <button
                        type="submit"
                        class="btn btn-indigo inline-flex h-10
                            items-center justify-center
                            px-5 py-0 text-sm font-semibold
                            max-sm:w-full"
                    >
                        Apply Filter
                    </button>
                </form>

                <?php if ($periodError !== ''): ?>
                    <p
                        role="alert"
                        class="mt-3 text-sm text-red-600"
                    >
                        <?= htmlspecialchars($periodError) ?>
                    </p>
                <?php else: ?>
                    <p class="mt-3 text-sm text-slate-500">
                        Selected period:
                        <strong class="font-semibold text-slate-700">
                            <?= htmlspecialchars($periodLabel) ?>
                        </strong>
                    </p>
                <?php endif; ?>

            </section>

            <?php if ($reportError !== ''): ?>
                <p role="alert" class="mb-5 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
                    <?= htmlspecialchars($reportError) ?>
                </p>

            <?php endif; ?>

            <?php if ($report !== null): ?>
                <p class="mb-5 text-sm text-slate-500 print:hidden">
                    Receipts include confirmed payments, approved extensions, paid late fees and verified payments awaiting refund.
                </p>

                <div class="hidden print:block">

                <div class="flex items-center
                            justify-between border-b
                            border-slate-300 pb-3">

                    <div>
                        <h1 class="font-display text-2xl font-bold">
                            Nova<span class="text-cyan-600">PS</span>
                        </h1>

                        <p class="text-sm text-slate-500">
                            Rental Management System
                        </p>
                    </div>

                    <span class="text-sm text-slate-500">
                        Business Report
                    </span>

                </div>

                <div class="my-4 text-center">

                    <h2 class="font-display text-xl font-bold">
                        Business Performance Report
                    </h2>

                    <p class="mt-1 text-sm text-slate-600">
                        Period: <?= htmlspecialchars($periodLabel) ?>
                    </p>

                </div>

            </div>
            

            <!-- Summary Cards -->
            <section
                aria-label="Business summary"
                class="report-summary grid grid-cols-2 gap-4 xl:grid-cols-4"
            >

            <article class="min-w-0 rounded-xl border border-slate-200 bg-white p-5">

                <h2 class="text-sm text-slate-500">
                    Net Cash Receipts
                </h2>

                <p class="mt-3 font-display text-xl font-bold wrap-anywhere text-indigo-600">

                    <?= report_rupiah(
                        $report['summary']['net_receipts']
                    ) ?>

                </p>

                <div class="mt-3 space-y-1 border-t border-slate-100 pt-2 text-xs">

                    <div class="flex flex-wrap justify-between gap-1">

                        <span class="text-slate-500">
                            Gross
                        </span>

                        <span class="font-medium">

                            <?= report_rupiah(
                                $report['summary']['receipts']
                            ) ?>

                        </span>

                    </div>

                    <div class="flex flex-wrap justify-between gap-1">

                        <span class="text-slate-500">
                            Refunds
                        </span>

                        <span class="font-medium text-red-600">

                            <?= report_rupiah(
                                $report['summary']['refunds']
                            ) ?>

                        </span>

                    </div>

                </div>

            </article>

                <article class="min-w-0 rounded-xl border
                                border-slate-200 bg-white p-5">
                    <h2 class="text-sm text-slate-500">
                        Total Bookings
                    </h2>

                    <p class="mt-3 font-display text-2xl font-bold">
                        <?= number_format($report['summary']['bookings'], 0, ',', '.') ?>
                    </p>
                </article>

                <article class="min-w-0 rounded-xl border
                                border-slate-200 bg-white p-5">
                    <h2 class="text-sm text-slate-500">
                        Units Rented
                    </h2>

                    <p class="mt-3 font-display text-2xl font-bold">
                        <?= number_format($report['summary']['units_rented'], 0, ',', '.') ?>
                    </p>
                </article>

                <article class="min-w-0 rounded-xl border
                                border-slate-200 bg-white p-5">
                    <h2 class="text-sm text-slate-500">
                        Approved Extensions
                    </h2>

                    <p class="mt-3 font-display text-2xl font-bold">
                        <?= number_format($report['summary']['extensions'], 0, ',', '.') ?>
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
            <section class="report-panel mt-5 min-w-0 rounded-xl border
                            border-slate-200 bg-white p-5">

                <h2 class="font-display text-lg font-semibold">
                    Cash Flow Overview
                </h2>

                <p class="mt-1 text-sm text-slate-500">
                    <?= $report['granularity'] === 'daily'
                        ? 'Daily receipts and completed refunds'
                        : 'Monthly receipts and completed refunds' ?>
                </p>

                <div class="report-revenue-canvas relative mt-5 h-72 w-full min-w-0">
                    <canvas id="revenue-chart"
                            role="img"
                            aria-label="Gross receipts, completed refunds and net cash receipts over the selected period">
                        Revenue chart for the selected period.
                    </canvas>
                </div>
            </section>

            <!-- Secondary Charts -->
            <div class="report-secondary-grid mt-5 grid min-w-0 grid-cols-1 gap-5 xl:grid-cols-2">

                <!-- Console Popularity -->
                <section class="report-panel min-w-0 rounded-xl border
                                border-slate-200 bg-white p-5">

                    <h2 class="font-display text-lg font-semibold">
                        Console Popularity
                    </h2>

                    <p class="mt-1 text-sm text-slate-500">
                        Number of rentals by console category.
                    </p>

                    <div class="report-small-canvas relative mt-5 h-64 w-full min-w-0">
                        <canvas id="console-chart"
                                role="img"
                                aria-label="PS3 and PS4 rental comparison">
                            PS3: <?= $report['consoles']['values'][0] ?> rentals. 
                            PS4: <?= $report['consoles']['values'][1] ?> rentals.
                        </canvas>
                    </div>
                </section>

                <!-- Payment Methods -->
                <section class="report-panel min-w-0 rounded-xl border
                                border-slate-200 bg-white p-5">

                    <h2 class="font-display text-lg font-semibold">
                        Payment Methods
                    </h2>

                    <p class="mt-1 text-sm text-slate-500">
                        Distribution of gross confirmed receipts before refunds.
                    </p>

                    <div class="report-small-canvas relative mt-5 h-64 w-full">
                        <canvas id="payment-chart"
                                role="img"
                                aria-label="Cash and QRIS payment distribution">
                            QRIS: <?= report_rupiah($report['payments']['values'][0]) ?>. 
                            Cash: <?= report_rupiah($report['payments']['values'][1]) ?>.
                        </canvas>
                    </div>
                </section>

            </div>

            <footer class="mt-5 hidden border-t
               border-slate-300 pt-3
               text-xs text-slate-500 print:block">

                <p>
                    Generated by NovaPS Rental Management System.
                </p>

                <p class="mt-1">
                    Generated at:
                    <?= (new DateTimeImmutable('now', $timezone))
                        ->format('d M Y, H:i') ?> WIB
                </p>

            </footer>

    <script type="application/json" id="report-data">
        <?= json_encode(
            $report,
            JSON_HEX_TAG
            | JSON_HEX_AMP
            | JSON_HEX_APOS
            | JSON_HEX_QUOT
            | JSON_THROW_ON_ERROR
        ) ?>
</script>

<?php endif; ?>

        </main>
    </div>
</body>
</html>
