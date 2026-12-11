/**
 * NovaPS - Admin Reports & Analytics (admin-reports.js)
 *
 * Halaman admin untuk laporan bisnis: pendapatan, popularitas console,
 * metode pembayaran, aktivitas rental. Fitur: Chart.js untuk visualisasi,
 * filter periode, export CSV, print/PDF, auto-refresh.
 *
 * @module admin/reports
 * @version 1.0.0
 * @requires Chart.js (via CDN) untuk grafik
 * @requires NovaPS namespace: Popup (popup.js)
 * @requires PHP Session admin (server-side auth)
 *
 * ============================================================
 * STRUKTUR HTML (WAJIB ADA)
 * ============================================================
 * Filter Periode:
 * - #report-period: select (7d, 30d, 90d, custom)
 * - #report-start-date, #report-end-date: input date (custom period)
 * - #apply-period: button terapkan filter
 *
 * KPI Cards:
 * - #kpi-revenue: total pendapatan
 * - #kpi-orders: total order
 * - #kpi-customers: total pelanggan unik
 * - #kpi-utilization: rata-rata utilization
 *
 * Charts (Canvas):
 * - #revenueChart: Line chart pendapatan harian
 * - #consoleChart: Doughnut chart popularitas console
 * - #paymentChart: Bar chart metode pembayaran
 * - #activityChart: Line chart aktivitas rental (start/end/extension)
 *
 * Actions:
 * - #refresh-reports: button refresh manual
 * - #export-csv: button export data ke CSV
 * - #print-report: button print/PDF
 *
 * ============================================================
 * STATE MANAGEMENT
 * ============================================================
 * - period: string - periode aktif ("7d"|"30d"|"90d"|"custom")
 * - startDate: string - tanggal mulai (YYYY-MM-DD) untuk custom
 * - endDate: string - tanggal akhir (YYYY-MM-DD) untuk custom
 * - charts: Object - instance Chart.js per chart (untuk destroy/update)
 * - loading: boolean - lock saat fetch data
 *
 * ============================================================
 * API ENDPOINTS
 * ============================================================
 * Base: /api/admin/reports/
 * - GET summary.php: ringkasan KPI & data chart
 *   Query: period, start_date, end_date
 *   Response: {
 *     kpi: {revenue, orders, customers, utilization},
 *     revenue_daily: [{date, revenue, orders}],
 *     console_popularity: [{device_name, count, revenue}],
 *     payment_methods: [{method, count, revenue}],
 *     rental_activity: [{date, starts, ends, extensions}]
 *   }
 * - GET export.php: export CSV
 *   Query: period, start_date, end_date, type (revenue|console|payment|activity)
 *
 * Semua request: credentials: "same-origin" (PHPSESSID cookie)
 * Cache: no-store
 *
 * ============================================================
 * FLOW KERJA
 * ============================================================
 * 1. Load halaman -> loadReports(period="30d")
 * 2. Render KPI cards & 4 charts Chart.js
 * 3. Admin ganti periode -> loadReports(period)
 * 4. Admin klik custom -> tampilkan date picker -> apply -> loadReports("custom", start, end)
 * 5. Admin klik Export CSV -> download file
 * 6. Admin klik Print -> window.print() (CSS @media print)
 * 7. Visibility change: loadReports(period) saat tab jadi visible
 *
 * ============================================================
 * CHART.JS CONFIGURATION
 * ============================================================
 * - Responsive: true, maintainAspectRatio: false
 * - Color palette: CSS variables (--chart-primary, --chart-secondary, dll)
 * - Tooltips: format Rupiah untuk revenue, angka untuk count
 * - Legend: bottom untuk doughnut, top untuk line/bar
 * - Animation: duration 750ms, easing easeOutQuart
 * - Grid: horizontal lines only, color rgba(0,0,0,0.05)
 *
 * ============================================================
 * PERIODE PRESET
 * ============================================================
 * - 7d: 7 hari terakhir
 * - 30d: 30 hari terakhir (default)
 * - 90d: 90 hari terakhir
 * - custom: rentang tanggal manual
 *
 * ============================================================
 * KEAMANAN
 * ============================================================
 * - PHP Session = source of truth (server-side admin auth)
 * - Semua API: credentials: "same-origin" (PHPSESSID cookie)
 * - Server-side validasi: hanya admin/owner yang bisa akses
 * - 401/403 response -> redirect ke /admin/login.php
 * - Rate limiting di server
 * - Export CSV: sanitasi output, tidak expose data sensitif
 *
 * ============================================================
 * ACCESSIBILITY & UX
 * ============================================================
 * - Chart canvas: aria-label deskriptif, fallback table untuk screen reader
 * - KPI cards: role="region", aria-label
 * - Date inputs: label terhubung, format DD/MM/YYYY
 * - Loading state: skeleton loader pada cards & charts
 * - Empty state: "Tidak ada data untuk periode ini"
 * - Print CSS: hide actions, show charts sebagai image
 * - Responsive: chart resize otomatis via Chart.js
 */

