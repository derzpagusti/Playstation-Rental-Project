/*
 * NovaPS Admin Dashboard - PostgreSQL-backed
 * PHP Session + admin API
 */
(() => {
  "use strict";

  const API = "/api/admin";
  const rupiah = value =>
    new Intl.NumberFormat("id-ID", {
      style: "currency",
      currency: "IDR",
      maximumFractionDigits: 0
    }).format(Number(value) || 0);

  const el = id => document.getElementById(id);

  let revenueChart = null;

  const numberFormatter = new Intl.NumberFormat("id-ID");

  async function getJSON(path) {
    const response = await fetch(`${API}/${path}`, {
      credentials: "same-origin",
      cache: "no-store"
    });

    if (response.status === 401 || response.status === 403) {
      location.replace("/admin/login.php");
      throw new Error("Sesi admin tidak valid.");
    }

    const result = await response.json();

    if (!response.ok || result.success !== true) {
      throw new Error(result.message || "Gagal mengambil data.");
    }

    return result;
  }

  function setText(selector, value) {
    const target = document.querySelector(selector);
    if (target) target.textContent = String(value);
  }

  function renderMetrics(attribute, values, formatter) {
      document
          .querySelectorAll(`[${attribute}]`)
          .forEach(element => {
              const key = element.getAttribute(attribute);

              const value = values[key];

              element.textContent =
                  value === null ||
                  value === undefined ||
                  !Number.isFinite(Number(value))
                      ? "—"
                      : formatter(Number(value), key);
          });
  }


  function renderSummary(data) {

      const orders = data.orders || {};

      const operations = data.operations || {};

      const financial = data.financial || {};


      /* Order Management */

      renderMetrics(
          "data-order-metric",
          orders,
          value => numberFormatter.format(value)
      );


      /* Rental Operations */

      renderMetrics(
          "data-operation-metric",
          operations,
          value => numberFormatter.format(value)
      );


      /* Monthly Financial Overview */

      renderMetrics(
          "data-financial-metric",
          financial,
          (value, key) => {

              if (key === "units_rented") {
                  return numberFormatter.format(value);
              }

              return rupiah(value);
          }
      );


      /* Financial Period */

      setText(
          "#dashboard-financial-period",
          financial.period?.label || "Current month"
      );


      /* Delayed Delivery Alert */

      const delayedAlert =
          el("dashboard-delayed-alert");

      if (delayedAlert) {
          delayedAlert.hidden =
              Number(orders.delayed_delivery || 0) === 0;
      }


      /* Financial Chart */

      renderFinancialChart(
          financial.chart
      );
  }


function renderFinancialChart(data) {

        const canvas =
            el("dashboard-revenue-chart");

        const container =
            el("dashboard-chart-container");

        const errorMessage =
            el("dashboard-chart-error");

        if (!canvas) return;

        const validData =
            data &&
            Array.isArray(data.labels) &&
            Array.isArray(data.gross_receipts) &&
            Array.isArray(data.refunds) &&
            Array.isArray(data.net_receipts) &&
            data.gross_receipts.length === data.labels.length &&
            data.refunds.length === data.labels.length &&
            data.net_receipts.length === data.labels.length;

        if (
            typeof window.Chart !== "function" ||
            !validData
        ) {
            revenueChart?.destroy();

            revenueChart = null;

            if (errorMessage) {
                errorMessage.hidden = false;
            }

            if (container) {
                container.hidden = true;
            }

            return;
        }

        try {
            if (errorMessage) {
                errorMessage.hidden = true;
            }

            if (container) {
                container.hidden = false;
            }

            const datasets = [

                {
                    label: "Gross Receipts",

                    data: data.gross_receipts,

                    borderColor: "#4f46e5",

                    backgroundColor:
                        "rgba(79, 70, 229, 0.08)",

                    borderWidth: 2.5,

                    pointRadius: 2,

                    pointHoverRadius: 5,

                    tension: 0.25,

                    fill: true
                },

                {
                    label: "Refunds",

                    data: data.refunds,

                    borderColor: "#dc2626",

                    borderWidth: 2,

                    pointRadius: 2,

                    pointHoverRadius: 5,

                    tension: 0.25,

                    fill: false
                },

                {
                    label: "Net Receipts",

                    data: data.net_receipts,

                    borderColor: "#059669",

                    borderWidth: 2,

                    borderDash: [5, 4],

                    pointRadius: 2,

                    pointHoverRadius: 5,

                    tension: 0.25,

                    fill: false
                }
            ];


            // Reuse the existing chart when refreshing.

            if (revenueChart) {

                revenueChart.data.labels =
                    data.labels;

                revenueChart.data.datasets =
                    datasets;

                revenueChart.update("none");

                return;
            }


            revenueChart = new window.Chart(
                canvas,
                {
                    type: "line",

                    data: {
                        labels: data.labels,
                        datasets
                    },

                    options: {

                        responsive: true,

                        maintainAspectRatio: false,

                        animation: false,

                        interaction: {
                            mode: "index",
                            intersect: false
                        },

                        plugins: {

                            legend: {
                                position: "bottom",

                                labels: {
                                    usePointStyle: true,
                                    boxWidth: 8,
                                    padding: 16
                                }
                            },

                            tooltip: {
                                callbacks: {
                                    label(context) {
                                        return (
                                            context.dataset.label +
                                            ": " +
                                            rupiah(context.parsed.y)
                                        );
                                    }
                                }
                            }
                        },

                        scales: {

                            x: {

                                grid: {
                                    display: false
                                },

                                ticks: {
                                    maxTicksLimit: 10,
                                    maxRotation: 0
                                }
                            },

                            y: {

                                beginAtZero: true,

                                ticks: {
                                    callback(value) {
                                        return rupiah(value);
                                    }
                                },

                                grid: {
                                    color:
                                        "rgba(148, 163, 184, 0.18)"
                                }
                            }
                        }
                    }
                }
            );

        } catch (error) {

            console.error(
                "Dashboard chart failed:",
                error
            );

            revenueChart?.destroy();

            revenueChart = null;

            if (errorMessage) {
                errorMessage.hidden = false;
            }

            if (container) {
                container.hidden = true;
            }
        }
    }

  function td(value) {
    const cell = document.createElement("td");
    cell.className =
      "border-b border-slate-300 px-2 py-3 align-middle";
    cell.textContent = String(value ?? "—");
    return cell;
  }

  function dateText(date) {
    if (!date) return "—";

    const parsed = new Date(date);
    if (Number.isNaN(parsed.getTime())) return "—";

    return parsed.toLocaleString("id-ID", {
      timeZone: "Asia/Jakarta",
      dateStyle: "medium",
      timeStyle: "short"
    });
  }

  function actionLabel(type) {
      const labels = {
          verify_payment: "Verify Payment",
          confirm_cash: "Confirm Cash",
          ship_order: "Ship Order",
          confirm_delivery: "Confirm Delivery",
          review_refund: "Review Refund",
          process_refund: "Process Refund"
      };

      return labels[type] || "Review Order";
  }

  function actionColor(type) {
      switch (type) {

          case "verify_payment":
          case "confirm_cash":
              return "bg-indigo-50 text-indigo-700";

          case "ship_order":
              return "bg-blue-50 text-blue-700";

          case "confirm_delivery":
              return "bg-cyan-50 text-cyan-700";

          case "review_refund":
          case "process_refund":
              return "bg-amber-50 text-amber-700";

          default:
              return "bg-slate-100 text-slate-700";
      }
  }

  function createActionCell(booking) {

      const cell = td("");

      const label = document.createElement("span");

      label.className =
          "inline-flex rounded-md px-2.5 py-1 " +
          "text-xs font-semibold " +
          actionColor(booking.action_type);

      label.textContent =
          actionLabel(booking.action_type);

      cell.appendChild(label);

      if (booking.is_delayed === true) {

          const warning =
              document.createElement("p");

          warning.className =
              "mt-1 text-xs font-semibold text-red-600";

          warning.textContent =
              "Delayed Delivery";

          cell.appendChild(warning);
      }

      return cell;
  }

  const orderDetail = window.NovaOrderDetail;
  const modal = el("orderModal");


  function renderQueue(bookings, total = bookings.length) {

      const head = el("queue-head");

      const body = el("queue-body");

      const empty = el("queue-empty");

      if (!head || !body) return;

      head.replaceChildren();

      body.replaceChildren();


      /* Queue Summary */

      setText(
          "#dashboard-queue-count",
          numberFormatter.format(total)
      );

      setText(
          "#dashboard-queue-info",
          total > bookings.length
              ? `Showing ${bookings.length} of ${total} orders requiring attention. Open Manage Orders to review the remaining orders.`
              : ""
      );


      /* Table Header */

      const columns = [
          "Customer Name",
          "Booking Code",
          "Total Unit",
          "Total",
          "Delivery Schedule",
          "Required Action",
          ""
      ];

      const headerRow =
          document.createElement("tr");

      for (const label of columns) {

          const th =
              document.createElement("th");

          th.className =
              "border-b border-slate-300 px-2 py-3 " +
              "text-left text-sm";

          th.textContent = label;

          headerRow.appendChild(th);
      }

      head.appendChild(headerRow);


      /* Queue Rows */

      for (const booking of bookings) {

          const tr =
              document.createElement("tr");

          tr.className =
              "transition-colors hover:bg-slate-50";

          tr.appendChild(
              td(booking.full_name)
          );

          tr.appendChild(
              td(booking.booking_code)
          );

          tr.appendChild(
              td(booking.items_count)
          );

          tr.appendChild(
              td(rupiah(booking.total_cost))
          );

          tr.appendChild(
              td(
                  booking.scheduled_at
                      ? dateText(booking.scheduled_at)
                      : "Rent Now — ASAP"
              )
          );

          tr.appendChild(
              createActionCell(booking)
          );


          /* Open Existing Order Detail Modal */

          const action = td("");

          const button =
              document.createElement("button");

          button.type = "button";

          button.className =
              "btn btn-indigo px-3 py-1 text-sm";

          button.textContent = "Detail";

          button.addEventListener(
              "click",
              async () => {
                  try {

                      await orderDetail.open(
                          booking.booking_id
                      );

                  } catch (error) {

                      await Popup.error(
                          error.message,
                          "Failed to Open Booking"
                      );
                  }
              }
          );

          action.appendChild(button);

          tr.appendChild(action);

          body.appendChild(tr);
      }


      /* Empty State */

      if (empty) {

          empty.textContent =
              "No orders require attention right now.";

          empty.hidden =
              bookings.length > 0;
      }
  }

  async function fetchDashboardData() {

      const result = await getJSON(
          "dashboard.php"
      );

      const data = result.data;

      if (
          !data ||
          !Array.isArray(data.action_queue)
      ) {
          throw new Error(
              "Invalid dashboard response."
          );
      }


      /* Render Dashboard */

      renderSummary(data);

      renderQueue(
          data.action_queue,
          Number(
              data.action_queue_total ??
              data.action_queue.length
          )
      );


      /* Open Booking Detail From Manage Orders */

      const url = new URL(
          window.location.href
      );

      const requestBookingId =
          url.searchParams.get("booking_id");

      if (
          requestBookingId &&
          /^[1-9]\d*$/.test(requestBookingId)
      ) {

          url.searchParams.delete("booking_id");

          history.replaceState(
              null,
              "",
              url
          );

          try {

              await orderDetail.open(
                  requestBookingId
              );

          } catch (error) {

              console.error(
                  "Failed to open booking:",
                  error
              );

              await Popup.error(
                  error.message,
                  "Failed to Open Booking"
              );
          }
      }
  }

  const refreshButton = el("refresh-dashboard");
  const refreshStatus = el("dashboard-refresh-status");

  let activeRefresh = null;
  let refreshAgain = false;

  function setRefreshStatus(message) {
    if (refreshStatus) {
      refreshStatus.textContent = message;
    }
  }


  function loadDashboard() {

      if (activeRefresh) {

          refreshAgain = true;

          return activeRefresh;
      }

      activeRefresh = (async () => {

          if (refreshButton) {
              refreshButton.disabled = true;
          }

          try {

              do {

                  refreshAgain = false;

                  setRefreshStatus(
                      "Memperbarui..."
                  );

                  await fetchDashboardData();

              } while (refreshAgain);


              setRefreshStatus(
                  "Diperbarui " +
                  new Date().toLocaleTimeString(
                      "id-ID",
                      {
                          timeZone: "Asia/Jakarta",
                          hour: "2-digit",
                          minute: "2-digit"
                      }
                  )
              );

          } catch (error) {

              console.error(
                  "Dashboard load failed:",
                  error
              );

              setRefreshStatus(
                  "Gagal memperbarui data"
              );

              const empty =
                  el("queue-empty");

              const body =
                  el("queue-body");

              // Keep previously loaded data visible.
              // Only show the empty error state
              // when no rows are available.

              if (
                  empty &&
                  !body?.children.length
              ) {
                  empty.hidden = false;

                  empty.textContent =
                      "Unable to load dashboard data. " +
                      "Please try refreshing.";
              }

          } finally {

              if (refreshButton) {
                  refreshButton.disabled = false;
              }

              activeRefresh = null;
          }

      })();

      return activeRefresh;
  }

  // Refresh manual tanpa reload halaman.
  refreshButton?.addEventListener("click", () => {
    if (!modal?.hasAttribute("data-open")) {
      void loadDashboard();
    }
  });

  // Refresh otomatis setiap 60 detik.
  setInterval(() => {
    if (
      !document.hidden &&
      !modal?.hasAttribute("data-open")
    ) {
      void loadDashboard();
    }
  }, 60000);

  // Saat kembali ke tab Dashboard.
  document.addEventListener("visibilitychange", () => {
    if (
      !document.hidden &&
      !modal?.hasAttribute("data-open")
    ) {
      void loadDashboard();
    }
  });

  // Menu akun admin.
  const adminButton = el("adminBtn");

  adminButton?.addEventListener("click", () => {
    const wrapper = adminButton.parentElement;
    const open = wrapper.hasAttribute("data-open");

    wrapper.toggleAttribute("data-open", !open);
    adminButton.setAttribute("aria-expanded", String(!open));
  });

  // Logout dari PHP Session.
  el("adminLogout")?.addEventListener("click", async () => {
    try {
      const response = await fetch("/api/admin/logout.php", {
        method: "POST",
        credentials: "same-origin",
        cache: "no-store"
      });

      if (!response.ok) {
        throw new Error("Logout gagal.");
      }

      location.replace("/admin/login.php");
    } catch (error) {
      await Popup.error(error.message, "Logout Failed");
    }
  });
  orderDetail.setOnChanged(loadDashboard);

  loadDashboard();
})();
