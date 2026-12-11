/**
 * NovaPS - Admin Orders Management (admin-orders-ssr.js)
 *
 * Halaman admin untuk mengelola daftar order dengan pagination, search, filter,
 * dan integrasi modal detail order (NovaOrderDetail).
 * Fitur: tabel order responsive, filter status, pencarian real-time,
 * badge status berwarna, refresh manual & visibility-based.
 *
 * @module admin/orders
 * @version 1.0.0
 * @requires NovaPS namespace: Session (session.js), Popup (popup.js)
 * @requires NovaOrderDetail (admin-order-detail.js) untuk modal detail
 * @requires PHP Session admin (server-side auth)
 *
 * ============================================================
 * STRUKTUR HTML (WAJIB ADA)
 * ============================================================
 * - #orders-table-body: <tbody> untuk render daftar order
 * - #orders-message: container pesan status loading/error/count
 * - #orders-pagination: container pagination (Previous/Next & halaman)
 * - #order-search: input pencarian (booking code, customer name, email)
 * - #order-status-filter: select filter status (pending, verified, dll)
 * - #refresh-orders: button refresh manual
 * - #review-extensions: button trigger modal extension (dari admin-extensions.js)
 * - .admin-order-row: class untuk baris order (event delegation)
 * - [data-order-id]: attribute pada baris untuk identifikasi order
 *
 * ============================================================
 * STATE MANAGEMENT
 * ============================================================
 * - currentPage: number - halaman aktif (1-based)
 * - totalPages: number - total halaman dari server
 * - loading: boolean - lock saat fetch data
 * - csrf: string - token dari meta[name="admin-csrf"]
 *
 * ============================================================
 * API ENDPOINTS
 * ============================================================
 * Base: /api/admin/orders/
 * - GET list.php: daftar order dengan pagination & filter
 *   Query params: page, search, status
 *   Response: {orders: OrderSummary[], pagination: {page, total_pages, total_items}}
 * - GET detail.php?order_id={id}: detail lengkap (dipakai NovaOrderDetail)
 *
 * OrderSummary object:
 * {
 *   order_id: number,
 *   booking_code: string,
 *   customer_name: string,
 *   customer_email: string,
 *   device_name: string,
 *   duration_days: number,
 *   total_cost: number,
 *   payment_method: string,
 *   payment_status: string,
 *   order_status: string,
 *   created_at: string (ISO),
 *   has_payment_proof: boolean,
 *   has_extension_request: boolean
 * }
 *
 * Semua request: credentials: "same-origin" (PHPSESSID cookie)
 * Cache: no-store
 *
 * ============================================================
 * FLOW KERJA
 * ============================================================
 * 1. Load halaman -> loadOrders(page=1)
 * 2. Render tabel order dengan badge status berwarna
 * 3. Admin gunakan search/filter -> debounced loadOrders(page=1)
 * 4. Admin klik pagination -> loadOrders(page)
 * 5. Admin klik baris order -> NovaOrderDetail.openModal(orderId)
 * 6. Setelah aksi di modal (verify, shipping, dll) -> event novaps:order-updated -> loadOrders(currentPage)
 * 7. Visibility change: loadOrders(currentPage) saat tab jadi visible
 *
 * ============================================================
 * SEARCH & FILTER DEBOUNCING
 * ============================================================
 * - Input search: debounce 300ms
 * - Select filter: immediate (on change)
 * - Keduanya reset ke page 1
 *
 * ============================================================
 * STATUS BADGE MAPPING
 * ============================================================
 * - pending: "Menunggu" (yellow)
 * - verified: "Diverifikasi" (green)
 * - shipping: "Dikirim" (blue)
 * - delivered: "Selesai" (gray)
 * - cancelled: "Dibatalkan" (red)
 * - rejected: "Ditolak" (red)
 * - refunded: "Direfund" (purple)
 *
 * ============================================================
 * KEAMANAN
 * ============================================================
 * - PHP Session = source of truth (server-side admin auth)
 * - Semua API: credentials: "same-origin" (PHPSESSID cookie)
 * - Server-side validasi: hanya admin yang bisa akses
 * - 401/403 response -> redirect ke /admin/login.php
 * - CSRF protection tidak diperlukan untuk GET list/detail
 * - Rate limiting di server
 *
 * ============================================================
 * ACCESSIBILITY & UX
 * ============================================================
 * - Tabel: semantic HTML, scope="col" pada header
 * - Search input: label terhubung, placeholder deskriptif
 * - Pagination: aria-label, disabled state visual
 * - Loading state: "Memuat order..." di message area
 * - Empty state: "Tidak ada order ditemukan"
 * - Row click: cursor pointer, focus visible
 * - Badge status: color + text (tidak hanya warna)
 */