(() => {
    "use strict";

    // ============================================================
    // HELPER & DOM ELEMENTS
    // ============================================================
    const $ = id => document.getElementById(id);

    // Filter Periode
    const periodSelect = $("#report-period");
    const startDateInput = $("#report-start-date");
    const endDateInput = $("#report-end-date");
    const applyPeriodBtn = $("#apply-period");
    const customDateGroup = $("#custom-date-group");

    // KPI Cards
    const kpiRevenue = $("#kpi-revenue");
    const kpiOrders = $("#kpi-orders");
    const kpiCustomers = $("#kpi-customers");
    const kpiUtilization = $("#kpi-utilization");

    // Chart Containers
    const revenueChartCtx = $("#revenueChart")?.getContext("2d");
    const consoleChartCtx = $("#consoleChart")?.getContext("2d");
    const paymentChartCtx = $("#paymentChart")?.getContext("2d");
    const activityChartCtx = $("#activityChart")?.getContext("2d");

    // Actions
    const refreshButton = $("#refresh-reports");
    const exportCsvButton = $("#export-csv");
    const printButton = $("#print-report");
    const messageEl = $("#reports-message");

    // Guard: elemen wajib ada
    if (!periodSelect || !kpiRevenue || !revenueChartCtx) return;

    // State
    let currentPeriod = "30d";
    let startDate = "";
    let endDate = "";
    let charts = {}; // Menyimpan instance Chart.js
    let loading = false;

    // ============================================================
    // HELPER: FORMAT RUPIAH
    // ============================================================
    /**
     * Format angka ke Rupiah Indonesia
     * @param {number|string} amount
     * @returns {string} "Rp 10.000"
     */
    const money = amount => new Intl.NumberFormat("id-ID", {
        style: "currency",
        currency: "IDR",
        maximumFractionDigits: 0
    }).format(Number(amount) || 0);

    // ============================================================
    // HELPER: FORMAT ANGKA (RIBUAAN)
    // ============================================================
    /**
     * Format angka dengan pemisah ribuan
     * @param {number|string} num
     * @returns {string} "1.234"
     */
    const numberFormat = num => new Intl.NumberFormat("id-ID").format(Number(num) || 0);

    // ============================================================
    // HELPER: API RESPONSE HANDLING
    // ============================================================
    /**
     * Parse JSON response & validasi auth
     * @param {Response} response
     * @returns {Promise<any>} result.data
     * @throws {Error}
     */
    async function readJSON(response) {
        if (response.status === 401 || response.status === 403) {
            location.replace("/admin/login.php");
            throw new Error("Sesi admin tidak valid.");
        }

        const data = await response.json();

        if (!response.ok || data.success !== true) {
            throw new Error(data.message || "Gagal memuat laporan.");
        }

        return data.data;
    }

    // ============================================================
    // CHART COLOR PALETTE (CSS Variables)
    // ============================================================
    const chartColors = {
        primary: getComputedStyle(document.documentElement).getPropertyValue("--chart-primary").trim() || "#2563eb",
        success: getComputedStyle(document.documentElement).getPropertyValue("--chart-success").trim() || "#16a34a",
        warning: getComputedStyle(document.documentElement).getPropertyValue("--chart-warning").trim() || "#f59e0b",
        danger: getComputedStyle(document.documentElement).getPropertyValue("--chart-danger").trim() || "#dc2626",
        info: getComputedStyle(document.documentElement).getPropertyValue("--chart-info").trim() || "#0ea5e9",
        purple: getComputedStyle(document.documentElement).getPropertyValue("--chart-purple").trim() || "#9333ea",
        gray: getComputedStyle(document.documentElement).getPropertyValue("--chart-gray").trim() || "#6b7280"
    };

    const chartColorArray = [
        chartColors.primary,
        chartColors.success,
        chartColors.warning,
        chartColors.danger,
        chartColors.info,
        chartColors.purple,
        chartColors.gray
    ];

    // ============================================================
    // CHART DEFAULT OPTIONS
    // ============================================================
    const defaultOptions = {
        responsive: true,
        maintainAspectRatio: false,
        animation: { duration: 750, easing: "easeOutQuart" },
        plugins: {
            legend: { position: "bottom", labels: { usePointStyle: true, padding: 20 } },
            tooltip: {
                backgroundColor: "rgba(0,0,0,0.8)",
                padding: 12,
                titleFont: { size: 13 },
                bodyFont: { size: 12 },
                cornerRadius: 8
            }
        },
        scales: {
            x: { grid: { display: false }, ticks: { color: "#6b7280" } },
            y: {
                grid: { color: "rgba(0,0,0,0.05)", drawBorder: false },
                ticks: { color: "#6b7280", callback: v => money(v) },
                beginAtZero: true
            }
        }
    };

    // ============================================================
    // DESTROY EXISTING CHARTS
    // ============================================================
    function destroyCharts() {
        Object.values(charts).forEach(chart => {
            if (chart && typeof chart.destroy === "function") {
                chart.destroy();
            }
        });
        charts = {};
    }

    // ============================================================
    // CREATE REVENUE CHART (Line)
    // ============================================================
    function createRevenueChart(data) {
        const ctx = revenueChartCtx;
        if (!ctx) return;

        destroyCharts(); // Destroy all first, then recreate

        charts.revenue = new Chart(ctx, {
            type: "line",
            data: {
                labels: data.map(d => d.date),
                datasets: [{
                    label: "Pendapatan Harian",
                    data: data.map(d => d.revenue),
                    borderColor: chartColors.primary,
                    backgroundColor: chartColors.primary + "20", // 12% opacity
                    fill: true,
                    tension: 0.3,
                    pointRadius: 4,
                    pointHoverRadius: 6,
                    pointBackgroundColor: chartColors.primary
                }]
            },
            options: {
                ...defaultOptions,
                plugins: {
                    ...defaultOptions.plugins,
                    tooltip: {
                        ...defaultOptions.plugins.tooltip,
                        callbacks: {
                            label: ctx => `Pendapatan: ${money(ctx.raw)}`,
                            title: ctx => ctx[0].label
                        }
                    }
                },
                scales: {
                    ...defaultOptions.scales,
                    y: { ...defaultOptions.scales.y, ticks: { ...defaultOptions.scales.y.ticks, callback: v => money(v) } }
                }
            }
        });
    }

    // ============================================================
    // CREATE CONSOLE POPULARITY CHART (Doughnut)
    // ============================================================
    function createConsoleChart(data) {
        const ctx = consoleChartCtx;
        if (!ctx) return;

        charts.console = new Chart(ctx, {
            type: "doughnut",
            data: {
                labels: data.map(d => d.device_name),
                datasets: [{
                    label: "Jumlah Rental",
                    data: data.map(d => d.count),
                    backgroundColor: chartColorArray,
                    borderWidth: 2,
                    borderColor: "#fff",
                    hoverOffset: 8
                }]
            },
            options: {
                ...defaultOptions,
                cutout: "60%",
                plugins: {
                    ...defaultOptions.plugins,
                    legend: { position: "right", labels: { usePointStyle: true, padding: 15 } },
                    tooltip: {
                        ...defaultOptions.plugins.tooltip,
                        callbacks: {
                            label: ctx => `${ctx.label}: ${numberFormat(ctx.raw)} rental (${money(data[ctx.dataIndex].revenue)})`
                        }
                    }
                }
            }
        });
    }

    // ============================================================
    // CREATE PAYMENT METHOD CHART (Bar)
    // ============================================================
    function createPaymentChart(data) {
        const ctx = paymentChartCtx;
        if (!ctx) return;

        charts.payment = new Chart(ctx, {
            type: "bar",
            data: {
                labels: data.map(d => d.method),
                datasets: [
                    {
                        label: "Jumlah Transaksi",
                        data: data.map(d => d.count),
                        backgroundColor: chartColors.primary + "80",
                        borderColor: chartColors.primary,
                        borderWidth: 1,
                        yAxisID: "y"
                    },
                    {
                        label: "Total Pendapatan",
                        data: data.map(d => d.revenue),
                        backgroundColor: chartColors.success + "80",
                        borderColor: chartColors.success,
                        borderWidth: 1,
                        yAxisID: "y1",
                        type: "line",
                        tension: 0.3,
                        fill: false,
                        pointRadius: 4
                    }
                ]
            },
            options: {
                ...defaultOptions,
                scales: {
                    x: { grid: { display: false }, ticks: { color: "#6b7280" } },
                    y: {
                        type: "linear",
                        position: "left",
                        grid: { color: "rgba(0,0,0,0.05)" },
                        ticks: { color: "#6b7280", callback: v => numberFormat(v) },
                        beginAtZero: true
                    },
                    y1: {
                        type: "linear",
                        position: "right",
                        grid: { drawOnChartArea: false },
                        ticks: { color: "#6b7280", callback: v => money(v) },
                        beginAtZero: true
                    }
                },
                plugins: {
                    ...defaultOptions.plugins,
                    tooltip: {
                        ...defaultOptions.plugins.tooltip,
                        callbacks: {
                            label: ctx => {
                                if (ctx.datasetIndex === 0) return `Transaksi: ${numberFormat(ctx.raw)}`;
                                return `Pendapatan: ${money(ctx.raw)}`;
                            }
                        }
                    }
                }
            }
        });
    }

    // ============================================================
    // CREATE RENTAL ACTIVITY CHART (Line Multi)
    // ============================================================
    function createActivityChart(data) {
        const ctx = activityChartCtx;
        if (!ctx) return;

        charts.activity = new Chart(ctx, {
            type: "line",
            data: {
                labels: data.map(d => d.date),
                datasets: [
                    {
                        label: "Mulai Rental",
                        data: data.map(d => d.starts),
                        borderColor: chartColors.info,
                        backgroundColor: chartColors.info + "20",
                        fill: true,
                        tension: 0.3,
                        pointRadius: 3
                    },
                    {
                        label: "Selesai Rental",
                        data: data.map(d => d.ends),
                        borderColor: chartColors.success,
                        backgroundColor: chartColors.success + "20",
                        fill: true,
                        tension: 0.3,
                        pointRadius: 3
                    },
                    {
                        label: "Perpanjangan",
                        data: data.map(d => d.extensions),
                        borderColor: chartColors.warning,
                        backgroundColor: chartColors.warning + "20",
                        fill: true,
                        tension: 0.3,
                        pointRadius: 3,
                        borderDash: [5, 5]
                    }
                ]
            },
            options: {
                ...defaultOptions,
                scales: {
                    ...defaultOptions.scales,
                    y: { ...defaultOptions.scales.y, ticks: { ...defaultOptions.scales.y.ticks, callback: v => numberFormat(v) } }
                },
                plugins: {
                    ...defaultOptions.plugins,
                    tooltip: {
                        ...defaultOptions.plugins.tooltip,
                        callbacks: {
                            label: ctx => `${ctx.dataset.label}: ${numberFormat(ctx.raw)}`
                        }
                    }
                }
            }
        });
    }

    // ============================================================
    // LOAD REPORTS DATA
    // ============================================================
    /**
     * Fetch data laporan dari API & render KPI + charts
     * @param {string} period - "7d"|"30d"|"90d"|"custom"
     * @param {string} start - Tanggal mulai (YYYY-MM-DD) untuk custom
     * @param {string} end - Tanggal akhir (YYYY-MM-DD) untuk custom
     */
    async function loadReports(period, start = "", end = "") {
        if (loading) return;

        loading = true;
        currentPeriod = period;
        startDate = start;
        endDate = end;

        refreshButton.disabled = true;
        messageEl.textContent = "Memuat laporan...";

        // Show skeleton loading state
        [kpiRevenue, kpiOrders, kpiCustomers, kpiUtilization].forEach(el => {
            if (el) el.classList.add("skeleton");
        });

        const params = new URLSearchParams({ period });
        if (period === "custom") {
            params.append("start_date", start);
            params.append("end_date", end);
        }

        try {
            const response = await fetch(
                `/api/admin/reports/summary.php?${params.toString()}`,
                { credentials: "same-origin", cache: "no-store" }
            );

            const report = await readJSON(response);

            // Update KPI Cards
            kpiRevenue.textContent = money(report.kpi.revenue);
            kpiOrders.textContent = numberFormat(report.kpi.orders);
            kpiCustomers.textContent = numberFormat(report.kpi.customers);
            kpiUtilization.textContent = `${report.kpi.utilization}%`;

            // Remove skeleton
            [kpiRevenue, kpiOrders, kpiCustomers, kpiUtilization].forEach(el => {
                if (el) el.classList.remove("skeleton");
            });

            // Create/Update Charts
            createRevenueChart(report.revenue_daily || []);
            createConsoleChart(report.console_popularity || []);
            createPaymentChart(report.payment_methods || []);
            createActivityChart(report.rental_activity || []);

            messageEl.textContent = `Laporan periode ${getPeriodLabel(period)}${period === "custom" ? ` (${start} s.d. ${end})` : ""} dimuat.`;

        } catch (error) {
            messageEl.textContent = error.message;
            [kpiRevenue, kpiOrders, kpiCustomers, kpiUtilization].forEach(el => {
                if (el) el.classList.remove("skeleton");
            });
        } finally {
            loading = false;
            refreshButton.disabled = false;
        }
    }

    // ============================================================
    // HELPER: PERIOD LABEL
    // ============================================================
    function getPeriodLabel(period) {
        const labels = { "7d": "7 Hari", "30d": "30 Hari", "90d": "90 Hari", "custom": "Custom" };
        return labels[period] || period;
    }

    // ============================================================
    // EXPORT CSV
    // ============================================================
    async function exportCSV() {
        if (loading) return;

        const type = prompt("Jenis data export (revenue/console/payment/activity):", "revenue");
        if (!type) return;

        const validTypes = ["revenue", "console", "payment", "activity"];
        if (!validTypes.includes(type)) {
            await Popup.error("Tipe export tidak valid.", "Export Gagal");
            return;
        }

        const params = new URLSearchParams({ period: currentPeriod, type });
        if (currentPeriod === "custom") {
            params.append("start_date", startDate);
            params.append("end_date", endDate);
        }

        try {
            const response = await fetch(
                `/api/admin/reports/export.php?${params.toString()}`,
                { credentials: "same-origin", cache: "no-store" }
            );

            if (response.status === 401 || response.status === 403) {
                location.replace("/admin/login.php");
                return;
            }

            const blob = await response.blob();
            const url = URL.createObjectURL(blob);
            const a = document.createElement("a");
            a.href = url;
            a.download = `laporan-${type}-${currentPeriod}-${new Date().toISOString().slice(0,10)}.csv`;
            document.body.appendChild(a);
            a.click();
            document.body.removeChild(a);
            URL.revokeObjectURL(url);

            await Popup.success("File CSV berhasil diunduh.", "Export Berhasil");

        } catch (error) {
            await Popup.error(error.message, "Export Gagal");
        }
    }

    // ============================================================
    // PRINT REPORT
    // ============================================================
    function printReport() {
        // Trigger print dialog (CSS @media print akan handle layout)
        window.print();
    }

    // ============================================================
    // EVENT LISTENERS
    // ============================================================

    // Period preset change
    periodSelect.addEventListener("change", () => {
        const period = periodSelect.value;
        customDateGroup.hidden = period !== "custom";
        if (period !== "custom") {
            loadReports(period);
        }
    });

    // Apply custom period
    applyPeriodBtn.addEventListener("click", () => {
        const start = startDateInput.value;
        const end = endDateInput.value;

        if (!start || !end) {
            Popup.error("Tanggal mulai dan akhir wajib diisi.", "Periode Tidak Lengkap");
            return;
        }
        if (new Date(start) > new Date(end)) {
            Popup.error("Tanggal mulai tidak boleh lebih besar dari tanggal akhir.", "Periode Tidak Valid");
            return;
        }

        loadReports("custom", start, end);
    });

    // Refresh manual
    refreshButton.addEventListener("click", () => {
        loadReports(currentPeriod, startDate, endDate);
    });

    // Export CSV
    exportCsvButton.addEventListener("click", exportCSV);

    // Print
    printButton.addEventListener("click", printReport);

    // Visibility change: refresh saat tab jadi visible
    document.addEventListener("visibilitychange", () => {
        if (!document.hidden) {
            loadReports(currentPeriod, startDate, endDate);
        }
    });

    // ============================================================
    // INITIAL LOAD
    // ============================================================
    // Default: 30 hari
    customDateGroup.hidden = true;
    loadReports("30d");
})();