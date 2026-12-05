(() => {
    "use strict";

    const $ = id => document.getElementById(id);

    const csrf = document.querySelector(
        'meta[name="admin-csrf"]'
    )?.content || "";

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

    const rupiah = n => new Intl.NumberFormat("id-ID", {
        style: "currency",
        currency: "IDR",
        minimumFractionDigits: 0,
        maximumFractionDigits: 2
    }).format(Number(n));


    /* =====================================
       API Request
       ===================================== */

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

    function textCell(row, content = "") {
        const cell = document.createElement("td");

        cell.textContent = String(content);

        row.appendChild(cell);

        return cell;
    }

    function createDeviceRow(device) {
        const row = document.createElement("tr");

        // Device name and inventory code.
        const deviceCell = textCell(row);

        const name = document.createElement("strong");

        name.className = "units-device-name";
        name.textContent = device.device_name;

        const code = document.createElement("span");

        code.className = "units-device-code";

        code.textContent =
            device.serial_number || "—";

        deviceCell.append(name, code);

        // Category and price.
        textCell(row, device.category);

        textCell(
            row,
            rupiah(device.price_per_day)
        );

        // Device status.
        const statusCell = textCell(row);

        const displayStatus = getDisplayStatus(device);

        const status = document.createElement("span");

        status.className = "units-device-status";
        status.dataset.state = displayStatus.state;
        status.textContent = displayStatus.label;

        statusCell.appendChild(status);

        // Edit status action.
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

    function closeModal() {
        if (submitting) return;

        modal.close();
    }

    modal.addEventListener("close", () => {
        if (previousFocus?.isConnected) {
            previousFocus.focus();
        } else {
            $("add-device").focus();
        }
    });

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

    function buildRequest() {
        const category = categoryInput.value;

        if (modalMode === "add") {

            const pricing = getCategoryPricing(category);

            const data = {
                category,
                quantity: getQuantity(),
                status: statusInput.value
            };

            // Only empty categories need an initial price.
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

        // Prevent duplicate submission.
        submitting = true;

        $("unit-error").textContent = "";

        renderModal();

        let saved = false;

        try {
            // Explicit confirmation for category-wide pricing.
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

    function formatScheduleDateTime(value) {
        if (!value) return "—";

        // API timestamps are already expressed in WIB.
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

                // Event appearance.
                eventHeight: 30,
                rowMarginTop: 7,
                rowMarginBottom: 7,
                eventBorderRadius: 4,

                // Use exact rental start/end times.
                useEventBoxes: "Never",
                durationBarVisible: false,

                // Scheduler height.
                heightSpec: "Max",
                height: 560,

                locale: "en-us",

                resources: [],
                events: [],

                // Read-only schedule.
                timeRangeClickHandling: "Disabled",
                timeRangeSelectedHandling: "Disabled",

                eventMoveHandling: "Disabled",
                eventResizeHandling: "Disabled",
                eventDeleteHandling: "Disabled",
                eventRightClickHandling: "Disabled",
                eventTapAndHoldHandling: "Disabled",

                // Allow inspection of event details.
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

            // Ignore responses from older requests.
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

            // Initialize only after the schedule view is visible.
            const dp = initializeScheduler();

            // Show the container before updating layout.
            $("device-scheduler").style.visibility =
                "visible";

            dp.update({
                startDate: data.start,
                days: Number(data.days),

                cellWidth: calculateScheduleCellWidth(Number(data.days)),

                resources: data.resources,
                events: data.events
            });

            // API end is exclusive.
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

    function switchUnitsView(view) {

        if (!["inventory", "schedule"].includes(view)) {
            return;
        }

        if (activeView === view) {
            return;
        }

        activeView = view;

        // Invalidate pending schedule requests.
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

            // Render after the panel becomes visible.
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

    //Close with escape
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

    function autoRefreshSchedule() {

        if (!canAutoRefreshSchedule()) {
            return;
        }

        loadSchedule({
            silent: true
        });
    }

    // Refresh every 30 seconds.
    setInterval(
        autoRefreshSchedule,
        30000
    );

    // Refresh when returning to the browser tab.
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