(() => {
    "use strict";

    // ============================================================
    // HELPER & DOM ELEMENTS
    // ============================================================
    const $ = id => document.getElementById(id);

    const tableBody = $("orders-table-body");
    const message = $("orders-message");
    const pagination = $("orders-pagination");
    const searchInput = $("order-search");
    const statusFilter = $("order-status-filter");
    const refreshButton = $("refresh-orders");

    // Guard: elemen wajib ada
    if (!tableBody || !message || !pagination || !searchInput || !statusFilter) return;

    // CSRF Token dari meta tag (untuk aksi yang butuh POST via NovaOrderDetail)
    const csrf = document.querySelector('meta[name="admin-csrf"]')?.content || "";

    // State
    let currentPage = 1;
    let totalPages = 1;
    let loading = false;

    // Debounce timer untuk search
    let searchDebounce = null;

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
    // HELPER: FORMAT TANGGAL WIB
    // ============================================================
    /**
     * Format ISO string ke locale Indonesia WIB (ringkas)
     * @param {string} isoString
     * @returns {string} "1 Jan 2024 14:30"
     */
    function formatWIBShort(isoString) {
        if (!isoString) return "—";
        return new Date(isoString).toLocaleString("id-ID", {
            timeZone: "Asia/Jakarta",
            day: "numeric",
            month: "short",
            year: "numeric",
            hour: "2-digit",
            minute: "2-digit",
            hourCycle: "h23"
        });
    }

    // ============================================================
    // HELPER: STATUS BADGE
    // ============================================================
    /**
     * Mapping status order ke label & class CSS
     * @param {string} status
     * @returns {{label: string, class: string}}
     */
    function getStatusBadge(status) {
        const map = {
            pending: { label: "Menunggu", class: "badge-warning" },
            verified: { label: "Diverifikasi", class: "badge-success" },
            shipping: { label: "Dikirim", class: "badge-info" },
            delivered: { label: "Selesai", class: "badge-secondary" },
            cancelled: { label: "Dibatalkan", class: "badge-danger" },
            rejected: { label: "Ditolak", class: "badge-danger" },
            refunded: { label: "Direfund", class: "badge-purple" }
        };
        return map[status] || { label: status, class: "badge-secondary" };
    }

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
            throw new Error(data.message || "Gagal memuat data.");
        }

        return data.data;
    }

    // ============================================================
    // LOAD ORDERS DATA
    // ============================================================
    /**
     * Fetch daftar order dari API & render ke tabel
     * @param {number} page - Halaman yang diminta (default 1)
     */
    async function loadOrders(page = 1) {
        // Prevent concurrent loads
        if (loading) return;

        loading = true;
        refreshButton.disabled = true;
        tableBody.replaceChildren();
        message.textContent = "Memuat order...";

        // Build query params
        const params = new URLSearchParams({
            page: String(page),
            search: searchInput.value.trim(),
            status: statusFilter.value
        });

        try {
            const response = await fetch(
                `/api/admin/orders/list.php?${params.toString()}`,
                {
                    credentials: "same-origin",
                    cache: "no-store"
                }
            );

            const result = await readJSON(response);

            const { orders, pagination: pag } = result;
            currentPage = pag.page;
            totalPages = pag.total_pages;

            // Render tabel
            for (const order of orders) {
                const row = document.createElement("tr");
                row.className = "admin-order-row";
                row.dataset.orderId = order.order_id;
                row.style.cursor = "pointer";

                // Booking Code
                const cellCode = document.createElement("td");
                cellCode.textContent = order.booking_code;
                cellCode.style.fontFamily = "monospace";
                row.appendChild(cellCode);

                // Customer
                const cellCustomer = document.createElement("td");
                cellCustomer.innerHTML = `<strong>${order.customer_name}</strong><br><small class="text-muted">${order.customer_email}</small>`;
                row.appendChild(cellCustomer);

                // Device & Duration
                const cellDevice = document.createElement("td");
                cellDevice.innerHTML = `${order.device_name}<br><small class="text-muted">${order.duration_days} hari</small>`;
                row.appendChild(cellDevice);

                // Total Cost
                const cellTotal = document.createElement("td");
                cellTotal.textContent = money(order.total_cost);
                row.appendChild(cellTotal);

                // Payment Method & Status
                const cellPayment = document.createElement("td");
                cellPayment.innerHTML = `${order.payment_method}<br><small class="text-muted">${order.payment_status}</small>`;
                row.appendChild(cellPayment);

                // Order Status Badge
                const cellStatus = document.createElement("td");
                const badge = getStatusBadge(order.order_status);
                const span = document.createElement("span");
                span.className = `badge ${badge.class}`;
                span.textContent = badge.label;
                cellStatus.appendChild(span);

                // Extension indicator
                if (order.has_extension_request) {
                    const extBadge = document.createElement("span");
                    extBadge.className = "badge badge-info ms-1";
                    extBadge.textContent = "Ext";
                    extBadge.title = "Ada permintaan perpanjangan";
                    cellStatus.appendChild(extBadge);
                }
                row.appendChild(cellStatus);

                // Created Date
                const cellDate = document.createElement("td");
                cellDate.textContent = formatWIBShort(order.created_at);
                cellDate.style.whiteSpace = "nowrap";
                row.appendChild(cellDate);

                // Click handler untuk buka modal detail
                row.addEventListener("click", () => {
                    if (typeof NovaOrderDetail !== "undefined") {
                        NovaOrderDetail.openModal(order.order_id);
                    }
                });

                tableBody.appendChild(row);
            }

            // Update pesan status
            message.textContent = orders.length
                ? `Menampilkan ${orders.length} dari ${pag.total_items} order (Halaman ${currentPage} dari ${totalPages})`
                : "Tidak ada order ditemukan.";

            // Render pagination
            renderPagination();

        } catch (error) {
            message.textContent = error.message;
        } finally {
            loading = false;
            refreshButton.disabled = false;
        }
    }

    // ============================================================
    // RENDER PAGINATION
    // ============================================================
    function renderPagination() {
        pagination.innerHTML = "";

        // Previous button
        const prevBtn = document.createElement("button");
        prevBtn.type = "button";
        prevBtn.className = "btn btn-sm btn-outline-secondary";
        prevBtn.textContent = "Sebelumnya";
        prevBtn.disabled = currentPage <= 1;
        prevBtn.setAttribute("aria-label", "Halaman sebelumnya");
        prevBtn.addEventListener("click", () => loadOrders(currentPage - 1));
        pagination.appendChild(prevBtn);

        // Page numbers (max 5 buttons: current ±2)
        const startPage = Math.max(1, currentPage - 2);
        const endPage = Math.min(totalPages, startPage + 4);

        for (let p = startPage; p <= endPage; p++) {
            const btn = document.createElement("button");
            btn.type = "button";
            btn.className = `btn btn-sm ${p === currentPage ? "btn-primary" : "btn-outline-secondary"}`;
            btn.textContent = String(p);
            btn.disabled = p === currentPage;
            btn.setAttribute("aria-label", `Halaman ${p}`);
            btn.setAttribute("aria-current", p === currentPage ? "page" : "false");
            btn.addEventListener("click", () => loadOrders(p));
            pagination.appendChild(btn);
        }

        // Next button
        const nextBtn = document.createElement("button");
        nextBtn.type = "button";
        nextBtn.className = "btn btn-sm btn-outline-secondary";
        nextBtn.textContent = "Selanjutnya";
        nextBtn.disabled = currentPage >= totalPages;
        nextBtn.setAttribute("aria-label", "Halaman selanjutnya");
        nextBtn.addEventListener("click", () => loadOrders(currentPage + 1));
        pagination.appendChild(nextBtn);
    }

    // ============================================================
    // EVENT LISTENERS
    // ============================================================

    // Search input dengan debounce 300ms
    searchInput.addEventListener("input", () => {
        clearTimeout(searchDebounce);
        searchDebounce = setTimeout(() => {
            loadOrders(1); // Reset ke halaman 1 saat search
        }, 300);
    });

    // Status filter change (immediate, reset ke page 1)
    statusFilter.addEventListener("change", () => {
        loadOrders(1);
    });

    // Refresh manual
    refreshButton.addEventListener("click", () => {
        loadOrders(currentPage);
    });

    // Listen untuk event update dari modal detail order
    document.addEventListener("novaps:order-updated", () => {
        loadOrders(currentPage);
    });

    // Visibility change: refresh saat tab jadi visible
    document.addEventListener("visibilitychange", () => {
        if (!document.hidden) {
            loadOrders(currentPage);
        }
    });

    // ============================================================
    // INITIAL LOAD
    // ============================================================
    loadOrders(1);
})();