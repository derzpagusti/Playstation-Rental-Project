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

        if (
            response.status === 401 ||
            (
                response.status === 403 &&
                path === "list.php"
            )
        ) {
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
       Initialization
       ===================================== */

    load();

})();
