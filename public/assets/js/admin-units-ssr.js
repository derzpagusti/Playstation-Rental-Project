/**
 * NovaPS - Admin Device/Unit Management (admin-units-ssr.js)
 *
 * Halaman admin untuk mengelola perangkat/inventory (PS3, PS4).
 * Fitur: tabel inventory dengan pagination, filter pencarian, kategori, status,
 * modal tambah/edit device, modal update harga kategori, modal edit status,
 * device scheduler dengan DayPilot Scheduler, auto-refresh 30 detik,
 * kategori pricing konsistensi check, responsive scheduler width.
 *
 * @module admin/units
 * @version 1.0.0
 * @requires DayPilot Scheduler library (window.DayPilot.Scheduler)
 * @requires NovaPS namespace: Popup (popup.js)
 * @requires PHP Session admin (server-side auth)
 *
 * ============================================================
 * STRUKTUR HTML (wajib ada di admin/units.php)
 * ============================================================
 * Inventory View:
 * - #units-body: <tbody> untuk tabel perangkat
 * - #units-message: pesan status loading/error/count
 * - #units-search: input pencarian (device name, serial, category)
 * - #units-status-filter: select filter status (all, Available, Rented, Maintenance)
 * - [data-category-filter]: button filter kategori (all, PS3, PS4)
 * - #units-prev, #units-next: pagination buttons
 * - #units-page-label: label halaman "1 / 5"
 * - #add-device: button buka modal tambah device
 * - #reload-units: button refresh manual
 * - #stat-total, #stat-available, #stat-rented, #stat-maintenance: statistik cards
 * - [data-price-card="PS3|PS4"]: pricing cards per kategori
 *   - [data-price-count]: jumlah unit
 *   - [data-price-value]: nilai harga
 *   - [data-price-note]: catatan pricing
 *   - [data-update-price]: button update harga kategori
 *
 * Modal Device:
 * - #unitModal: <dialog> modal
 * - #unit-form: form di modal
 * - #unitModalTitle: judul modal
 * - #unit-error: pesan error validasi
 * - #category-field, #quantity-field, #price-field, #status-field: wrapper field
 * - #f-category: select kategori (PS3/PS4)
 * - #f-quantity: input jumlah device
 * - #f-price: input harga per hari
 * - #f-status: select status (Available/Maintenance)
 * - #device-summary: ringkasan device (untuk mode status)
 * - #device-summary-name, #device-summary-code: nama & kode device
 * - #modal-price-summary: ringkasan harga di modal
 * - #inventory-code-hint: hint kode inventory
 * - #save-unit: button simpan
 * - #cancel-unit, #modal-close: button tutup
 * - #price-label: label harga (berubah sesuai mode)
 *
 * Scheduler View:
 * - [data-units-view="inventory|schedule"]: button switch view
 * - #inventory-view, #schedule-view: panel view
 * - #schedule-category: select filter kategori (all, PS3, PS4)
 * - #schedule-start: input date start schedule
 * - #schedule-days: select jumlah hari (7, 14, 31)
 * - #schedule-prev, #schedule-next: navigasi schedule
 * - #schedule-today: button jump ke hari ini
 * - #schedule-refresh: button refresh manual
 * - #schedule-range-label: label range tanggal
 * - #schedule-view-caption: caption view
 * - #schedule-today-label: label hari ini
 * - #schedule-message: pesan status schedule
 * - #device-scheduler: container DayPilot Scheduler
 * - #schedule-detail: <dialog> detail event
 * - #schedule-detail-title: judul detail
 * - #schedule-detail-content: <dl> konten detail
 * - #schedule-detail-note: catatan detail
 * - #schedule-detail-close, #schedule-detail-dismiss: button tutup detail
 *
 * Admin Account:
 * - #adminBtn: button dropdown account
 * - #adminLogout: button logout
 *
 * ============================================================
 * STATE MANAGEMENT
 * ============================================================
 * Inventory:
 * - devices: Array<Object> - daftar device dari API
 * - selectedCategory: "all" | "PS3" | "PS4" - filter kategori aktif
 * - currentPage: number - halaman pagination saat ini
 * - PAGE_SIZE: 10 - jumlah row per halaman
 * - CATEGORIES: ["PS3", "PS4"] - kategori yang didukung
 * - loading: boolean - lock saat fetch list
 * - loaded: boolean - flag data sudah load sekali
 * - submitting: boolean - lock saat submit modal
 * - previousFocus: Element - untuk restore focus setelah modal close
 *
 * Modal:
 * - modalMode: "add" | "category_price" | "status" - mode modal
 * - editingDevice: Object|null - device yang diedit (mode status)
 *
 * Scheduler:
 * - activeView: "inventory" | "schedule" - view aktif
 * - scheduler: DayPilot.Scheduler instance|null
 * - scheduleRequestId: number - request ID untuk deduping response lama
 * - scheduleLoading: boolean - lock saat fetch schedule
 *
 * ============================================================
 * API ENDPOINTS
 * ============================================================
 * Base: /api/admin/devices/
 * - GET list.php: daftar semua device
 *   Response: Array<Device>
 * - POST create.php: tambah device baru
 *   Body: {category, quantity, status, price_per_day?}
 *   Header: X-CSRF-Token
 * - POST update.php: update device (category_price atau status)
 *   Body: {action: "category_price", category, price_per_day}
 *   Body: {action: "status", device_id, status}
 *   Header: X-CSRF-Token
 * - GET schedule.php?start={date}&days={7|14|31}&category={all|PS3|PS4}: jadwal device
 *   Response: {start, end, days, resources: Array, events: Array}
 * - GET extension-proof.php?extension_id={id}: bukti pembayaran (digunakan di admin-extensions.js)
 *
 * Semua request: credentials: "same-origin" (PHPSESSID cookie)
 * Cache: no-store
 *
 * Device object:
 * {
 *   device_id: number,
 *   device_name: string,
 *   serial_number: string,
 *   category: "PS3"|"PS4",
 *   price_per_day: number,
 *   status: "Available"|"Maintenance",
 *   is_rented: boolean
 * }
 *
 * ============================================================
 * FLOW KERJA INVENTORY
 * ============================================================
 * 1. Load halaman -> load() -> fetch GET list.php
 * 2. Render: statistics cards, pricing cards, tabel dengan pagination
 * 3. Filter: search input, status filter, kategori filter buttons
 * 4. Pagination: prev/next button
 * 5. Admin klik "Add Device" -> openModal("add")
 *    - Pilih kategori, quantity, status, harga (jika kategori baru)
 *    - Validasi: quantity 1-50, harga 1-99999999, status valid
 *    - Klik "Add N Device(s)" -> POST create.php dengan CSRF
 *    - Sukses: close modal, load() ulang
 * 6. Admin klik "Update Price" pada pricing card -> openModal("category_price", category)
 *    - Input harga baru, konfirmasi window.confirm()
 *    - POST update.php action:category_price dengan CSRF
 *    - Sukses: close modal, load() ulang
 * 7. Admin klik "Edit" pada row tabel -> openModal("status", device)
 *    - Pilih status baru (Available/Maintenance)
 *    - Validasi: tidak bisa Maintenance jika device sedang rented
 *    - POST update.php action:status dengan CSRF
 *    - Sukses: close modal, load() ulang
 *
 * ============================================================
 * FLOW KERJA SCHEDULER
 * ============================================================
 * 1. Admin klik button "Schedule" -> switchUnitsView("schedule")
 * 2. loadSchedule() -> fetch GET schedule.php dengan filter
 * 3. initializeScheduler() -> DayPilot.Scheduler instance
 *    - Resources: device (name, serial, category)
 *    - Events: rental (booking, customer, start, end, status, delay)
 *    - Maintenance events
 *    - Read-only: tidak bisa drag/resize/delete
 *    - eventClickHandling: Enabled -> showScheduleDetail()
 * 4. Navigasi: prev/next (geser hari), today (reset ke hari ini)
 * 5. Filter: kategori, start date, days (7/14/31)
 * 6. Auto-refresh: 30 detik (setInterval) + visibilitychange
 *    - Silent mode: tidak loading indicator jika detail terbuka
 * 7. Responsive: ResizeObserver update cellWidth saat container resize
 *
 * ============================================================
 * DETAIL SCHEDULE EVENT (showScheduleDetail)
 * ============================================================
 * Menampilkan modal detail event (rental/maintenance/delayed delivery):
 * - Maintenance: status, availability, catatan completion date unknown
 * - Rental: inventory code, booking code, customer, booking type,
 *   schedule status (delayed?), scheduled delivery, rental start/end,
 *   actual return (jika sudah), duration, daily rate, subtotal,
 *   payment method/status, fulfillment status
 * - Delayed delivery: catatan blocked reservations, duration starts on receipt
 * - Open-ended blocking: device unavailable until resolved
 * - Read-only note: gunakan Orders/Time Remaining untuk manage
 *
 * ============================================================
 * CATEGORY PRICING LOGIC (getCategoryPricing)
 * ============================================================
 * Menghitung konsistensi harga per kategori:
 * - count: jumlah unit di kategori
 * - variations: jumlah unique price
 * - consistent: variations === 1
 * - price: harga jika consistent, null jika tidak
 * - minimum/maximum: range harga jika inconsistent
 * Digunakan untuk:
 * - Pricing cards display (consistent/inconsistent/empty state)
 * - Modal add device: harga field visible hanya jika kategori empty
 * - Modal category_price: validasi consistent sebelum update
 *
 * ============================================================
 * DEVICE STATUS LOGIC (getDisplayStatus)
 * ============================================================
 * Menentukan status tampilan device:
 * - Maintenance: status === "Maintenance" (manual admin)
 * - Rented: is_rented === true (aktif rental/booking)
 * - Available: selain di atas
 * Mengembalikan object: {key, label, state} untuk badge CSS
 *
 * ============================================================
 * KEAMANAN
 * ============================================================
 * - PHP Session = source of truth (server-side admin auth)
 * - Semua API: credentials: "same-origin" (PHPSESSID cookie)
 * - Server-side validasi: hanya admin yang bisa akses
 * - 401/403 response -> redirect ke /admin/login.php
 * - CSRF Token: header X-CSRF-Token pada POST create/update
 * - Rate limiting di server
 * - Double-check di submit: !submitting, !loading, loaded, modal.open
 * - Konfirmasi eksplisit untuk category-wide price update (window.confirm)
 *
 * ============================================================
 * ACCESSIBILITY & UX
 * ============================================================
 * - Focus management: restore previousFocus setelah modal close
 * - Modal: showModal(), close(), cancel event preventDefault saat submitting
 * - ARIA: aria-pressed pada filter buttons, aria-expanded pada account menu
 * - Keyboard: Escape key tutup modal/detail
 * - Click overlay tutup modal/detail
 * - Loading states: button disabled, text "Loading...", "Saving..."
 * - Form validation real-time: renderModal() pada input/change
 * - Smooth scroll ke panel review
 * - Responsive scheduler: cellWidth auto-calculate, ResizeObserver debounce 150ms
 * - Format Rupiah konsisten via Intl.NumberFormat id-ID
 * - Timezone WIB (Asia/Jakarta) untuk semua tanggal/jam
 */

