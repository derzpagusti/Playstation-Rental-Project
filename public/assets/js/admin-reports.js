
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

                datasets: [{
                    label: "Revenue",
                    data: revenue.values,

                    borderColor: colors.indigo,
                    backgroundColor: "rgba(99,102,241,.10)",

                    borderWidth: 2,
                    pointRadius: 3,
                    pointHoverRadius: 5,

                    fill: true,
                    tension: 0.3
                }]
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
                        display: false
                    },

                    tooltip: {
                        callbacks: {
                            label: (context) =>
                                rupiah.format(context.parsed.y)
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
