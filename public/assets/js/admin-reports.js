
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
       Chart Initialization
       ======================================== */

    function initializeCharts() {

        if (typeof Chart === "undefined") {
            throw new Error("Chart.js failed to load.");
        }

        Chart.defaults.font.family = "Inter, sans-serif";
        Chart.defaults.color = colors.slate;

        Chart.defaults.animation = window.matchMedia(
            "(prefers-reduced-motion: reduce)"
        ).matches ? false : { duration: 400 };

        renderRevenueChart();
        renderConsoleChart();
        renderPaymentChart();
    }

    /* ========================================
       Revenue Overview
       ======================================== */

    function renderRevenueChart() {
        new Chart($("revenue-chart"), {
            type: "line",

            data: {
                labels: ["Jun", "Jul", "Aug", "Sep", "Oct", "Nov"],

                datasets: [{
                    label: "Revenue",
                    data: [
                        4500000,
                        5800000,
                        5200000,
                        6900000,
                        7750000,
                        8750000
                    ],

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

    function renderConsoleChart() {
        new Chart($("console-chart"), {
            type: "bar",

            data: {
                labels: ["PS3", "PS4"],

                datasets: [{
                    label: "Rentals",
                    data: [38, 64],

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

    /* ========================================
       Payment Methods
       ======================================== */

    function renderPaymentChart() {
        new Chart($("payment-chart"), {
            type: "doughnut",

            data: {
                labels: ["QRIS", "Cash"],

                datasets: [{
                    data: [
                        5950000,
                        2800000
                    ],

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
