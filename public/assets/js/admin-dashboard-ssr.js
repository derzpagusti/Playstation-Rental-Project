/**
 * NovaPS - Admin Dashboard (admin-dashboard-ssr.js)
 *
 * Halaman dashboard admin dengan data real-time dari PostgreSQL via API.
 * Fitur: metrik order/operasional/keuangan, chart pendapatan (Chart.js),
 * antrian aksi (action queue) dengan link ke detail order, auto-refresh 60 detik,
 * visibility change sync, bfcache handling, admin menu dropdown, logout.
 *
 * @module admin/dashboard
 * @version 1.0.0
 * @requires Chart.js (window.Chart) - loaded via CDN di HTML
 * @requires NovaPS namespace: Popup (popup.js), NovaOrderDetail (admin-order-detail.js)
 * @requires PHP Session admin (server-side auth)
 *
 * ============================================================
 * DEPENDENSI EKSTERNAL
 * ============================================================
 * - Chart.js: https://cdn.jsdelivr.net/npm/chart.js@4.4.1/ (via HTML)
 * - NovaPS.Popup: untuk notifikasi error
 * - NovaPS.NovaOrderDetail: untuk modal detail order
 *
 * ============================================================
 * DOM ELEMENTS (wajib ada di HTML)
 * ============================================================
 * Metrik:
 * - [data-order-metric]: elemen metrik order (total, pending, dll)
 * - [data-operation-metric]: elemen metrik operasional (rented, returned, dll)
 * - [data-financial-metric]: elemen metrik keuangan (revenue, refund, dll)
 * - #dashboard-financial-period: label periode keuangan
 * - #dashboard-delayed-alert: alert pengiriman tertunda
 *
 * Chart:
 * - #dashboard-revenue-chart: canvas Chart.js
 * - #dashboard-chart-container: container chart
 * - #dashboard-chart-error: pesan error chart
 *
 * Queue:
 * - #queue-head: thead tabel antrian
 * - #queue-body: tbody tabel antrian
 * - #queue-empty: empty state
 * - #dashboard-queue-count: jumlah total antrian
 * - #dashboard-queue-info: info tambahan
 *
 * Controls:
 * - #refresh-dashboard: button refresh manual
 * - #dashboard-refresh-status: status refresh
 * - #adminBtn: dropdown menu admin
 * - #adminLogout: button logout
 *
 * Modal:
 * - #orderModal: modal detail order (dikelola NovaOrderDetail)
 *
 * ============================================================
 * STATE MANAGEMENT
 * ============================================================
 * - revenueChart: Chart.js instance (null jika belum init/error)
 * - activeRefresh: Promise|null (request refresh yang sedang berjalan)
 * - refreshAgain: boolean (flag untuk re-run refresh setelah selesai)
 *
 * ============================================================
 * API ENDPOINTS
 * ============================================================
 * Base: /api/admin/
 * - GET dashboard.php: data dashboard (metrik, chart, action_queue)
 * - POST logout.php: logout admin (hapus PHP Session)
 *
 * Semua request: credentials: "same-origin" (PHPSESSID cookie)
 * Cache: no-store (data real-time)
 *
 * ============================================================
 * DATA STRUCTURE (dari /api/admin/dashboard.php)
 * ============================================================
 * {
 *   success: true,
 *   data: {
 *     orders: {           // metrik order
 *       total: number,
 *       pending: number,
 *       confirmed: number,
 *       completed: number,
 *       cancelled: number,
 *       delayed_delivery: number
 *     },
 *     operations: {       // metrik operasional rental
 *       rented: number,
 *       returned: number,
 *       overdue: number,
 *       active_extensions: number
 *     },
 *     financial: {        // metrik keuangan bulanan
 *       gross_receipts: number,
 *       refunds: number,
 *       net_receipts: number,
 *       units_rented: number,
 *       period: { label: string },
 *       chart: {          // data Chart.js
 *         labels: string[],
 *         gross_receipts: number[],
 *         refunds: number[],
 *         net_receipts: number[]
 *       }
 *     },
 *     action_queue: Array<Booking>,  // order perlu aksi admin
 *     action_queue_total: number     // total (bisa > length jika pagination)
 *   }
 * }
 *
 * Booking (action_queue item):
 * {
 *   booking_id: number,
 *   booking_code: string,
 *   full_name: string,
 *   items_count: number,
 *   total_cost: number,
 *   scheduled_at: string|null (ISO),
 *   action_type: string,  // verify_payment, confirm_cash, ship_order,
 *                         // confirm_delivery, review_refund, process_refund
 *   is_delayed: boolean
 * }
 *
 * ============================================================
 * FUNGSI UTAMA
 * ============================================================
 * - getJSON(path): fetch ke /api/admin/{path} dengan error handling auth
 * - setText(selector, value): safe set textContent
 * - renderMetrics(attribute, values, formatter): render metrik ke DOM
 * - renderSummary(data): render semua metrik + chart + delayed alert
 * - renderFinancialChart(data): init/update Chart.js line chart
 * - td(value): buat <td> dengan styling konsisten
 * - dateText(date): format tanggal ke locale id-ID (Asia/Jakarta)
 * - actionLabel(type): label human-readable untuk action_type
 * - actionColor(type): Tailwind classes untuk badge action_type
 * - createActionCell(booking): buat cell aksi dengan badge + warning delayed
 * - renderQueue(bookings, total): render tabel antrian aksi
 * - fetchDashboardData(): fetch & render dashboard
 * - loadDashboard(): wrapper dengan deduping & status UI
 * - Event listeners: refresh button, auto-refresh 60s, visibilitychange,
 *   admin dropdown, logout
 *
 * ============================================================
 * CHART.JS KONFIGURASI
 * ============================================================
 * - Type: line chart
 * - 3 dataset: Gross Receipts (indigo, fill), Refunds (merah, no fill),
 *   Net Receipts (hijau, dashed, no fill)
 * - Responsive, maintainAspectRatio: false, animation: false
 * - Legend: bottom, pointStyle
 * - Tooltip: callback format rupiah
 * - X axis: grid off, maxTicksLimit 10, no rotation
 * - Y axis: beginAtZero true, callback rupiah, grid subtle
 * - Update mode: "none" (instant, no animation) saat refresh
 *
 * ============================================================
 * AUTO-REFRESH & VISIBILITY HANDLING
 * ============================================================
 * - setInterval 60000ms: refresh jika tab visible & modal detail tidak buka
 * - visibilitychange event: refresh saat tab jadi visible
 * - pageshow (bfcache): tidak reload manual (data akan refresh via interval)
 * - Deduping: loadDashboard() return Promise, jika sudah ada activeRefresh
 *   set refreshAgain=true, loop do-while di dalam Promise handle
 *
 * ============================================================
 * KEAMANAN
 * ============================================================
 * - PHP Session = source of truth (server-side admin auth)
 * - Semua API: credentials: "same-origin" (PHPSESSID cookie)
 * - Server-side validasi: hanya admin yang bisa akses
 * - 401/403 response -> redirect ke /admin/login.php
 * - Rate limiting di server
 */