(() => {
    "use strict";

    // ============================================================
    // HELPER & DOM ELEMENTS
    // ============================================================
    const $ = id => document.getElementById(id);

    // CSRF Token dari meta tag
    const csrf = document.querySelector(
        'meta[name="admin-csrf"]'
    )?.content || "";

    // Inventory DOM elements
    const tableBody = $("units-body");
    const message = $("units-message");

    const modal = $("unitModal");
    const form = $("unit-form");
    const saveButton = $("save-unit");

    const searchInput = $("units-search");
    const statusFilter = $("units-status-filter");

    const categoryInput = $("f-category");
    const quantityInput = $("f-quantity");
    const priceInput = $("f-price");
    const statusInput = $("f-status");

    const PAGE_SIZE = 10;
    const CATEGORIES = ["PS3", "PS4"];

    let devices = [];

    let selectedCategory = "all";
    let currentPage = 1;

    let modalMode = "add";
    let editingDevice = null;

    let submitting = false;
    let loading = false;
    let loaded = false;

    let previousFocus = null;

    /**
     * Format angka ke Rupiah Indonesia
     * @param {number|string} n
     * @returns {string} "Rp 10.000"
     */
    const rupiah = n => new Intl.NumberFormat("id-ID", {
        style: "currency",
        currency: "IDR",
        minimumFractionDigits: 0,
        maximumFractionDigits: 2
    }).format(Number(n));


    /* =====================================
       API Request
       ===================================== */

    /**
     * Generic API request ke /api/admin/devices/
     * @param {string} path - API endpoint path (list.php, create.php, update.php, schedule.php)
     * @param {Object|null} data - Request body (null = GET)
     * @returns {Promise<any>} result.data
     * @throws {Error} Jika 401/403 atau response tidak ok
     */
    async function request(path, data = null) {
        const response = await fetch(
            "/api/admin/devices/" + path,
            {
                method: data ? "POST" : "GET",
                credentials: "same-origin",
                cache: "no-store",

                headers: data ? {
                    "Content-Type": "application/json",
                    "X-CSRF-Token": csrf
                } : {},

                ...(data ? {
                    body: JSON.stringify(data)
                } : {})
            }
        );

        // Handle auth error: redirect ke login
        if (response.status === 401 || (response.status === 403 && data === null)) {
            location.replace("/admin/login.php");
            throw new Error("Sesi admin berakhir");
        }

        const result = await response.json();

        if (!response.ok || result.success !== true) {
            throw new Error(
                result.message || "Permintaan gagal"
            );
        }

        return result.data;
    }


    /* =====================================
       Category Pricing
       ===================================== */

    /**
     * Hitung pricing konsistensi untuk kategori
     * @param {string} category - "PS3" atau "PS4"
     * @returns {Object} {count, variations, consistent, price, minimum, maximum}
     */
    function getCategoryPricing(category) {
        const units = devices.filter(
            device => device.category === category
        );

        const prices = units.map(
            device => Number(device.price_per_day)
        );

        const variations = new Set(prices).size;

        return {
            count: units.length,
            variations,

            consistent: variations === 1,

            price: variations === 1
                ? prices[0]
                : null,

            minimum: prices.length
                ? Math.min(...prices)
                : null,

            maximum: prices.length
                ? Math.max(...prices)
                : null
        };
    }

    /**
     * Render pricing cards untuk PS3 & PS4
     * State: empty (0 unit), inconsistent (harga beda), consistent (harga sama)
     */
    function renderPricing() {
        for (const category of CATEGORIES) {

            const card = document.querySelector(
                `[data-price-card="${category}"]`
            );

            const pricing = getCategoryPricing(category);

            const count = card.querySelector(
                "[data-price-count]"
            );

            const value = card.querySelector(
                "[data-price-value]"
            );

            const note = card.querySelector(
                "[data-price-note]"
            );

            const button = card.querySelector(
                "[data-update-price]"
            );

            count.textContent =
                `${pricing.count} units`;

            if (pricing.count === 0) {

                card.dataset.state = "empty";

                value.textContent = "—";

                note.textContent =
                    "Set the initial price when adding devices.";

                button.textContent = "Update Price";

            } else if (!pricing.consistent) {

                card.dataset.state = "inconsistent";

                value.textContent =
                    `${rupiah(pricing.minimum)} – ` +
                    rupiah(pricing.maximum);

                note.textContent =
                    "Inconsistent pricing. Update all category prices.";

                button.textContent = "Fix Pricing";

            } else {

                card.dataset.state = "consistent";

                value.textContent = rupiah(pricing.price);

                note.textContent =
                    "Daily rate for all " + category + " units.";

                button.textContent = "Update Price";
            }

            button.disabled =
                !loaded ||
                loading ||
                submitting ||
                pricing.count === 0;
        }
    }


    /* =====================================
       Device Status
       ===================================== */

    /**
     * Dapatkan status tampilan device
     * @param {Object} device
     * @returns {Object} {key, label, state}
     */
    function getDisplayStatus(device) {
        if (device.status === "Maintenance") {
            return {
                key: "Maintenance",
                label: "Maintenance",
                state: "maintenance"
            };
        }

        if (device.is_rented) {
            return {
                key: "Rented",
                label: "Booked / rented",
                state: "rented"
            };
        }

        return {
            key: "Available",
            label: "Available",
            state: "available"
        };
    }

    /**
     * Render statistics cards (total, available, rented, maintenance)
     */
    function renderStatistics() {
        const available = devices.filter(
            device =>
                getDisplayStatus(device).key === "Available"
        ).length;

        const rented = devices.filter(
            device =>
                getDisplayStatus(device).key === "Rented"
        ).length;

        const maintenance = devices.filter(
            device =>
                getDisplayStatus(device).key === "Maintenance"
        ).length;

        $("stat-total").textContent = devices.length;
        $("stat-available").textContent = available;
        $("stat-rented").textContent = rented;
        $("stat-maintenance").textContent = maintenance;
    }


    /* =====================================
       Filtering
       ===================================== */

    /**
     * Filter & sort devices berdasarkan search, kategori, status
     * @returns {Array} Filtered & sorted devices
     */
    function getFilteredDevices() {
        const keyword = searchInput.value
            .trim()
            .toLowerCase();

        return devices.filter(device => {

            const categoryMatches =
                selectedCategory === "all" ||
                device.category === selectedCategory;

            const statusMatches =
                statusFilter.value === "all" ||
                getDisplayStatus(device).key ===
                    statusFilter.value;

            const searchText =
                `${device.device_name} ` +
                `${device.serial_number} ` +
                `${device.category}`;

            const searchMatches = searchText
                .toLowerCase()
                .includes(keyword);

            return (
                categoryMatches &&
                statusMatches &&
                searchMatches
            );

        }).sort((a, b) =>
            a.category.localeCompare(b.category) ||
            String(a.serial_number).localeCompare(
                String(b.serial_number),
                undefined,
                { numeric: true }
            ) ||
            a.device_id - b.device_id
        );
    }


    /* =====================================
       Inventory Table
       ===================================== */

    /**
     * Buat <td> dengan text content
     * @param {HTMLTableRowElement} row
     * @param {any} content
     * @returns {HTMLTableCellElement}
     */
    function textCell(row, content = "") {
        const cell = document.createElement("td");

        cell.textContent = String(content);

        row.appendChild(cell);

        return cell;
    }

    /**
     * Buat row tabel untuk device
     * @param {Object} device
     * @returns {HTMLTableRowElement}
     */
    function createDeviceRow(device) {
        const row = document.createElement("tr");

        // Device name dan inventory code
        const deviceCell = textCell(row);

        const name = document.createElement("strong");

        name.className = "units-device-name";
        name.textContent = device.device_name;

        const code = document.createElement("span");

        code.className = "units-device-code";

        code.textContent =
            device.serial_number || "—";

        deviceCell.append(name, code);

        // Category dan price
        textCell(row, device.category);

        textCell(
            row,
            rupiah(device.price_per_day)
        );

        // Device status badge
        const statusCell = textCell(row);

        const displayStatus = getDisplayStatus(device);

        const status = document.createElement("span");

        status.className = "units-device-status";
        status.dataset.state = displayStatus.state;
        status.textContent = displayStatus.label;

        statusCell.appendChild(status);

        // Edit status action button
        const action = textCell(row);

        const editButton = document.createElement("button");

        editButton.type = "button";
        editButton.className = "units-secondary";
        editButton.textContent = "Edit";

        editButton.disabled =
            loading || submitting || !loaded;

        editButton.addEventListener("click", () => {
            openModal("status", device);
        });

        action.appendChild(editButton);

        return row;
    }

    /**
     * Render tabel inventory dengan pagination
     */
    function renderTable() {
        const filtered = getFilteredDevices();

        const totalPages = Math.max(
            1,
            Math.ceil(filtered.length / PAGE_SIZE)
        );

        currentPage = Math.max(
            1,
            Math.min(currentPage, totalPages)
        );

        const start = (currentPage - 1) * PAGE_SIZE;

        const visible = filtered.slice(
            start,
            start + PAGE_SIZE
        );

        tableBody.replaceChildren();

        for (const device of visible) {
            tableBody.appendChild(
                createDeviceRow(device)
            );
        }

        if (visible.length === 0) {

            const row = document.createElement("tr");

            const cell = textCell(
                row,
                loading
                    ? "Loading devices..."
                    : "No matching devices found."
            );

            cell.colSpan = 5;
            cell.className = "units-empty";

            tableBody.appendChild(row);
        }

        $("units-prev").disabled =
            currentPage <= 1 || loading;

        $("units-next").disabled =
            currentPage >= totalPages || loading;

        $("units-page-label").textContent =
            `${currentPage} / ${totalPages}`;

        message.textContent = filtered.length
            ? `Showing ${start + 1}–` +
              `${start + visible.length} of ` +
              `${filtered.length} devices`
            : "0 devices found";
    }

    /**
     * Render semua komponen inventory
     */
    function render() {
        renderStatistics();
        renderPricing();
        renderTable();

        $("add-device").disabled =
            !loaded || loading || submitting;

        $("reload-units").disabled =
            loading || submitting;
    }


    /* =====================================
       Load Inventory
       ===================================== */

    /**
     * Fetch daftar device dari API & render
     */
    async function load() {
        if (loading) return;

        loading = true;
        loaded = false;

        render();

        message.textContent = "Loading devices...";

        try {
            const result = await request("list.php");

            if (!Array.isArray(result)) {
                throw new Error("Invalid inventory response");
            }

            devices = result;
            loaded = true;

        } catch (error) {

            loading = false;

            render();

            message.textContent =
                "Unable to load inventory: " +
                error.message;

            return;

        } finally {

            loading = false;
        }

        render();
    }


    /* =====================================
       Modal Fields
       ===================================== */

    /**
     * Set visibility field wrapper & disable/enable input
     * @param {string} id - ID wrapper element
     * @param {boolean} visible
     */
    function setFieldVisible(id, visible) {
        const wrapper = $(id);

        wrapper.hidden = !visible;

        wrapper.querySelectorAll(
            "input, select, textarea"
        ).forEach(input => {

            input.disabled =
                !visible || submitting;
        });
    }

    function getQuantity() {
        return Number(quantityInput.value);
    }

    function getPrice() {
        return Number(priceInput.value);
    }

    function validQuantity(value) {
        return (
            Number.isInteger(value) &&
            value >= 1 &&
            value <= 50
        );
    }

    function validPrice(value) {
        return (
            Number.isInteger(value) &&
            value >= 1 &&
            value <= 99999999
        );
    }

    function validStatus(value) {
        return [
            "Available",
            "Maintenance"
        ].includes(value);
    }


    /* =====================================
       Modal Rendering
       ===================================== */

    /**
     * Render modal berdasarkan mode (add, category_price, status)
     * @returns {boolean} valid - apakah form valid untuk submit
     */
    function renderModal() {
        const category = categoryInput.value;
        const pricing = getCategoryPricing(category);

        const priceSummary = $("modal-price-summary");
        const inventoryHint = $("inventory-code-hint");

        let valid = false;

        if (modalMode === "add") {

            setFieldVisible("category-field", true);
            setFieldVisible("quantity-field", true);
            setFieldVisible("status-field", true);

            setFieldVisible(
                "price-field",
                pricing.count === 0
            );

            $("device-summary").hidden = true;

            $("unitModalTitle").textContent =
                "Add Devices";

            $("price-label").textContent =
                "Initial Category Price (Rp)";

            const quantity = getQuantity();

            if (pricing.count === 0) {

                priceSummary.textContent =
                    "Initial category pricing";

                inventoryHint.textContent =
                    "Set the initial daily rate for " +
                    category + ". Device names and inventory " +
                    "codes will be generated automatically.";

            } else if (!pricing.consistent) {

                priceSummary.textContent =
                    "Inconsistent category prices";

                inventoryHint.textContent =
                    "Update all " + category +
                    " prices before adding devices.";

            } else {

                priceSummary.textContent =
                    rupiah(pricing.price) + " / day";

                inventoryHint.textContent =
                    "New devices inherit the category price. " +
                    "Names and inventory codes are automatic.";
            }

            valid =
                CATEGORIES.includes(category) &&
                validQuantity(quantity) &&
                validStatus(statusInput.value) &&
                (
                    pricing.count === 0
                        ? validPrice(getPrice())
                        : pricing.consistent
                );

            saveButton.textContent =
                validQuantity(quantity)
                    ? `Add ${quantity} Device(s)`
                    : "Add Devices";

        } else if (modalMode === "category_price") {

            setFieldVisible("category-field", false);
            setFieldVisible("quantity-field", false);
            setFieldVisible("status-field", false);
            setFieldVisible("price-field", true);

            $("device-summary").hidden = true;

            $("unitModalTitle").textContent =
                `Update ${category} Price`;

            $("price-label").textContent =
                "New Price per Day (Rp)";

            priceSummary.textContent =
                pricing.consistent
                    ? "Current rate: " + rupiah(pricing.price)
                    : "Current prices are inconsistent";

            inventoryHint.textContent =
                `This will update all ${pricing.count} ` +
                `${category} devices. Existing rental ` +
                "transaction prices will not change.";

            valid =
                CATEGORIES.includes(category) &&
                pricing.count > 0 &&
                validPrice(getPrice());

            saveButton.textContent =
                `Update All ${category} Prices`;

        } else if (modalMode === "status") {

            setFieldVisible("category-field", false);
            setFieldVisible("quantity-field", false);
            setFieldVisible("price-field", false);
            setFieldVisible("status-field", true);

            $("device-summary").hidden = false;

            $("unitModalTitle").textContent =
                "Edit Device Status";

            $("device-summary-name").textContent =
                editingDevice.device_name;

            $("device-summary-code").textContent =
                editingDevice.serial_number;

            priceSummary.textContent =
                rupiah(editingDevice.price_per_day) +
                " / day";

            inventoryHint.textContent =
                "Device pricing is managed through " +
                "Category Pricing.";

            const maintenanceBlocked =
                editingDevice.is_rented &&
                statusInput.value === "Maintenance";

            if (maintenanceBlocked) {
                inventoryHint.textContent =
                    "This device has an active booking or rental.";
            }

            valid =
                validStatus(statusInput.value) &&
                !maintenanceBlocked;

            saveButton.textContent = "Save Changes";
        }

        saveButton.disabled =
            !valid || submitting || !loaded;

        if (submitting) {
            saveButton.textContent = "Saving...";
        }

        $("cancel-unit").disabled = submitting;
        $("modal-close").disabled = submitting;

        return valid;
    }


    /* =====================================
       Open / Close Modal
       ===================================== */

    /**
     * Buka modal dengan mode tertentu
     * @param {"add"|"category_price"|"status"} mode
     * @param {string|Object|null} value - kategori (category_price) atau device (status)
     */
    function openModal(mode, value = null) {
        if (
            loading ||
            submitting ||
            !loaded ||
            modal.open
        ) {
            return;
        }

        previousFocus = document.activeElement;

        modalMode = mode;
        editingDevice = null;

        form.reset();

        $("unit-error").textContent = "";

        quantityInput.value = "1";
        statusInput.value = "Available";
        priceInput.value = "";

        if (mode === "add") {

            categoryInput.value =
                CATEGORIES.includes(selectedCategory)
                    ? selectedCategory
                    : "PS3";

        } else if (mode === "category_price") {

            categoryInput.value = value;

            const pricing = getCategoryPricing(value);

            priceInput.value = pricing.consistent
                ? String(pricing.price)
                : "";

        } else if (mode === "status") {

            editingDevice = value;

            categoryInput.value =
                value.category;

            statusInput.value =
                value.status;
        }

        renderModal();

        modal.showModal();

        if (mode === "add") {
            categoryInput.focus();

        } else if (mode === "category_price") {
            priceInput.focus();

        } else {
            statusInput.focus();
        }
    }

    /**
     * Tutup modal
     */
    function closeModal() {
        if (submitting) return;

        modal.close();
    }

    // Restore focus saat modal close
    modal.addEventListener("close", () => {
        if (previousFocus?.isConnected) {
            previousFocus.focus();
        } else {
            $("add-device").focus();
        }
    });

    // Prevent close via Escape saat submitting
    modal.addEventListener("cancel", event => {
        if (submitting) {
            event.preventDefault();
        }
    });


    /* =====================================
       Inventory Events
       ===================================== */

    $("add-device").addEventListener("click", () => {
        openModal("add");
    });

    document.querySelectorAll(
        "[data-update-price]"
    ).forEach(button => {

        button.addEventListener("click", () => {
            openModal(
                "category_price",
                button.dataset.updatePrice
            );
        });
    });

    document.querySelectorAll(
        "[data-category-filter]"
    ).forEach(button => {

        button.addEventListener("click", () => {

            selectedCategory =
                button.dataset.categoryFilter;

            currentPage = 1;

            document.querySelectorAll(
                "[data-category-filter]"
            ).forEach(item => {

                item.setAttribute(
                    "aria-pressed",
                    String(item === button)
                );
            });

            renderTable();
        });
    });

    searchInput.addEventListener("input", () => {
        currentPage = 1;
        renderTable();
    });

    statusFilter.addEventListener("change", () => {
        currentPage = 1;
        renderTable();
    });

    $("units-prev").addEventListener("click", () => {
        currentPage--;
        renderTable();
    });

    $("units-next").addEventListener("click", () => {
        currentPage++;
        renderTable();
    });

    $("reload-units").addEventListener("click", load);

    $("modal-close").addEventListener(
        "click",
        closeModal
    );

    $("cancel-unit").addEventListener(
        "click",
        closeModal
    );


    /* =====================================
       Modal Events
       ===================================== */

    categoryInput.addEventListener("change", () => {
        priceInput.value = "";

        $("unit-error").textContent = "";

        renderModal();
    });

    [quantityInput, priceInput, statusInput]
        .forEach(input => {

            input.addEventListener("input", () => {
                $("unit-error").textContent = "";
                renderModal();
            });

            input.addEventListener("change", () => {
                renderModal();
            });
        });


    /* =====================================
       Build Request Payload
       ===================================== */

    /**
     * Build request payload berdasarkan modalMode
     * @returns {Object} {path, data}
     */
    function buildRequest() {
        const category = categoryInput.value;

        if (modalMode === "add") {

            const pricing = getCategoryPricing(category);

            const data = {
                category,
                quantity: getQuantity(),
                status: statusInput.value
            };

            // Hanya kategori empty butuh initial price
            if (pricing.count === 0) {
                data.price_per_day = getPrice();
            }

            return {
                path: "create.php",
                data
            };
        }

        if (modalMode === "category_price") {

            return {
                path: "update.php",

                data: {
                    action: "category_price",
                    category,
                    price_per_day: getPrice()
                }
            };
        }

        return {
            path: "update.php",

            data: {
                action: "status",
                device_id: editingDevice.device_id,
                status: statusInput.value
            }
        };
    }


    /* =====================================
       Submit Device Management
       ===================================== */

    form.addEventListener("submit", async event => {

        event.preventDefault();

        if (submitting || !loaded) return;

        if (!renderModal()) {
            $("unit-error").textContent =
                "Lengkapi data perangkat yang valid.";

            return;
        }

        const { path, data } = buildRequest();

        // Prevent duplicate submission
        submitting = true;

        $("unit-error").textContent = "";

        renderModal();

        let saved = false;

        try {
            // Konfirmasi eksplisit untuk category-wide pricing
            if (modalMode === "category_price") {

                const pricing = getCategoryPricing(
                    data.category
                );

                const approved = window.confirm(
                    `Update all ${pricing.count} ` +
                    `${data.category} devices to ` +
                    `${rupiah(data.price_per_day)} per day?`
                );

                if (!approved) return;
            }

            await request(path, data);

            saved = true;

        } catch (error) {

            $("unit-error").textContent =
                error.message;

        } finally {

            submitting = false;

            if (modal.open) {
                renderModal();
            }
        }

        if (saved) {

            modal.close();

            currentPage = 1;

            await load();
        }
    });


    /* =====================================
       Admin Account Menu
       ===================================== */

    const accountButton = $("adminBtn");

    accountButton?.addEventListener("click", () => {

        const wrapper = accountButton.parentElement;

        const isOpen =
            wrapper.hasAttribute("data-open");

        wrapper.toggleAttribute(
            "data-open",
            !isOpen
        );

        accountButton.setAttribute(
            "aria-expanded",
            String(!isOpen)
        );
    });

    $("adminLogout")?.addEventListener(
        "click",
        async () => {

            try {

                const response = await fetch(
                    "/api/admin/logout.php",
                    {
                        method: "POST",
                        credentials: "same-origin"
                    }
                );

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
        }
    );

    /* =====================================
    Device Scheduler
    ===================================== */

    const inventoryView = $("inventory-view");
    const scheduleView = $("schedule-view");

    const scheduleCategory = $("schedule-category");
    const scheduleStart = $("schedule-start");
    const scheduleDays = $("schedule-days");

    const scheduleMessage = $("schedule-message");
    const scheduleDetail = $("schedule-detail");

    let activeView = "inventory";
    let scheduler = null;

    let scheduleRequestId = 0;
    let scheduleLoading = false;


    /* =====================================
    Schedule Date Helpers
    ===================================== */

    /**
     * Dapatkan hari ini dalam timezone WIB (Asia/Jakarta)
     * @returns {string} YYYY-MM-DD
     */
    function getTodayWIB() {
        const parts = new Intl.DateTimeFormat("en-GB", {
            timeZone: "Asia/Jakarta",
            year: "numeric",
            month: "2-digit",
            day: "2-digit"
        }).formatToParts(new Date());

        const get = type =>
            parts.find(part => part.type === type)?.value;

        return `${get("year")}-${get("month")}-${get("day")}`;
    }

    /**
     * Geser tanggal schedule (tanpa timezone browser)
     * @param {string} value - YYYY-MM-DD
     * @param {number} days - jumlah hari (positif/negatif)
     * @returns {string} YYYY-MM-DD
     */
    function shiftScheduleDate(value, days) {
        // Treat the selected date as a calendar date,
        // independent of the browser's local timezone.

        const date = new Date(
            `${value}T00:00:00Z`
        );

        if (!Number.isFinite(date.getTime())) {
            return getTodayWIB();
        }

        date.setUTCDate(
            date.getUTCDate() + days
        );

        return date.toISOString().slice(0, 10);
    }

    /**
     * Format tanggal untuk label schedule (DD MMM YYYY)
     * @param {string} value - YYYY-MM-DD
     * @returns {string}
     */
    function formatScheduleDay(value) {
        if (!value) return "—";

        const date = new Date(
            `${value}T00:00:00Z`
        );

        return new Intl.DateTimeFormat("en-GB", {
            timeZone: "UTC",
            day: "numeric",
            month: "short",
            year: "numeric"
        }).format(date);
    }

    /**
     * Format datetime untuk detail event (DD MMM YYYY HH:MM WIB)
     * @param {string} value - ISO timestamp (sudah WIB)
     * @returns {string}
     */
    function formatScheduleDateTime(value) {
        if (!value) return "—";

        // API timestamps sudah dalam WIB
        const date = new Date(`${value}+07:00`);

        if (!Number.isFinite(date.getTime())) {
            return "—";
        }

        return new Intl.DateTimeFormat("en-GB", {
            timeZone: "Asia/Jakarta",
            day: "numeric",
            month: "short",
            year: "numeric",
            hour: "2-digit",
            minute: "2-digit",
            hourCycle: "h23"
        }).format(date) + " WIB";
    }

    /**
     * Format delivery delay minutes ke human readable
     * @param {number|null} minutes
     * @returns {string}
     */
    function formatDeliveryDelay(minutes) {

        if (minutes === null || minutes === undefined) {
            return "—";
        }

        const totalMinutes = Number(minutes);

        if (!Number.isFinite(totalMinutes) || totalMinutes < 0) {
            return "—";
        }

        const total = Math.floor(totalMinutes);

        if (total === 0) {
            return "Less than 1 minute";
        }

        const days = Math.floor(total / 1440);

        const hours = Math.floor(
            (total % 1440) / 60
        );

        const remainingMinutes = total % 60;

        const parts = [];

        if (days > 0) {
            parts.push(
                `${days} day${days === 1 ? "" : "s"}`
            );
        }

        if (hours > 0) {
            parts.push(
                `${hours} hour${hours === 1 ? "" : "s"}`
            );
        }

        if (remainingMinutes > 0) {
            parts.push(
                `${remainingMinutes} minute${remainingMinutes === 1 ? "" : "s"}`
            );
        }

        return parts.join(" ");
    }


    /* =====================================
    Schedule Event Details
    ===================================== */

    /**
     * Tutup modal detail schedule
     */
    function closeScheduleDetail() {

        if (scheduleDetail.open) {
            scheduleDetail.close();
        }

        $("schedule-detail-content")
            .replaceChildren();

        const note = $("schedule-detail-note");

        note.textContent = "";

        delete note.dataset.state;
    }

    /**
     * Tambah baris detail (dt + dd) ke modal
     * @param {string} label
     * @param {any} value
     * @param {string} state - CSS state class
     */
    function appendScheduleDetail(label, value, state = "") {

        const wrapper = document.createElement("div");

        const title = document.createElement("dt");

        const content = document.createElement("dd");

        if (state) {
            wrapper.dataset.state = state;
        }

        title.textContent = label;

        content.textContent =
            String(value ?? "—");

        wrapper.append(title, content);

        $("schedule-detail-content")
            .appendChild(wrapper);
    }

    /**
     * Tampilkan detail event schedule (rental/maintenance/delayed)
     * @param {Object} eventData - Event data dari DayPilot (tags)
     */
    function showScheduleDetail(eventData) {

        const tags = eventData.tags || {};

        const isDelayed = tags.display_status_code === "DelayedDelivery";

        const hasStarted = ["Rented", "Overdue", "Returned"].includes(tags.rental_status);

        closeScheduleDetail();

        $("schedule-detail-title").textContent =
            tags.type === "maintenance"
                ? "Maintenance Details"
                : isDelayed
                    ? "Delayed Delivery Details"
                    : "Rental Schedule Details";

        appendScheduleDetail(
            "Device",
            tags.device_name
        );

        if (tags.type === "maintenance") {

            appendScheduleDetail(
                "Status",
                "Maintenance"
            );

            appendScheduleDetail(
                "Availability",
                "Unavailable"
            );

            $("schedule-detail-note").textContent =
                "This device is under maintenance. " +
                "Its completion date has not been determined.";

        } else {

            appendScheduleDetail(
                "Inventory Code",
                tags.serial_number
            );

            appendScheduleDetail(
                "Booking Code",
                tags.booking_code
            );

            appendScheduleDetail(
                "Customer",
                tags.customer_name
            );

            appendScheduleDetail(
                "Booking Type",
                tags.booking_type
            );

            appendScheduleDetail(
                "Schedule Status",
                tags.display_status,
                isDelayed ? "delayed" : ""
            );

            if (isDelayed) {
                appendScheduleDetail("Delivery Delay", formatDeliveryDelay(tags.delivery_delay_minutes), "delayed");
            }

            appendScheduleDetail(
                "Scheduled Delivery",
                tags.scheduled_at
                    ? formatScheduleDateTime(
                        tags.scheduled_at
                    )
                    : "Rent Now"
            );

            appendScheduleDetail(
                hasStarted ? "Rental Start" : "Planned Rental Start",
                formatScheduleDateTime(tags.start_time)
            );

            appendScheduleDetail(
                hasStarted ? "Expected Return" : "Planned Return",
                formatScheduleDateTime(tags.expected_end)
            );

            if (!hasStarted) {
                appendScheduleDetail("Rental Activation", "Not started");
            }

            if (tags.returned_at) {

                appendScheduleDetail(
                    "Actual Return",
                    formatScheduleDateTime(
                        tags.returned_at
                    )
                );
            }

            appendScheduleDetail(
                "Duration",
                `${Number(tags.duration_hours) / 24} day(s)`
            );

            appendScheduleDetail(
                "Daily Rate",
                rupiah(tags.price_per_day)
            );

            appendScheduleDetail(
                "Rental Subtotal",
                rupiah(tags.total_cost)
            );

            appendScheduleDetail(
                "Payment Method",
                tags.payment_method
            );

            appendScheduleDetail(
                "Payment Status",
                tags.payment_status
            );

            appendScheduleDetail(
                "Fulfillment Status",
                tags.fulfillment_status
            );

            const note = $("schedule-detail-note");

            if (isDelayed) {

                note.dataset.state = "delayed";

                note.textContent =
                    "The scheduled delivery time has passed, " +
                    "but this device has not been dispatched. " +
                    "New reservations for this device are blocked " +
                    "until the delayed booking is resolved. " +
                    "Rental duration will begin when the device " +
                    "is received by the customer.";

            } else if (tags.open_ended) {

                note.textContent =
                    "This is an open-ended blocking event. " +
                    "The device remains unavailable until " +
                    "the current condition is resolved.";

            } else {

                note.textContent =
                    "This schedule is read-only. " +
                    "Use the Orders or Time Remaining page " +
                    "to manage the rental.";
            }

        }

        if (!scheduleDetail.open) {
            scheduleDetail.showModal();
        }
    }


    /* =====================================
    DayPilot Initialization
    ===================================== */

    /**
     * Inisialisasi DayPilot Scheduler instance
     * @returns {DayPilot.Scheduler}
     * @throws {Error} Jika DayPilot tidak available
     */
    function initializeScheduler() {

        if (scheduler !== null) {
            return scheduler;
        }

        if (
            typeof window.DayPilot === "undefined" ||
            typeof window.DayPilot.Scheduler !== "function"
        ) {
            throw new Error(
                "DayPilot Scheduler library is not available."
            );
        }

        const instance = new window.DayPilot.Scheduler(
            "device-scheduler",
            {
                startDate: scheduleStart.value,
                days: Number(scheduleDays.value),

                scale: "Day",

                timeHeaders: [
                    {
                        groupBy: "Month",
                        format: "MMMM yyyy"
                    },
                    {
                        groupBy: "Day",
                        format: "ddd d"
                    }
                ],

                cellWidth: calculateScheduleCellWidth(Number(scheduleDays.value)),
                rowHeaderWidth: 165,
                cornerText: "Device",

                // Event appearance
                eventHeight: 30,
                rowMarginTop: 7,
                rowMarginBottom: 7,
                eventBorderRadius: 4,

                // Gunakan exact rental start/end times
                useEventBoxes: "Never",
                durationBarVisible: false,

                // Scheduler height
                heightSpec: "Max",
                height: 560,

                locale: "en-us",

                resources: [],
                events: [],

                // Read-only schedule
                timeRangeClickHandling: "Disabled",
                timeRangeSelectedHandling: "Disabled",

                eventMoveHandling: "Disabled",
                eventResizeHandling: "Disabled",
                eventDeleteHandling: "Disabled",
                eventRightClickHandling: "Disabled",
                eventTapAndHoldHandling: "Disabled",

                // Allow inspection of event details
                eventClickHandling: "Enabled",

                onEventClick: args => {

                    showScheduleDetail(
                        args.e.data
                    );
                }
            }
        );

        instance.init();

        scheduler = instance;

        return scheduler;
    }

    /**
     * Hitung cell width berdasarkan container width & days
     * @param {number} days
     * @returns {number} cell width in pixels
     */
    function calculateScheduleCellWidth(days) {

        const container = $("device-scheduler");

        const rowHeaderWidth = 165;
        const scrollbarWidth = 20;

        const availableWidth =
            container.clientWidth -
            rowHeaderWidth -
            scrollbarWidth;

        const minimumWidth =
            days === 7
                ? 100
                : days === 14
                    ? 75
                    : 55;

        return Math.max(
            minimumWidth,
            Math.floor(availableWidth / days)
        );
    }


    /* =====================================
    Load Device Schedule
    ===================================== */

    /**
     * Fetch schedule dari API & update DayPilot
     * @param {Object} options - {silent: boolean}
     */
    async function loadSchedule({ silent = false } = {}) {

        if (activeView !== "schedule") {
            return;
        }

        updateScheduleNavigationLabels();

        if (silent && (scheduleLoading || scheduleDetail.open)) {
            return;
        }

        const requestId = ++scheduleRequestId;

        scheduleLoading = true;

        if (!silent) {

            closeScheduleDetail();

            scheduleMessage.dataset.state = "loading";

            scheduleMessage.textContent =
                "Loading device schedule...";

            $("schedule-range-label").textContent = "—";

            $("device-scheduler").style.visibility =
                "hidden";
        }

        const start = scheduleStart.value;
        const days = Number(scheduleDays.value);
        const category = scheduleCategory.value;

        try {

            if (
                !start ||
                !scheduleStart.checkValidity() ||
                ![7, 14, 31].includes(days) ||
                !["all", "PS3", "PS4"].includes(category)
            ) {
                throw new Error(
                    "Invalid schedule filter."
                );
            }

            const params = new URLSearchParams({
                start,
                days: String(days),
                category
            });

            const data = await request(
                `schedule.php?${params.toString()}`
            );

            // Ignore responses dari request lama
            if (requestId !== scheduleRequestId || activeView !== "schedule") {
                return;
            }

            if (silent && scheduleDetail.open) {
                return;
            }

            if (
                !data ||
                !Array.isArray(data.resources) ||
                !Array.isArray(data.events)
            ) {
                throw new Error(
                    "Invalid schedule response."
                );
            }

            // Initialize setelah schedule view visible
            const dp = initializeScheduler();

            // Show container sebelum update layout
            $("device-scheduler").style.visibility =
                "visible";

            dp.update({
                startDate: data.start,
                days: Number(data.days),

                cellWidth: calculateScheduleCellWidth(Number(data.days)),

                resources: data.resources,
                events: data.events
            });

            // API end exclusive, kurangi 1 hari untuk label
            const lastDay = shiftScheduleDate(
                data.end,
                -1
            );

            $("schedule-range-label").textContent =
                `${formatScheduleDay(data.start)} – ` +
                formatScheduleDay(lastDay);

            scheduleMessage.dataset.state = "ready";

            scheduleMessage.textContent =
                `${data.resources.length} devices · ` +
                `${data.events.length} schedule events · WIB`;

        } catch (error) {

            if (
                requestId !== scheduleRequestId ||
                activeView !== "schedule"
            ) {
                return;
            }

            scheduleMessage.dataset.state = silent ? "stale" : "error";

            if (silent) {

                scheduleMessage.textContent =
                    "Auto-refresh failed. Displayed schedule " +
                    "may be outdated. Use Refresh to retry.";

            } else {

                scheduleMessage.textContent =
                    error.message ||
                    "Unable to load device schedule.";

                $("device-scheduler").style.visibility =
                    "hidden";
            }

        } finally {

            if (requestId === scheduleRequestId) {
                scheduleLoading = false;
            }
        }

    }


    /* =====================================
    Switch Inventory / Schedule
    ===================================== */

    /**
     * Switch antara inventory view & schedule view
     * @param {"inventory"|"schedule"} view
     */
    function switchUnitsView(view) {

        if (!["inventory", "schedule"].includes(view)) {
            return;
        }

        if (activeView === view) {
            return;
        }

        activeView = view;

        // Invalidate pending schedule requests
        scheduleRequestId++;
        scheduleLoading = false;

        inventoryView.hidden =
            view !== "inventory";

        scheduleView.hidden =
            view !== "schedule";

        $("add-device").hidden =
            view === "schedule";

        document.querySelectorAll(
            "[data-units-view]"
        ).forEach(button => {

            button.setAttribute(
                "aria-pressed",
                String(
                    button.dataset.unitsView === view
                )
            );
        });

        if (view === "schedule") {

            // Render setelah panel visible
            requestAnimationFrame(() => {

                if (activeView === "schedule") {
                    loadSchedule();
                }
            });

        } else {

            closeScheduleDetail();

            load();
        }
    }

    /**
     * Update label navigasi schedule
     */
    function updateScheduleNavigationLabels() {

        const days = Number(scheduleDays.value);

        const today = getTodayWIB();

        $("schedule-prev-label").textContent =
            `Previous ${days} Days`;

        $("schedule-next-label").textContent =
            `Next ${days} Days`;

        $("schedule-prev").setAttribute(
            "aria-label",
            `Previous ${days} days`
        );

        $("schedule-next").setAttribute(
            "aria-label",
            `Next ${days} days`
        );

        $("schedule-view-caption").textContent =
            `Viewing ${days}-day schedule`;

        $("schedule-today-label").textContent =
            `Today: ${formatScheduleDay(today)} (WIB)`;
    }


    /* =====================================
    Schedule Navigation
    ===================================== */

    /**
     * Navigasi schedule prev/next
     * @param {number} direction - -1 (prev) atau 1 (next)
     */
    function navigateSchedule(direction) {

        const days = Number(scheduleDays.value);

        scheduleStart.value = shiftScheduleDate(
            scheduleStart.value || getTodayWIB(),
            direction * days
        );

        loadSchedule();
    }


    /* =====================================
    Schedule Events
    ===================================== */

    document.querySelectorAll(
        "[data-units-view]"
    ).forEach(button => {

        button.addEventListener("click", () => {

            switchUnitsView(
                button.dataset.unitsView
            );
        });
    });

    scheduleCategory.addEventListener(
        "change",
        loadSchedule
    );

    scheduleStart.addEventListener(
        "change",
        loadSchedule
    );

    scheduleDays.addEventListener(
        "change",
        loadSchedule
    );

    $("schedule-refresh").addEventListener(
        "click",
        loadSchedule
    );

    $("schedule-prev").addEventListener(
        "click",
        () => navigateSchedule(-1)
    );

    $("schedule-next").addEventListener(
        "click",
        () => navigateSchedule(1)
    );

    $("schedule-today").addEventListener(
        "click",
        () => {

            scheduleStart.value = getTodayWIB();

            loadSchedule();
        }
    );

    $("schedule-detail-close").addEventListener(
        "click",
        closeScheduleDetail
    );

    $("schedule-detail-dismiss").addEventListener(
        "click",
        closeScheduleDetail
    );

    // Close dengan Escape key
    scheduleDetail.addEventListener(
        "cancel",
        event => {
            event.preventDefault();
            closeScheduleDetail();
        }
    );


    /* =====================================
    Schedule Auto Refresh
    ===================================== */

    /**
     * Cek apakah bisa auto-refresh schedule
     * @returns {boolean}
     */
    function canAutoRefreshSchedule() {

        return (
            activeView === "schedule" &&
            !document.hidden &&
            !scheduleLoading &&
            !scheduleDetail.open &&
            scheduler !== null &&
            ["ready", "stale"].includes(
                scheduleMessage.dataset.state
            )
        );
    }

    /**
     * Auto-refresh schedule (silent mode)
     */
    function autoRefreshSchedule() {

        if (!canAutoRefreshSchedule()) {
            return;
        }

        loadSchedule({
            silent: true
        });
    }

    // Refresh setiap 30 detik
    setInterval(
        autoRefreshSchedule,
        30000
    );

    // Refresh saat kembali ke tab browser
    document.addEventListener(
        "visibilitychange",
        autoRefreshSchedule
    );


    /* =====================================
    Responsive Scheduler Width
    ===================================== */

    let scheduleResizeTimer = null;

    const scheduleResizeObserver = new ResizeObserver(() => {

        clearTimeout(scheduleResizeTimer);

        scheduleResizeTimer = setTimeout(() => {

            if (
                activeView !== "schedule" ||
                scheduler === null ||
                scheduleLoading ||
                scheduleDetail.open
            ) {
                return;
            }

            const days = Number(scheduler.days);

            const newWidth =
                calculateScheduleCellWidth(days);

            if (scheduler.cellWidth !== newWidth) {

                scheduler.update({
                    cellWidth: newWidth
                });
            }

        }, 150);
    });

    scheduleResizeObserver.observe(
        $("device-scheduler")
    );


    /* =====================================
       Initialization
       ===================================== */

    load();

})();