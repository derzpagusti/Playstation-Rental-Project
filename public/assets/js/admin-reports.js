
(() => {
    "use strict";

    const $ = (id) => document.getElementById(id);

    const rupiah = new Intl.NumberFormat("id-ID", {
        style: "currency",
        currency: "IDR",
        maximumFractionDigits: 0
    });

    const colors = {
        indigo: "#6366f1",
        cyan: "#22d3ee",
        slate: "#64748b",
        grid: "#e2e8f0"
    };

    /* ========================================
       Shared Admin Header
       ======================================== */

    const adminButton = $("adminBtn");

    adminButton?.addEventListener("click", () => {
        const wrapper = adminButton.parentElement;
        const isOpen = wrapper.hasAttribute("data-open");

        wrapper.toggleAttribute("data-open", !isOpen);

        adminButton.setAttribute(
            "aria-expanded",
            String(!isOpen)
        );
    });

    $("adminLogout")?.addEventListener("click", async () => {
        try {
            const response = await fetch("/api/admin/logout.php", {
                method: "POST",
                credentials: "same-origin",
                cache: "no-store"
            });

            if (!response.ok) {
                throw new Error("Logout gagal");
            }

            location.replace("/admin/login.php");

        } catch (error) {
            await Popup.error(
                error.message,
                "Logout Failed"
            );
        }
    });


    /* ========================================
    Report Period Filter
    ======================================== */

    const periodSelect = $("report-period");
    const customRange = $("custom-date-range");
    const startDate = $("start-date");
    const endDate = $("end-date");

    function updateDateRange() {
        const isCustom = periodSelect.value === "custom";

        customRange.hidden = !isCustom;

        startDate.disabled = !isCustom;
        endDate.disabled = !isCustom;
    }

    function validateDateRange() {
        const invalid =
            startDate.value &&
            endDate.value &&
            startDate.value > endDate.value;

        endDate.setCustomValidity(
            invalid
                ? "End date cannot be before start date."
                : ""
        );
    }

    periodSelect.addEventListener("change", () => {
        updateDateRange();
        validateDateRange();
    });

    startDate.addEventListener("change", validateDateRange);
    endDate.addEventListener("change", validateDateRange);

    updateDateRange();
    validateDateRange();


    /* ========================================
       Chart Initialization
       ======================================== */

    function initializeCharts() {
        const dataElement = $("report-data");

        if (!dataElement) {
            return;
        }

        if (typeof Chart === "undefined") {
            throw new Error("Chart.js failed to load.");
        }

        const report = JSON.parse(
            dataElement.textContent
        );

        Chart.defaults.font.family = "Inter, sans-serif";
        Chart.defaults.color = colors.slate;

        Chart.defaults.animation = window.matchMedia(
            "(prefers-reduced-motion: reduce)"
        ).matches ? false : { duration: 400 };

        renderRevenueChart(report.revenue);
        renderConsoleChart(report.consoles);
        renderPaymentChart(report.payments);
    }

    /* ========================================
       Revenue Overview
       ======================================== */

    function renderRevenueChart(revenue) {
        new Chart($("revenue-chart"), {
            type: "line",

            data: {
                labels: revenue.labels,

            datasets: [
                {
                    label: "Gross Receipts",
                    data: revenue.values,
                    borderColor: colors.indigo,
                    backgroundColor: "rgba(99,102,241,.10)",
                    borderWidth: 2,
                    pointRadius: 3,
                    fill: false,
                    tension: 0.3
                },
                {
                    label: "Refunds",
                    data: revenue.refunds,
                    borderColor: "#dc2626",
                    backgroundColor: "#dc2626",
                    borderWidth: 2,
                    pointRadius: 3,
                    fill: false,
                    tension: 0.3
                },
                {
                    label: "Net Cash Receipts",
                    data: revenue.net_values,
                    borderColor: "#16a34a",
                    backgroundColor: "rgba(22,163,74,.08)",
                    borderWidth: 2,
                    pointRadius: 3,
                    fill: false,
                    tension: 0.3
                }
            ]
            },

            options: {
                responsive: true,
                maintainAspectRatio: false,

                interaction: {
                    mode: "index",
                    intersect: false
                },

                plugins: {
                    legend: {
                        display: true,
                        position: "bottom",
                        labels: {
                            usePointStyle: true
                        }
                    },

                    tooltip: {
                        callbacks: {
                        label: (context) => `${context.dataset.label}: ${rupiah.format(context.parsed.y)}`
                        }
                    }
                },

                scales: {
                    x: {
                        grid: {
                            display: false
                        }
                    },

                    y: {
                        beginAtZero: true,

                        grid: {
                            color: colors.grid
                        },

                        ticks: {
                            callback: (value) =>
                                rupiah.format(value)
                        }
                    }
                }
            }
        });
    }

    /* ========================================
       Console Popularity
       ======================================== */

    function renderConsoleChart(consoles) {
        if (consoles.values.every(value => value === 0)) {
            showEmptyChart("console-chart", "No rentals in this period");

            return;
        }

        new Chart($("console-chart"), {
            type: "bar",

            data: {
                labels: consoles.labels,

                datasets: [{
                    label: "Rentals",
                    data: consoles.values,

                    backgroundColor: [
                        colors.cyan,
                        colors.indigo
                    ],

                    borderRadius: 6,
                    maxBarThickness: 36
                }]
            },

            options: {
                indexAxis: "y",
                responsive: true,
                maintainAspectRatio: false,

                plugins: {
                    legend: {
                        display: false
                    }
                },

                scales: {
                    x: {
                        beginAtZero: true,

                        grid: {
                            color: colors.grid
                        },

                        ticks: {
                            precision: 0
                        }
                    },

                    y: {
                        grid: {
                            display: false
                        }
                    }
                }
            }
        });
    }

    function showEmptyChart(id, message) {
        const container = $(id).parentElement;

        const text = document.createElement("p");

        text.className = "flex h-full items-center justify-center " + "text-center text-sm text-slate-500";

        text.textContent = message;

        container.replaceChildren(text);
    }

    /* ========================================
       Payment Methods
       ======================================== */

    function renderPaymentChart(payments) {
        if (payments.values.every(value => value === 0)) {
            showEmptyChart("payment-chart", "No confirmed payments in this period.");

            return; 
        }
        new Chart($("payment-chart"), {
            type: "doughnut",

            data: {
                labels: payments.labels,

                datasets: [{
                    data: payments.values,

                    backgroundColor: [
                        colors.indigo,
                        colors.cyan
                    ],

                    borderColor: "#ffffff",
                    borderWidth: 3,
                    hoverOffset: 4
                }]
            },

            options: {
                responsive: true,
                maintainAspectRatio: false,
                cutout: "68%",

                plugins: {
                    legend: {
                        position: "bottom",

                        labels: {
                            usePointStyle: true,
                            padding: 20
                        }
                    },

                    tooltip: {
                        callbacks: {
                            label: (context) =>
                                `${context.label}: ${rupiah.format(context.raw)}`
                        }
                    }
                }
            }
        });
    }

    /* ========================================
    Print / PDF Report
    ======================================== */

    $("print-report")?.addEventListener("click", () => {
        window.print();
    });

    function resizeReportCharts(printing = false) {
        if (typeof Chart === "undefined") {
            return;
        }

        const printSizes = {
            "revenue-chart": {
                width: 676,
                height: 220
            },

            "console-chart": {
                width: 318,
                height: 190
            },

            "payment-chart": {
                width: 318,
                height: 190
            }
        };

        for (const [id, size] of Object.entries(printSizes)) {
            const canvas = $(id);

            if (!canvas) continue;

            const chart = Chart.getChart(canvas);

            if (!chart) continue;

            chart.stop();

            if (printing) {
                chart.resize(
                    size.width,
                    size.height
                );
            } else {
                chart.resize();
            }

            chart.update("none");
        }
    }

    window.addEventListener("beforeprint", () => {
        resizeReportCharts(true);
    });

    window.addEventListener("afterprint", () => {
        resizeReportCharts();
    });

    /* ========================================
    Export CSV Report
    ======================================== */

    function csvCell(value) {
        const text = String(value ?? "");

        return `"${text.replace(/"/g, '""')}"`;
    }

    $("export-csv")?.addEventListener("click", () => {

        const dataElement = $("report-data");

        if (!dataElement) {
            return;
        }

        const report = JSON.parse(
            dataElement.textContent
        );

        const rows = [
            ["NovaPS Business Report"],

            [
                "Period",
                report.period.start,
                report.period.end
            ],

            [],

            ["Summary", "Value"],

            ["Gross Receipts", report.summary.receipts],
            ["Completed Refunds", report.summary.refunds],
            ["Net Cash Receipts", report.summary.net_receipts],
            ["Total Bookings", report.summary.bookings],
            ["Units Rented", report.summary.units_rented],
            ["Approved Extensions", report.summary.extensions],

            [],

            [
                "Date",
                "Gross Receipts (IDR)",
                "Refunds (IDR)",
                "Net Cash Receipts (IDR)"
            ],

            ...report.revenue.labels.map(
                (label, index) => [
                    label,
                    report.revenue.values[index],
                    report.revenue.refunds[index],
                    report.revenue.net_values[index]
                ]
            ),

            [],

            ["Console", "Total Rentals"],

            ...report.consoles.labels.map(
                (label, index) => [
                    label,
                    report.consoles.values[index]
                ]
            ),

            [],

            ["Payment Method", "Gross Receipts (IDR)"],

            ...report.payments.labels.map(
                (label, index) => [
                    label,
                    report.payments.values[index]
                ]
            )
        ];

        const csv = rows.map(
            row => row.map(csvCell).join(",")
        ).join("\r\n");

        const blob = new Blob(
            ["\uFEFF", csv],
            { type: "text/csv;charset=utf-8;" }
        );

        const url = URL.createObjectURL(blob);
        const link = document.createElement("a");

        link.href = url;

        link.download =
            `NovaPS-Report-${report.period.start}` +
            `-to-${report.period.end}.csv`;

        document.body.appendChild(link);

        link.click();
        link.remove();

        setTimeout(() => {
            URL.revokeObjectURL(url);
        }, 1000);
    });

    try {
        initializeCharts();

    } catch (error) {
        const message = $("report-chart-error");

        message.textContent =
            error.message || "Unable to display charts.";

        message.hidden = false;

        console.error(error);
    }

})();