(() => {
  "use strict";

  // ============================================================
  // KONSTANTA & HELPER
  // ============================================================

  // Base URL API admin
  const API = "/api/admin";

  /**
   * Format angka ke Rupiah Indonesia
   * @param {number|string} value
   * @returns {string} "Rp 10.000"
   */
  const rupiah = value =>
    new Intl.NumberFormat("id-ID", {
      style: "currency",
      currency: "IDR",
      maximumFractionDigits: 0
    }).format(Number(value) || 0);

  /**
   * Shortcut getElementById
   * @param {string} id
   * @returns {HTMLElement|null}
   */
  const el = id => document.getElementById(id);

  // Chart.js instance (global di IIFE)
  let revenueChart = null;

  // Formatter angka biasa (tanpa simbol mata uang)
  const numberFormatter = new Intl.NumberFormat("id-ID");

  // ============================================================
  // API HELPER
  // ============================================================

  /**
   * Fetch JSON dari API admin dengan handling auth & error
   * @param {string} path - Path relatif (contoh: "dashboard.php")
   * @returns {Promise<Object>} Result object {success, data, message}
   * @throws {Error} Jika 401/403 (redirect login) atau response tidak ok
   */
  async function getJSON(path) {
    const response = await fetch(`${API}/${path}`, {
      credentials: "same-origin", // Kirim PHPSESSID cookie
      cache: "no-store"           // Data real-time, jangan cache
    });

    // 401 Unauthorized / 403 Forbidden -> session expired atau bukan admin
    if (response.status === 401 || response.status === 403) {
      location.replace("/admin/login.php");
      throw new Error("Sesi admin tidak valid.");
    }

    const result = await response.json();

    // Validasi response sukses
    if (!response.ok || result.success !== true) {
      throw new Error(result.message || "Gagal mengambil data.");
    }

    return result;
  }

  // ============================================================
  // DOM HELPERS
  // ============================================================

  /**
   * Safe set textContent pada element
   * @param {string} selector - CSS selector
   * @param {string|number} value - Nilai teks
   */
  function setText(selector, value) {
    const target = document.querySelector(selector);
    if (target) target.textContent = String(value);
  }

  /**
   * Render metrik ke elemen dengan attribute tertentu
   * @param {string} attribute - Nama attribute (contoh: "data-order-metric")
   * @param {Object} values - Object key-value metrik
   * @param {Function} formatter - Fungsi format (value, key) -> string
   */
  function renderMetrics(attribute, values, formatter) {
    document
      .querySelectorAll(`[${attribute}]`)
      .forEach(element => {
        const key = element.getAttribute(attribute);
        const value = values[key];

        // Handle null/undefined/NaN
        element.textContent =
          value === null ||
          value === undefined ||
          !Number.isFinite(Number(value))
            ? "—"
            : formatter(Number(value), key);
      });
  }

  // ============================================================
  // RENDER DASHBOARD SUMMARY
  // ============================================================

  /**
   * Render ringkasan dashboard: metrik order, operasional, keuangan, chart, alert
   * @param {Object} data - Data dari API dashboard
   */
  function renderSummary(data) {
    const orders = data.orders || {};
    const operations = data.operations || {};
    const financial = data.financial || {};

    /* Order Management Metrics */
    renderMetrics(
      "data-order-metric",
      orders,
      value => numberFormatter.format(value)
    );

    /* Rental Operations Metrics */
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
        // units_rented pakai number formatter biasa
        if (key === "units_rented") {
          return numberFormatter.format(value);
        }
        // Yang lain pakai rupiah
        return rupiah(value);
      }
    );

    /* Financial Period Label */
    setText(
      "#dashboard-financial-period",
      financial.period?.label || "Current month"
    );

    /* Delayed Delivery Alert */
    const delayedAlert = el("dashboard-delayed-alert");
    if (delayedAlert) {
      delayedAlert.hidden = Number(orders.delayed_delivery || 0) === 0;
    }

    /* Financial Chart */
    renderFinancialChart(financial.chart);
  }

  // ============================================================
  // CHART.JS RENDERING
  // ============================================================

  /**
   * Inisialisasi atau update Chart.js line chart pendapatan
   * @param {Object|null} data - Data chart dari API
   */
  function renderFinancialChart(data) {
    const canvas = el("dashboard-revenue-chart");
    const container = el("dashboard-chart-container");
    const errorMessage = el("dashboard-chart-error");

    if (!canvas) return;

    // Validasi data chart lengkap
    const validData =
      data &&
      Array.isArray(data.labels) &&
      Array.isArray(data.gross_receipts) &&
      Array.isArray(data.refunds) &&
      Array.isArray(data.net_receipts) &&
      data.gross_receipts.length === data.labels.length &&
      data.refunds.length === data.labels.length &&
      data.net_receipts.length === data.labels.length;

    // Jika Chart.js tidak load atau data tidak valid
    if (typeof window.Chart !== "function" || !validData) {
      revenueChart?.destroy();
      revenueChart = null;

      if (errorMessage) errorMessage.hidden = false;
      if (container) container.hidden = true;
      return;
    }

    try {
      if (errorMessage) errorMessage.hidden = true;
      if (container) container.hidden = false;

      // Dataset konfigurasi
      const datasets = [
        {
          label: "Gross Receipts",
          data: data.gross_receipts,
          borderColor: "#4f46e5",           // Indigo
          backgroundColor: "rgba(79, 70, 229, 0.08)",
          borderWidth: 2.5,
          pointRadius: 2,
          pointHoverRadius: 5,
          tension: 0.25,
          fill: true
        },
        {
          label: "Refunds",
          data: data.refunds,
          borderColor: "#dc2626",           // Red
          borderWidth: 2,
          pointRadius: 2,
          pointHoverRadius: 5,
          tension: 0.25,
          fill: false
        },
        {
          label: " Net Receipts",
          data: data.net_receipts,
          borderColor: "#059669",           // Emerald
          borderWidth: 2,
          borderDash: [5, 4],               // Dashed
          pointRadius: 2,
          pointHoverRadius: 5,
          tension: 0.25,
          fill: false
        }
      ];

      // Reuse existing chart instance saat refresh (update data only)
      if (revenueChart) {
        revenueChart.data.labels = data.labels;
        revenueChart.data.datasets = datasets;
        revenueChart.update("none"); // Instant update, no animation
        return;
      }

      // Buat chart baru
      revenueChart = new window.Chart(canvas, {
        type: "line",
        data: { labels: data.labels, datasets },
        options: {
          responsive: true,
          maintainAspectRatio: false,
          animation: false,
          interaction: { mode: "index", intersect: false },
          plugins: {
            legend: {
              position: "bottom",
              labels: { usePointStyle: true, boxWidth: 8, padding: 16 }
            },
            tooltip: {
              callbacks: {
                label(context) {
                  return (
                    context.dataset.label + ": " + rupiah(context.parsed.y)
                  );
                }
              }
            }
          },
          scales: {
            x: {
              grid: { display: false },
              ticks: { maxTicksLimit: 10, maxRotation: 0 }
            },
            y: {
              beginAtZero: true,
              ticks: { callback(value) => rupiah(value) },
              grid: { color: "rgba(148, 163, 184, 0.18)" }
            }
          }
        }
      });

    } catch (error) {
      console.error("Dashboard chart failed:", error);
      revenueChart?.destroy();
      revenueChart = null;
      if (errorMessage) errorMessage.hidden = false;
      if (container) container.hidden = true;
    }
  }

  // ============================================================
  // QUEUE TABLE HELPERS
  // ============================================================

  /**
   * Buat <td> dengan styling standar
   * @param {any} value
   * @returns {HTMLTableCellElement}
   */
  function td(value) {
    const cell = document.createElement("td");
    cell.className = "border-b border-slate-300 px-2 py-3 align-middle";
    cell.textContent = String(value ?? "—");
    return cell;
  }

  /**
   * Format tanggal ke locale Indonesia (Asia/Jakarta)
   * @param {string} date - ISO date string
   * @returns {string} Formatted date atau "—"
   */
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

  /**
   * Label human-readable untuk action_type
   * @param {string} type
   * @returns {string}
   */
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

  /**
   * Tailwind classes untuk badge action_type
   * @param {string} type
   * @returns {string} CSS classes
   */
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

  /**
   * Buat cell aksi dengan badge + warning delayed
   * @param {Object} booking
   * @returns {HTMLTableCellElement}
   */
  function createActionCell(booking) {
    const cell = td("");
    const label = document.createElement("span");
    label.className =
      "inline-flex rounded-md px-2.5 py-1 " +
      "text-xs font-semibold " +
      actionColor(booking.action_type);
    label.textContent = actionLabel(booking.action_type);
    cell.appendChild(label);

    // Warning delayed delivery
    if (booking.is_delayed === true) {
      const warning = document.createElement("p");
      warning.className = "mt-1 text-xs font-semibold text-red-600";
      warning.textContent = "Delayed Delivery";
      cell.appendChild(warning);
    }
    return cell;
  }

  // ============================================================
  // RENDER ACTION QUEUE
  // ============================================================

  // Referensi ke NovaOrderDetail (didefinisikan di admin-order-detail.js)
  const orderDetail = window.NovaOrderDetail;
  const modal = el("orderModal");

  /**
   * Render tabel antrian aksi admin
   * @param {Array<Object>} bookings - Array booking perlu aksi
   * @param {number} total - Total antrian (bisa > bookings.length)
   */
  function renderQueue(bookings, total = bookings.length) {
    const head = el("queue-head");
    const body = el("queue-body");
    const empty = el("queue-empty");
    if (!head || !body) return;

    head.replaceChildren();
    body.replaceChildren();

    /* Queue Summary */
    setText("#dashboard-queue-count", numberFormatter.format(total));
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
    const headerRow = document.createElement("tr");
    for (const label of columns) {
      const th = document.createElement("th");
      th.className = "border-b border-slate-300 px-2 py-3 text-left text-sm";
      th.textContent = label;
      headerRow.appendChild(th);
    }
    head.appendChild(headerRow);

    /* Queue Rows */
    for (const booking of bookings) {
      const tr = document.createElement("tr");
      tr.className = "transition-colors hover:bg-slate-50";

      tr.appendChild(td(booking.full_name));
      tr.appendChild(td(booking.booking_code));
      tr.appendChild(td(booking.items_count));
      tr.appendChild(td(rupiah(booking.total_cost)));
      tr.appendChild(
        td(
          booking.scheduled_at
            ? dateText(booking.scheduled_at)
            : "Rent Now — ASAP"
        )
      );
      tr.appendChild(createActionCell(booking));

      /* Open Existing Order Detail Modal */
      const action = td("");
      const button = document.createElement("button");
      button.type = "button";
      button.className = "btn btn-indigo px-3 py-1 text-sm";
      button.textContent = "Detail";
      button.addEventListener("click", async () => {
        try {
          await orderDetail.open(booking.booking_id);
        } catch (error) {
          await Popup.error(error.message, "Failed to Open Booking");
        }
      });
      action.appendChild(button);
      tr.appendChild(action);
      body.appendChild(tr);
    }

    /* Empty State */
    if (empty) {
      empty.textContent = "No orders require attention right now.";
      empty.hidden = bookings.length > 0;
    }
  }

  // ============================================================
  // FETCH & LOAD DASHBOARD
  // ============================================================

  /**
   * Fetch data dashboard dari API & render
   * @throws {Error} Jika response invalid
   */
  async function fetchDashboardData() {
    const result = await getJSON("dashboard.php");
    const data = result.data;

    if (!data || !Array.isArray(data.action_queue)) {
      throw new Error("Invalid dashboard response.");
    }

    /* Render Dashboard */
    renderSummary(data);
    renderQueue(
      data.action_queue,
      Number(data.action_queue_total ?? data.action_queue.length)
    );

    /* Open Booking Detail From Manage Orders (deep link) */
    const url = new URL(window.location.href);
    const requestBookingId = url.searchParams.get("booking_id");

    if (requestBookingId && /^[1-9]\d*$/.test(requestBookingId)) {
      url.searchParams.delete("booking_id");
      history.replaceState(null, "", url);

      try {
        await orderDetail.open(requestBookingId);
      } catch (error) {
        console.error("Failed to open booking:", error);
        await Popup.error(error.message, "Failed to Open Booking");
      }
    }
  }

  // ============================================================
  // REFRESH HANDLING (Manual, Auto, Visibility)
  // ============================================================

  const refreshButton = el("refresh-dashboard");
  const refreshStatus = el("dashboard-refresh-status");

  let activeRefresh = null;   // Promise refresh yang sedang jalan
  let refreshAgain = false;   // Flag untuk re-run setelah selesai

  function setRefreshStatus(message) {
    if (refreshStatus) refreshStatus.textContent = message;
  }

  /**
   * Load dashboard dengan deduping (hindari request ganda)
   * @returns {Promise} Promise refresh
   */
  function loadDashboard() {
    // Jika sudah ada refresh aktif, set flag & return promise existing
    if (activeRefresh) {
      refreshAgain = true;
      return activeRefresh;
    }

    activeRefresh = (async () => {
      if (refreshButton) refreshButton.disabled = true;

      try {
        do {
          refreshAgain = false;
          setRefreshStatus("Memperbarui...");
          await fetchDashboardData();
        } while (refreshAgain); // Loop jika ada request baru saat loading

        setRefreshStatus(
          "Diperbarui " +
          new Date().toLocaleTimeString("id-ID", {
            timeZone: "Asia/Jakarta",
            hour: "2-digit",
            minute: "2-digit"
          })
        );
      } catch (error) {
        console.error("Dashboard load failed:", error);
        setRefreshStatus("Gagal memperbarui data");

        // Tampilkan error state hanya jika tidak ada data sebelumnya
        const empty = el("queue-empty");
        const body = el("queue-body");
        if (empty && !body?.children.length) {
          empty.hidden = false;
          empty.textContent =
            "Unable to load dashboard data. " +
            "Please try refreshing.";
        }
      } finally {
        if (refreshButton) refreshButton.disabled = false;
        activeRefresh = null;
      }
    })();

    return activeRefresh;
  }

  // Refresh manual: button click (hanya jika modal detail tidak buka)
  refreshButton?.addEventListener("click", () => {
    if (!modal?.hasAttribute("data-open")) {
      void loadDashboard();
    }
  });

  // Auto-refresh setiap 60 detik (hanya jika tab visible & modal tidak buka)
  setInterval(() => {
    if (!document.hidden && !modal?.hasAttribute("data-open")) {
      void loadDashboard();
    }
  }, 60000);

  // Refresh saat tab jadi visible kembali (visibilitychange)
  document.addEventListener("visibilitychange", () => {
    if (!document.hidden && !modal?.hasAttribute("data-open")) {
      void loadDashboard();
    }
  });

  // ============================================================
  // ADMIN MENU DROPDOWN & LOGOUT
  // ============================================================

  // Toggle dropdown menu admin
  const adminButton = el("adminBtn");
  adminButton?.addEventListener("click", () => {
    const wrapper = adminButton.parentElement;
    const open = wrapper.hasAttribute("data-open");
    wrapper.toggleAttribute("data-open", !open);
    adminButton.setAttribute("aria-expanded", String(!open));
  });

  // Logout: hapus PHP Session via API
  el("adminLogout")?.addEventListener("click", async () => {
    try {
      const response = await fetch("/api/admin/logout.php", {
        method: "POST",
        credentials: "same-origin",
        cache: "no-store"
      });
      if (!response.ok) throw new Error("Logout gagal.");
      location.replace("/admin/login.php");
    } catch (error) {
      await Popup.error(error.message, "Logout Failed");
    }
  });

  // ============================================================
  // INTEGRASI NOVAORDERDETAIL
  // ============================================================

  // Callback saat order detail berubah (status update, dll) -> refresh dashboard
  orderDetail.setOnChanged(loadDashboard);

  // Initial load
  loadDashboard();
})();