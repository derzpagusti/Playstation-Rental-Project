/**
 * NovaPS - Order Form (order-form.js)
 *
 * Halaman pemesanan rental PlayStation dengan keranjang belanja dinamis.
 * Fitur: pemilihan konsol (PS3/PS4), quantity, durasi, jadwal pengiriman (Rent Now/Pre-order),
 * cek ketersediaan real-time, estimasi ongkir via peta, validasi identitas, checkout.
 *
 * @module pages/order-form
 * @version 1.0.0
 * @requires NovaPS namespace (session.js - auth check via data-require-login di HTML)
 * @requires Popup (popup.js - notifikasi error/sukses)
 * @requires delivery-map.js (event novaps:delivery-quote untuk estimasi ongkir)
 * @requires validation.js (validasi form declarative via data-validate)
 *
 * ============================================================
 * ARSITEKTUR & STATE MANAGEMENT
 * ============================================================
 * - IIFE module pattern (function () { "use strict"; ... })()
 * - State utama disimpan di variabel closure (bukan global):
 *   * cart: Array item rental {device_id, unit, days, price}
 *   * inventory: {ps3: [], ps4: []} - device tersedia dari API
 *   * selectedConsole: "ps3" | "ps4" | ""
 *   * quantity: number (unit yang akan ditambah)
 *   * submitting: boolean (lock saat checkout)
 *   * loadingAvailability: boolean (lock saat cek stok)
 *   * availabilityFailed: boolean (flag error cek stok)
 *   * cartScheduleDate/cartScheduledAt: jadwal terkunci saat cart pertama ditambah
 * - Data awal dari SSR: #initial-order-data (JSON: customer, shipping_enabled)
 * - Semua fetch: credentials: "same-origin" (PHPSESSID cookie)
 *
 * ============================================================
 * ALUR PENGUNA (USER FLOW)
 * ============================================================
 * 1. User buka halaman → load initial data → render UI
 * 2. Pilih jadwal: tanggal (scheduled-date) + waktu (scheduled-time) jika pre-order
 *    - Rent Now: hari ini, segera diproses
 *    - Pre-order: tanggal depan, wajib QRIS, cek ketersediaan untuk jadwal tersebut
 * 3. Pilih konsol (PS3/PS4 card) → tampil harga & stok tersedia
 * 4. Atur quantity (+/-) & durasi (1-7 hari) → subtotal otomatis
 * 5. Klik "Tambah ke Pesanan" → item masuk keranjang, jadwal terkunci
 * 6. Ulangi untuk konsol/durasi lain (max 7 hari per item)
 * 7. Pilih lokasi pengiriman via peta (delivery-map.js) → event novaps:delivery-quote
 * 8. Isi alamat detail & landmark
 * 9. Pilih payment method: QRIS (wajib pre-order) / Cash (hanya Rent Now)
 * 10. Validasi: identitas terverifikasi, lokasi lengkap, cart tidak kosong
 * 11. Submit → revalidasi stok & harga via resolveItems() → POST /api/bookings/create.php
 * 12. Redirect: QRIS → payment.php | Cash → receipt.php
 *
 * ============================================================
 * JADWAL RENTAL (SCHEDULE)
 * ============================================================
 * - Rent Now (hari ini): scheduledAt = null, rentalStartTime = getCurrentWIB()
 * - Pre-order (tanggal depan): scheduledAt = "YYYY-MM-DDTHH:MM:00", rentalStartTime = scheduledAt
 * - Validasi: tanggal >= hari ini (WIB), max 30 hari ke depan (dari PHP)
 * - Jam operasional: 08:00-21:00 WIB (interval 1 jam)
 * - cartScheduleDate & cartScheduledAt terkunci saat item pertama masuk cart
 * - User harus kosongkan cart untuk ganti jadwal
 *
 * ============================================================
 * KERANJANG BELANJA (CART)
 * ============================================================
 * - Struktur item: {device_id, unit: "ps3|ps4", days, price}
 * - Grouping untuk tampilan: groupCartItems() → gabung item sama (unit, days, price)
 * - Max quantity = availableUnits(selectedConsole).length (device unik, tidak duplikat device_id)
 * - Hapus grup: hapus semua item dengan deviceIds yang sama
 * - Subtotal = Σ(price * days) per item
 * - Total = rentalSubtotal + shippingCost (jika shippingEnabled & quote valid)
 *
 * ============================================================
 * CEK KETERSEDIAAN REAL-TIME (AVAILABILITY)
 * ============================================================
 * - Trigger: ganti jadwal, ganti durasi, visibilitychange, interval 15 detik
 * - API: GET /api/devices/available.php?start_time=...&duration_days=...&category=PS3|PS4
 * - Request deduplication: availabilityRequest counter (abaikan response lama)
 * - Loading state: loadingAvailability = true, tampil "Checking..."
 * - Error state: availabilityFailed = true, tampil "Unable to check stock"
 * - Stok per device: device_id unik, price per hari, sorted by price asc
 * - Device yang sudah di-cart dikecualikan dari availableUnits()
 *
 * ============================================================
 * ESTIMASI ONGKIR (DELIVERY QUOTE)
 * ============================================================
 * - Dipicu oleh delivery-map.js via CustomEvent "novaps:delivery-quote"
 * - Detail: {shipping_cost, delivery_latitude, delivery_longitude, ...}
 * - Validasi quote: hasValidDeliveryQuote() cek koordinat match & shipping_cost >= 0
 * - Jika SHIPPING_COST_CHANGED error → reset deliveryQuote, minta user pilih lokasi ulang
 *
 * ============================================================
 * VALIDASI CHECKOUT
 * ============================================================
 * Cek berurutan (refreshCheckout):
 * 1. scheduleReady: isScheduleReady() (jadwal valid & tidak berubah)
 * 2. rentalReady: cart.length > 0
 * 3. identityReady: customer.identity_status === "Verified" && identity_doc_uploaded
 * 4. deliveryReady: hasDeliveryPin() + (shippingEnabled ? hasValidDeliveryQuote() : true)
 * 5. paymentReady: QRIS/Cash dipilih, pre-order hanya QRIS
 * Semua harus true → checkout button enabled
 *
 * ============================================================
 * REVALIDASI SEBELUM SUBMIT (resolveItems)
 * ============================================================
 * - Saat submit: snapshot cart → fetchAvailable ulang per (unit, days)
 * - Cek: device_id masih ada di available, price tidak berubah
 * - Jika gagal: error spesifik "tidak lagi tersedia" / "harga berubah" → user hapus & tambah ulang
 * - Race condition handling: availabilityRequest++ membatalkan cek stok lama
 *
 * ============================================================
 * KEAMANAN
 * ============================================================
 * - PHP Session = source of truth (server-side auth)
 * - Semua API: credentials: "same-origin" (HttpOnly cookie)
 * - Validasi client-side HANYA untuk UX, server WAJIB validasi ulang
 * - Price & stock revalidated di resolveItems() sebelum create booking
 * - CSRF protection via SameSite cookie + Same-Origin policy
 * - Identity verification required before checkout (server-enforced)
 */

(function () {
    "use strict";

    // ============================================================
    // KONSTANTA & KONFIGURASI
    // ============================================================
    const API_BASE = "/api";

    // Maksimal durasi rental per item (hari) - mengikuti validasi backend create.php
    const MAX_DAYS = 7;

    // ============================================================
    // DOM ELEMENTS - Form Utama & Error
    // ============================================================
    const form = document.getElementById("order-form");
    const checkout = document.getElementById("checkout");
    const hint = document.getElementById("checkout-hint");
    const formError = document.getElementById("form-error");

    // Guard: jika form tidak ditemukan (bukan halaman order-form), hentikan
    if (!form) return;

    // ============================================================
    // DOM ELEMENTS - Ringkasan Pesanan (Summary)
    // ============================================================
    const summary = document.getElementById("summary");
    const summaryRows = document.getElementById("summary-rows");
    const summaryEmpty = document.getElementById("summary-empty");
    const summaryCount = document.getElementById("summary-count");
    const summarySubtotal = document.getElementById("summary-subtotal");
    const summaryTotal = document.getElementById("summary-total");
    const summaryPaymentMethod = document.getElementById("summary-payment-method");
    const paymentInstructions = document.getElementById("payment-instructions");
    const summaryShippingCost = document.getElementById("summary-shipping-cost");
    const summaryTotalHint = document.getElementById("summary-total-hint");
    const summarySchedule = document.getElementById("summary-schedule");

    // ============================================================
    // DOM ELEMENTS - Pengiriman (Delivery)
    // ============================================================
    const deliveryAddress = document.getElementById("address");
    const deliveryLandmark = document.getElementById("landmark");
    const deliveryLatitude = document.getElementById("delivery-latitude");
    const deliveryLongitude = document.getElementById("delivery-longitude");

    // ============================================================
    // DATA AWAL DARI SSR (Server-Side Rendering)
    // ============================================================
    const initialData = JSON.parse(
        document.getElementById("initial-order-data").textContent
    );

    const customer = initialData.customer;          // Profil customer dari session
    const shippingEnabled = initialData.shipping_enabled === true;  // Fitur ongkir aktif?

    // ============================================================
    // STATE MANAGEMENT (Closure Variables)
    // ============================================================
    let deliveryQuote = null;        // Estimasi ongkir dari delivery-map.js

    // Helper: shortcut getElementById
    const $ = id => document.getElementById(id);

    // Console selection cards
    const consoleCards = Array.from(form.querySelectorAll("[data-console]"));

    // Rental configuration elements
    const selectedConsoleEl = $("selected-console");
    const quantityInput = $("rental-quantity");
    const quantityMinus = $("quantity-minus");
    const quantityPlus = $("quantity-plus");
    const durationInput = $("rental-duration");
    const configHint = $("rental-config-hint");
    const subtotalEl = $("rental-subtotal");
    const addButton = $("add-to-order");

    // Cart elements
    const cartEl = $("rental-cart");
    const cartEmpty = $("cart-empty");
    const cartCount = $("cart-count");
    const cartTotal = $("cart-total");
    const cartTotalWrap = $("cart-total-wrap");
    const cartSchedule = $("cart-schedule");

    // Schedule elements
    const scheduledDate = $("scheduled-date");
    const scheduledTime = $("scheduled-time");
    const scheduleTimeField = $("schedule-time-field");
    const scheduleMode = $("schedule-mode");
    const scheduleHint = $("schedule-hint");

    // Cart state
    const cart = [];                          // Array item rental
    let cartScheduleDate = null;              // Tanggal terkunci saat cart pertama ditambah
    let cartScheduledAt = null;               // scheduledAt terkunci (ISO string atau null)

    // Rental config state
    let selectedConsole = "";                 // "ps3" | "ps4" | ""
    let quantity = 1;                         // Quantity yang akan ditambah
    let submitting = false;                   // Lock saat checkout

    // Availability state
    let loadingAvailability = false;          // Sedang cek stok
    let availabilityRequest = 0;              // Counter untuk deduplication request
    let availabilityFailed = false;           // Flag error cek stok

    // Inventory cache: device tersedia per kategori
    const inventory = {
        ps3: [],
        ps4: []
    };

    // ============================================================
    // FORMATTING HELPERS
    // ============================================================

    /**
     * Format angka ke Rupiah Indonesia (IDR)
     * @param {number} value - Nilai numerik
     * @returns {string} String format Rp x.xxx
     */
    function money(value) {
        return new Intl.NumberFormat("id-ID", {
            style: "currency",
            currency: "IDR",
            maximumFractionDigits: 0
        }).format(Number(value) || 0);
    }

    /**
     * Nama konsol display dari kategori
     * @param {string} category - "ps3" | "ps4"
     * @returns {string} "PlayStation 3" | "PlayStation 4"
     */
    function consoleName(category) {
        return category === "ps3" ? "PlayStation 3" : "PlayStation 4";
    }

    /**
     * Dapatkan waktu saat ini di zona WIB (Asia/Jakarta) format ISO
     * Menggunakan Intl.DateTimeFormat untuk akurasi timezone
     * @returns {string} "YYYY-MM-DDTHH:MM:SS" (WIB, tanpa offset)
     */
    function getCurrentWIB() {
        const parts = new Intl.DateTimeFormat("en-GB", {
            timeZone: "Asia/Jakarta",
            year: "numeric",
            month: "2-digit",
            day: "2-digit",
            hour: "2-digit",
            minute: "2-digit",
            second: "2-digit",
            hourCycle: "h23"
        }).formatToParts(new Date());

        const values = Object.fromEntries(
            parts.map(part => [part.type, part.value])
        );

        return `${values.year}-${values.month}-${values.day}T${values.hour}:${values.minute}:${values.second}`;
    }

    // ============================================================
    // RENTAL SCHEDULE LOGIC
    // ============================================================

    /**
     * Dapatkan tanggal hari ini di WIB (YYYY-MM-DD)
     * @returns {string}
     */
    function getTodayWIB() {
        return getCurrentWIB().slice(0, 10);
    }

    /**
     * Cek apakah tanggal yang dipilih valid
     * - Harus diisi
     * - Harus valid HTML5 (min/max dari server)
     * - Harus >= hari ini (WIB)
     * @returns {boolean}
     */
    function isDateValid() {
        const date = scheduledDate.value;
        const today = getTodayWIB();

        return (
            Boolean(date) &&
            scheduledDate.validity.valid &&
            date >= today &&
            date >= scheduledDate.min &&
            date <= scheduledDate.max
        );
    }

    /**
     * Cek apakah mode pre-order (tanggal > hari ini)
     * @returns {boolean}
     */
    function isPreOrder() {
        return isDateValid() && scheduledDate.value > getTodayWIB();
    }

    /**
     * Dapatkan scheduledAt ISO string untuk pre-order
     * Format: "YYYY-MM-DDTHH:MM:00" (WIB, tidak ada offset)
     * @returns {string|null} null jika bukan pre-order atau waktu tidak valid
     */
    function getScheduledAt() {
        if (!isPreOrder()) return null;

        const date = scheduledDate.value;
        const time = scheduledTime.value;

        // Validasi time ada di dropdown options
        const validTime = Boolean(time) &&
            Array.from(scheduledTime.options).some(option => option.value === time);

        if (!validTime) return null;

        return `${date}T${time}:00`;
    }

    /**
     * Cek apakah jadwal siap (valid & tidak berubah dari cart)
     * - Jika cart tidak kosong: jadwal harus sama dengan cartScheduleDate/cartScheduledAt
     * - Tanggal harus valid
     * - Pre-order: waktu harus dipilih
     * @returns {boolean}
     */
    function isScheduleReady() {
        if (cart.length > 0 && (cartScheduleDate !== scheduledDate.value || cartScheduledAt !== getScheduledAt())) {
            return false;
        }

        if (!isDateValid()) return false;

        return !isPreOrder() || getScheduledAt() !== null;
    }

    /**
     * Dapatkan rental start time untuk API cek ketersediaan
     * - Pre-order: scheduledAt
     * - Rent Now: getCurrentWIB()
     * @returns {string|null} ISO string WIB atau null jika jadwal tidak siap
     */
    function getRentalStartTime() {
        if (!isScheduleReady()) return null;
        return isPreOrder() ? getScheduledAt() : getCurrentWIB();
    }

    // ============================================================
    // SCHEDULE FORMATTING & RENDERING
    // ============================================================

    /**
     * Format label jadwal untuk tampilan
     * @returns {string} Label human-readable
     */
    function formatRentalSchedule() {
        if (!isDateValid()) return "Select a valid delivery date";
        if (!isPreOrder()) return "Rent Now — ASAP";

        const schedule = getScheduledAt();
        if (!schedule) return "Select delivery time";

        const date = new Date(`${schedule}+07:00`);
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
     * Render UI jadwal: disable/enable input, update label & hint
     */
    function renderRentalSchedule() {
        const dateValid = isDateValid();
        const preOrder = isPreOrder();
        const locked = submitting || cart.length > 0;

        scheduledDate.disabled = locked;
        scheduleTimeField.hidden = !preOrder;
        scheduledTime.disabled = !preOrder || locked;
        scheduledTime.required = preOrder;

        if (!dateValid) {
            scheduleMode.textContent = "Select Date";
            scheduleMode.dataset.mode = "invalid";
        } else if (preOrder) {
            scheduleMode.textContent = "Pre-order";
            scheduleMode.dataset.mode = "scheduled";
        } else {
            scheduleMode.textContent = "Rent Now";
            scheduleMode.dataset.mode = "now";
        }

        // Hint text berdasarkan state
        if (!dateValid) {
            scheduleHint.textContent = "Select a valid delivery date. Reload the page if the date has expired.";
        } else if (cart.length > 0 && !isScheduleReady()) {
            scheduleHint.textContent = "Your rental schedule has changed or expired. Remove all rental units and select a new schedule.";
        } else if (cart.length > 0) {
            scheduleHint.textContent = "Remove all rental units to change your schedule.";
        } else if (preOrder && !getScheduledAt()) {
            scheduleHint.textContent = "Select your preferred delivery time.";
        } else if (preOrder) {
            scheduleHint.textContent = "Availability is checked for your selected schedule. QRIS payment is required.";
        } else {
            scheduleHint.textContent = "Same-day rental. Your order will be delivered as soon as possible.";
        }

        // Update label di cart & summary
        const label = formatRentalSchedule();
        cartSchedule.textContent = label;
        summarySchedule.textContent = label;
    }

    /**
     * Handler perubahan jadwal (tanggal/waktu)
     * - Hanya jalan jika tidak submitting & cart kosong
     * - Pre-order: force QRIS payment
     * - Rent Now: clear scheduledTime
     * - Trigger updateAvailability()
     */
    function handleScheduleChange() {
        if (submitting || cart.length > 0) return;

        quantity = 1;

        if (isPreOrder()) {
            // Pre-order hanya support QRIS
            const qrisInput = form.querySelector('input[name="payment_method"][value="QRIS"]');
            if (qrisInput) qrisInput.checked = true;
        } else {
            scheduledTime.value = "";
        }

        showMessage("");
        updateAvailability();
    }

    // ============================================================
    // RENTAL CONFIGURATION (Console, Quantity, Duration)
    // ============================================================

    /**
     * Dapatkan durasi rental dari input (hari)
     * @returns {number}
     */
    function getDuration() {
        return Number(durationInput.value);
    }

    /**
     * Hitung total harga rental (tanpa ongkir)
     * @returns {number}
     */
    function getTotal() {
        return cart.reduce((sum, item) => sum + item.price * item.days, 0);
    }

    // ============================================================
    // AVAILABLE INVENTORY & FETCHING
    // ============================================================

    /**
     * Fetch device tersedia dari API
     * @param {string} category - "ps3" | "ps4"
     * @param {number} days - Durasi rental (hari)
     * @param {string} startTime - ISO string WIB "YYYY-MM-DDTHH:MM:SS"
     * @returns {Promise<Array>} Array device {device_id, price, category}
     */
    async function fetchAvailable(category, days, startTime) {
        const params = new URLSearchParams({
            start_time: startTime,
            duration_days: String(days),
            category: category.toUpperCase()
        });

        const devices = await getAPI(`devices/available.php?${params.toString()}`);

        return devices
            .map(device => ({
                device_id: Number(device.device_id),
                price: Number(device.price_per_day),
                category
            }))
            .filter(device =>
                Number.isInteger(device.device_id) &&
                device.device_id > 0 &&
                Number.isFinite(device.price) &&
                device.price > 0
            )
            .sort((a, b) => a.price - b.price || a.device_id - b.device_id);
    }

    /**
     * Filter device yang belum di-cart (belum dipakai)
     * @param {string} category - "ps3" | "ps4"
     * @returns {Array} Device tersedia
     */
    function availableUnits(category) {
        const usedIds = new Set(cart.map(item => item.device_id));
        return inventory[category].filter(device => !usedIds.has(device.device_id));
    }

    /**
     * Max quantity yang bisa ditambah untuk konsol terpilih
     * @returns {number}
     */
    function maximumQuantity() {
        if (!selectedConsole) return 0;
        return availableUnits(selectedConsole).length;
    }

    /**
     * Device yang akan dipilih untuk quantity saat ini (cheapest first)
     * @returns {Array} Device terpilih
     */
    function selectedDevices() {
        if (!selectedConsole) return [];
        return availableUnits(selectedConsole).slice(0, quantity);
    }

    // ============================================================
    // CONSOLE CARDS RENDERING
    // ============================================================

    /**
     * Render kartu konsol (PS3/PS4) dengan harga & stok
     */
    function renderConsoleCards() {
        consoleCards.forEach(card => {
            const category = card.dataset.console;
            const priceEl = card.querySelector("[data-price]");
            const stockEl = card.querySelector("[data-stock]");

            const available = availableUnits(category);
            const count = available.length;

            // Visual pressed state
            card.setAttribute("aria-pressed", String(category === selectedConsole));
            card.disabled = submitting;

            // Harga: tampilkan harga termurah dari available
            if (priceEl) {
                priceEl.textContent = count > 0 ? money(available[0].price) : "—";
            }

            if (!stockEl) return;

            // Stok display dengan state visual
            if (!isScheduleReady()) {
                stockEl.textContent = "Select schedule";
                stockEl.dataset.state = "loading";
            } else if (loadingAvailability) {
                stockEl.textContent = "Checking...";
            } else if (count === 0) {
                stockEl.textContent = "Out of stock";
                stockEl.dataset.state = "empty";
            } else {
                stockEl.textContent = `${count} available`;
                stockEl.dataset.state = count <= 5 ? "low" : "available";
            }
        });
    }

    // Event listener console card click
    consoleCards.forEach(card => {
        card.addEventListener("click", () => {
            if (submitting) return;
            selectedConsole = card.dataset.console;
            quantity = 1;
            refresh();
        });
    });

    // ============================================================
    // RENTAL CONFIGURATION RENDERING
    // ============================================================

    /**
     * Render konfigurasi rental: console terpilih, quantity, durasi, subtotal
     */
    function renderConfiguration() {
        const maxQuantity = maximumQuantity();
        const days = getDuration();

        // Clamp quantity ke range valid
        if (!loadingAvailability && !availabilityFailed && isScheduleReady() && maxQuantity > 0) {
            quantity = Math.min(Math.max(1, quantity), maxQuantity);
        }

        quantityInput.value = String(quantity);
        selectedConsoleEl.textContent = selectedConsole
            ? consoleName(selectedConsole)
            : "Select a console to continue";

        // Ready state: konsol dipilih + jadwal siap + tidak loading + tidak error + stok > 0
        const ready = Boolean(selectedConsole) &&
            isScheduleReady() &&
            !loadingAvailability &&
            !availabilityFailed &&
            !submitting &&
            maxQuantity > 0;

        quantityMinus.disabled = !ready || quantity <= 1;
        quantityPlus.disabled = !ready || quantity >= maxQuantity;
        durationInput.disabled = submitting;

        const devices = selectedDevices();
        const validDuration = Number.isInteger(days) && days >= 1 && days <= MAX_DAYS;
        const canAdd = ready && validDuration && devices.length === quantity;

        const subtotal = canAdd
            ? devices.reduce((sum, device) => sum + device.price * days, 0)
            : 0;

        subtotalEl.textContent = money(subtotal);
        addButton.disabled = !canAdd;

        // Config hint
        if (!isScheduleReady()) {
            configHint.textContent = "Select your delivery date and time first.";
        } else if (loadingAvailability) {
            configHint.textContent = "Checking available units...";
        } else if (availabilityFailed) {
            configHint.textContent = "Unable to check stock. Please try again.";
        } else if (maxQuantity === 0) {
            configHint.textContent = "No units are available for this rental duration.";
        } else {
            configHint.textContent = `${maxQuantity} ${maxQuantity === 1 ? "unit" : "units"} available to add`;
        }
    }

    // Quantity buttons
    quantityMinus.addEventListener("click", () => {
        if (submitting || quantityMinus.disabled) return;
        quantity = Math.max(1, quantity - 1);
        renderConfiguration();
    });

    quantityPlus.addEventListener("click", () => {
        if (submitting || quantityPlus.disabled) return;
        quantity = Math.min(quantity + 1, maximumQuantity());
        renderConfiguration();
    });

    durationInput.addEventListener("change", () => {
        if (submitting) return;
        updateAvailability();
    });

    scheduledDate.addEventListener("change", handleScheduleChange);
    scheduledTime.addEventListener("change", handleScheduleChange);

    // ============================================================
    // ADD TO CART
    // ============================================================

    addButton.addEventListener("click", () => {
        if (submitting || addButton.disabled || loadingAvailability || !isScheduleReady() || availabilityFailed) return;

        const days = getDuration();
        const devices = selectedDevices();

        // Validasi final
        if (!Number.isInteger(days) || days < 1 || days > MAX_DAYS || quantity < 1 || devices.length !== quantity) return;

        // Simpan jadwal saat item pertama ditambah
        if (cart.length === 0) {
            cartScheduleDate = scheduledDate.value;
            cartScheduledAt = getScheduledAt();
        }

        // Tambahkan setiap device ke cart
        for (const device of devices) {
            cart.push({
                device_id: device.device_id,
                unit: selectedConsole,
                days,
                price: device.price
            });
        }

        quantity = 1;
        showMessage("");
        renderCart();
        refresh();
    });

    // ============================================================
    // CART GROUPING & RENDERING
    // ============================================================

    /**
     * Group cart items by (unit, days, price) untuk tampilan compact
     * @returns {Array} Grouped items {unit, days, price, quantity, deviceIds[], total}
     */
    function groupCartItems() {
        const groups = new Map();

        for (const item of cart) {
            const key = JSON.stringify([item.unit, item.days, item.price]);
            if (!groups.has(key)) {
                groups.set(key, {
                    unit: item.unit,
                    days: item.days,
                    price: item.price,
                    quantity: 0,
                    deviceIds: [],
                    total: 0
                });
            }
            const group = groups.get(key);
            group.quantity++;
            group.deviceIds.push(item.device_id);
            group.total += item.price * item.days;
        }
        return Array.from(groups.values());
    }

    /**
     * Buat DOM element untuk satu grup cart item
     * @param {Object} item - Grouped item
     * @returns {HTMLElement}
     */
    function createCartItem(item) {
        const row = document.createElement("div");
        row.className = "novaps-cart-item";

        const icon = document.createElement("div");
        icon.className = "novaps-cart-icon";
        icon.textContent = item.unit.toUpperCase();

        const details = document.createElement("div");
        details.className = "novaps-cart-details";

        const header = document.createElement("div");
        header.className = "flex items-start justify-between gap-3";

        const name = document.createElement("strong");
        name.textContent = consoleName(item.unit);

        const quantityBadge = document.createElement("span");
        quantityBadge.className = "inline-flex items-center rounded-full bg-indigo-50 px-2.5 py-1 text-xs font-semibold text-indigo-700 whitespace-nowrap";
        quantityBadge.textContent = `${item.quantity} ${item.quantity === 1 ? "unit" : "units"}`;

        header.append(name, quantityBadge);

        const duration = document.createElement("p");
        duration.textContent = `${item.days} ${item.days === 1 ? "day" : "days"}`;

        const dailyPrice = document.createElement("p");
        dailyPrice.textContent = `${money(item.price)}/unit/day`;

        details.append(header, duration, dailyPrice);

        const price = document.createElement("strong");
        price.className = "novaps-cart-price";
        price.textContent = money(item.total);

        const remove = document.createElement("button");
        remove.type = "button";
        remove.className = "novaps-cart-remove";
        remove.disabled = submitting;
        remove.setAttribute("aria-label", `Remove all ${item.quantity} ${consoleName(item.unit)} units in this group`);
        remove.title = "Remove group";
        remove.innerHTML = `
            <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M3 6h18M8 6V4h8v2"/>
                <path d="M6 6l1 14h10l1-14"/>
                <path d="M10 11v5M14 11v5"/>
            </svg>
        `;

        remove.addEventListener("click", () => {
            if (submitting) return;
            const deviceIds = new Set(item.deviceIds);
            for (let i = cart.length - 1; i >= 0; i--) {
                if (deviceIds.has(cart[i].device_id)) cart.splice(i, 1);
            }
            quantity = 1;
            renderCart();
            refresh();
            updateAvailability();
        });

        row.append(icon, details, price, remove);
        return row;
    }

    /**
     * Render seluruh keranjang
     */
    function renderCart() {
        cartEl.replaceChildren();
        for (const item of groupCartItems()) {
            cartEl.appendChild(createCartItem(item));
        }

        cartCount.textContent = `${cart.length} ${cart.length === 1 ? "unit" : "units"}`;
        cartEmpty.hidden = cart.length > 0;
        cartTotalWrap.hidden = cart.length === 0;
        cartTotal.textContent = money(getTotal());
    }

    // ============================================================
    // ORDER SUMMARY (RINGKASAN PESANAN)
    // ============================================================

    /**
     * Dapatkan payment method yang dipilih
     * @returns {string} "QRIS" | "Cash" | ""
     */
    function getPaymentMethod() {
        return form.querySelector('input[name="payment_method"]:checked')?.value || "";
    }

    /**
     * Buat DOM element untuk summary item
     */
    function createSummaryItem(item) {
        const row = document.createElement("div");
        row.className = "novaps-summary-item";

        const icon = document.createElement("div");
        icon.className = "novaps-summary-item-icon";
        icon.textContent = item.unit.toUpperCase();

        const details = document.createElement("div");
        details.className = "novaps-summary-item-details";

        const header = document.createElement("div");
        header.className = "flex items-start justify-between gap-3";

        const name = document.createElement("strong");
        name.textContent = consoleName(item.unit);

        const quantityBadge = document.createElement("span");
        quantityBadge.className = "inline-flex items-center rounded-full bg-indigo-50 px-2.5 py-1 text-xs font-semibold text-indigo-700 whitespace-nowrap";
        quantityBadge.textContent = `${item.quantity} ${item.quantity === 1 ? "unit" : "units"}`;

        header.append(name, quantityBadge);

        const description = document.createElement("p");
        description.textContent = `${item.days} ${item.days === 1 ? "day" : "days"} · ${money(item.price)}/unit/day`;

        details.append(header, description);

        const price = document.createElement("strong");
        price.className = "novaps-summary-item-price";
        price.textContent = money(item.total);

        row.append(icon, details, price);
        return row;
    }

    /**
     * Render instruksi pembayaran berdasarkan method
     */
    function renderPaymentInstructions() {
        const method = getPaymentMethod();
        summaryPaymentMethod.textContent = method || "—";

        if (method === "QRIS") {
            paymentInstructions.textContent = isPreOrder()
                ? "Complete your QRIS payment to reserve your selected rental schedule."
                : "You will be redirected to the QRIS payment page after checkout. Upload your payment proof before the payment deadline.";
        } else if (method === "Cash") {
            paymentInstructions.textContent = "Complete your booking and pay directly to NovaPS staff. Your order will be processed after payment confirmation.";
        } else {
            paymentInstructions.textContent = "Select a payment method to continue.";
        }

        // Update checkout button text
        if (!submitting) {
            checkout.textContent = method === "QRIS" ? "Proceed to Payment"
                : method === "Cash" ? "Confirm Booking" : "Checkout";
        }
    }

    /**
     * Render ringkasan pesanan (summary panel)
     */
    function renderSummary() {
        summary.hidden = false;
        summaryRows.replaceChildren();
        summaryEmpty.hidden = cart.length > 0;
        summaryCount.textContent = `${cart.length} ${cart.length === 1 ? "unit" : "units"}`;

        for (const item of groupCartItems()) {
            summaryRows.appendChild(createSummaryItem(item));
        }

        const rentalSubtotal = getTotal();
        summarySubtotal.textContent = money(rentalSubtotal);

        if (!shippingEnabled) {
            summaryShippingCost.textContent = "Not applied";
            summaryTotal.textContent = money(rentalSubtotal);
            summaryTotalHint.textContent = "Shipping estimates are not charged yet.";
        } else if (hasValidDeliveryQuote()) {
            const shippingCost = deliveryQuote.shipping_cost;
            summaryShippingCost.textContent = money(shippingCost);
            summaryTotal.textContent = money(rentalSubtotal + shippingCost);
            summaryTotalHint.textContent = "Rental and shipping costs included.";
        } else {
            summaryShippingCost.textContent = "Pending";
            summaryTotal.textContent = "—";
            summaryTotalHint.textContent = "Select a delivery location to calculate the total.";
        }

        renderPaymentInstructions();
    }

    // ============================================================
    // DELIVERY & CHECKOUT VALIDATION
    // ============================================================

    /**
     * Cek apakah koordinat delivery valid (pin dipilih di peta)
     * @returns {boolean}
     */
    function hasDeliveryPin() {
        const latitude = deliveryLatitude.value;
        const longitude = deliveryLongitude.value;
        if (latitude === "" || longitude === "") return false;
        const lat = Number(latitude), lng = Number(longitude);
        return Number.isFinite(lat) && Number.isFinite(lng) && lat >= -90 && lat <= 90 && lng >= -180 && lng <= 180;
    }

    /**
     * Cek apakah delivery quote valid & match koordinat
     * @returns {boolean}
     */
    function hasValidDeliveryQuote() {
        if (!hasDeliveryPin() || !deliveryQuote) return false;
        return Number.isInteger(deliveryQuote.shipping_cost) &&
            deliveryQuote.shipping_cost >= 0 &&
            Number(deliveryQuote.delivery_latitude) === Number(deliveryLatitude.value) &&
            Number(deliveryQuote.delivery_longitude) === Number(deliveryLongitude.value);
    }

    /**
     * Cek apakah delivery siap untuk checkout
     * @returns {boolean}
     */
    function isDeliveryReady() {
        if (!hasDeliveryPin()) return false;
        if (!shippingEnabled) return true;
        return deliveryAddress.value.trim() !== "" && hasValidDeliveryQuote();
    }

    /**
     * Update status card delivery (UI)
     */
    function updateDeliveryStatus() {
        const statusCard = document.getElementById("delivery-status-card");
        const statusTitle = document.getElementById("delivery-status-title");
        const clearPinButton = document.getElementById("clear-delivery-pin");
        if (!statusCard || !statusTitle) return;

        const hasPin = hasDeliveryPin();
        statusCard.dataset.state = hasPin ? "selected" : "required";
        statusTitle.textContent = hasPin ? "Location Selected" : "Location Required";
        if (clearPinButton) clearPinButton.disabled = !hasPin;
    }

    /**
     * Set checkout requirement badge (Completed/Required)
     */
    function setCheckoutRequirement(id, ready) {
        const element = document.getElementById(id);
        if (!element) return;
        element.dataset.ready = String(Boolean(ready));
        const state = element.querySelector(".novaps-check-state");
        if (state) state.textContent = ready ? "Completed" : "Required";
    }

    /**
     * Cek apakah identitas customer siap (verified + uploaded)
     * @returns {boolean}
     */
    function isIdentityReady() {
        return customer.identity_status === 'Verified' &&
            customer.identity_doc_uploaded === true &&
            Boolean(customer.identity_doc_type);
    }

    /**
     * Pesan requirement identitas berdasarkan status
     * @returns {string}
     */
    function getIdentityRequirementMessage() {
        switch (customer.identity_status) {
            case "Pending": return "Please wait for admin identity verification before checkout.";
            case "Rejected": return "Your identity was rejected. Update your identity document in My Profile.";
            case "Verified": return "Complete your identity document in My Profile.";
            default: return "Upload your identity document in My Profile before checkout.";
        }
    }

    /**
     * Refresh seluruh validasi checkout & update UI
     */
    function refreshCheckout() {
        const rentalReady = cart.length > 0;
        const identityReady = isIdentityReady();
        const deliveryReady = isDeliveryReady();
        const method = getPaymentMethod();
        const scheduleReady = isScheduleReady();
        const paymentReady = ["QRIS", "Cash"].includes(method) && (!isPreOrder() || method === "QRIS");

        setCheckoutRequirement("check-rental", rentalReady);
        setCheckoutRequirement("check-identity", identityReady);

        const identityCheckState = document.querySelector("#check-identity .novaps-check-state");
        if (identityCheckState) {
            identityCheckState.textContent = identityReady ? "Verified"
                : customer.identity_status === "Pending" ? "Pending Verification"
                : customer.identity_status === "Rejected" ? "Rejected" : "Required";
        }

        setCheckoutRequirement("check-delivery", deliveryReady);

        const valid = !submitting && scheduleReady && rentalReady && identityReady && deliveryReady && paymentReady;
        checkout.disabled = !valid;
        checkout.setAttribute("aria-busy", String(submitting));

        // Disable payment method change saat submitting atau pre-order + Cash
        form.querySelectorAll('input[name="payment_method"]').forEach(input => {
            input.disabled = submitting || (isPreOrder() && input.value === "Cash");
        });

        // Hint text prioritas
        if (submitting) {
            hint.textContent = "Processing your booking. Please do not close this page.";
        } else if (!scheduleReady) {
            hint.textContent = "Select your delivery date and time.";
        } else if (!rentalReady) {
            hint.textContent = "Add at least one rental unit to your order.";
        } else if (!identityReady) {
            hint.textContent = getIdentityRequirementMessage();
        } else if (!deliveryReady) {
            if (!hasDeliveryPin()) {
                hint.textContent = "Select your delivery destination on the map.";
            } else if (deliveryAddress.value.trim() === "") {
                hint.textContent = "Complete your delivery address.";
            } else {
                hint.textContent = "Wait for the shipping estimate or retry the calculation.";
            }
        } else if (!paymentReady) {
            hint.textContent = "Choose your preferred payment method.";
        } else {
            hint.textContent = isPreOrder()
                ? "Your reservation is ready for checkout."
                : "Your order is ready for immediate rental.";
        }
    }

    // ============================================================
    // MASTER REFRESH (Render Semua UI)
    // ============================================================
    function refresh() {
        renderRentalSchedule();
        renderConsoleCards();
        renderConfiguration();
        renderSummary();
        updateDeliveryStatus();
        refreshCheckout();
    }

    // Event listeners untuk delivery address/landmark/koordinat
    deliveryAddress.addEventListener("input", refresh);
    deliveryLandmark.addEventListener("input", refresh);
    deliveryLatitude.addEventListener("change", refresh);
    deliveryLongitude.addEventListener("change", refresh);

    // Listen delivery quote dari delivery-map.js
    document.addEventListener("novaps:delivery-quote", event => {
        deliveryQuote = event.detail?.quote ?? null;
        renderSummary();
        refreshCheckout();
    });

    // Payment method change
    form.querySelectorAll('input[name="payment_method"]').forEach(input => {
        input.addEventListener("change", () => {
            if (submitting) return;
            renderPaymentInstructions();
            refreshCheckout();
        });
    });

    // ============================================================
    // ERROR HELPER
    // ============================================================
    function showMessage(message) {
        formError.textContent = message;
        formError.style.whiteSpace = "pre-line";
    }

    // ============================================================
    // API HELPERS
    // ============================================================

    /**
     * GET request ke API dengan error handling
     * @param {string} path - Path relatif dari API_BASE
     * @returns {Promise<any>} Response data
     */
    async function getAPI(path) {
        const response = await fetch(`${API_BASE}/${path}`, {
            credentials: "same-origin",
            cache: "no-store"
        });
        const result = await response.json();
        if (!response.ok || result.success !== true) {
            throw new Error(result.message || "Gagal mengambil data.");
        }
        return result.data;
    }

    /**
     * POST request ke API dengan JSON body
     * @param {string} path - Path relatif dari API_BASE
     * @param {Object} body - Request body
     * @returns {Promise<any>} Response data
     */
    async function postAPI(path, body) {
        const response = await fetch(`${API_BASE}/${path}`, {
            method: "POST",
            credentials: "same-origin",
            headers: { "Content-Type": "application/json" },
            body: JSON.stringify(body)
        });
        const result = await response.json();
        if (!response.ok || result.success !== true) {
            const error = new Error(result.message || "Checkout gagal.");
            error.code = result.code || null;
            error.data = result.data || null;
            throw error;
        }
        return result.data;
    }

    // ============================================================
    // AVAILABILITY REFRESH (Real-time Stock Check)
    // ============================================================

    /**
     * Update ketersediaan stok dari server
     * - Deduplication via availabilityRequest counter
     * - Parallel fetch PS3 & PS4
     * - Update inventory cache & render
     */
    async function updateAvailability() {
        if (submitting) return;

        const requestId = ++availabilityRequest;
        const days = getDuration();
        const startTime = getRentalStartTime();

        if (!isScheduleReady() || !startTime) {
            inventory.ps3 = [];
            inventory.ps4 = [];
            loadingAvailability = false;
            availabilityFailed = false;
            refresh();
            return;
        }

        loadingAvailability = true;
        availabilityFailed = false;
        refresh();

        try {
            const [ps3, ps4] = await Promise.all([
                fetchAvailable("ps3", days, startTime),
                fetchAvailable("ps4", days, startTime)
            ]);

            // Abaikan response jika sudah ada request baru
            if (requestId !== availabilityRequest) return;

            inventory.ps3 = ps3;
            inventory.ps4 = ps4;

        } catch (error) {
            if (requestId !== availabilityRequest) return;
            inventory.ps3 = [];
            inventory.ps4 = [];
            availabilityFailed = true;
            console.error("Availability check failed:", error);
        } finally {
            if (requestId === availabilityRequest) {
                loadingAvailability = false;
                refresh();
            }
        }
    }

    // ============================================================
    // REVALIDASI ITEM SEBELUM CHECKOUT (resolveItems)
    // ============================================================

    /**
     * Revalidasi stok & harga item cart sebelum submit booking
     * - Fetch ulang available per (unit, days) combination
     * - Cek device_id masih ada & price tidak berubah
     * @param {string} startTime - Rental start time ISO
     * @param {Array} snapshot - Cart snapshot [{device_id, unit, days, price}]
     * @returns {Promise<Array>} Items untuk API create booking
     */
    async function resolveItems(startTime, snapshot) {
        const cache = new Map();
        const result = [];

        for (const item of snapshot) {
            const key = `${item.unit}:${item.days}`;
            if (!cache.has(key)) {
                cache.set(key, await fetchAvailable(item.unit, item.days, startTime));
            }
            const devices = cache.get(key);
            const device = devices.find(c => c.device_id === item.device_id);

            if (!device) {
                throw new Error(`${consoleName(item.unit)} tidak lagi tersedia. Hapus unit tersebut dan tambahkan kembali.`);
            }
            if (device.price !== item.price) {
                throw new Error(`Harga ${consoleName(item.unit)} telah berubah. Hapus unit tersebut dan tambahkan kembali.`);
            }
            result.push({
                device_id: item.device_id,
                duration_days: item.days,
                expected_price_per_day: item.price
            });
        }
        return result;
    }

    // ============================================================
    // SUBMIT BOOKING (CHECKOUT)
    // ============================================================

    form.addEventListener("submit", async event => {
        event.preventDefault();
        if (submitting) return;

        showMessage("");

        // Validasi identitas
        if (!isIdentityReady()) {
            showMessage(getIdentityRequirementMessage());
            return;
        }

        if (checkout.disabled) return;

        // Snapshot cart untuk revalidasi
        const snapshot = cart.map(item => ({ ...item }));
        const scheduledAt = getScheduledAt();
        const rentalStartTime = getRentalStartTime();
        const paymentMethod = form.querySelector('input[name="payment_method"]:checked')?.value;

        // Validasi final lengkap
        if (!isScheduleReady() || !rentalStartTime || !isDeliveryReady() ||
            !["QRIS", "Cash"].includes(paymentMethod) ||
            (isPreOrder() && paymentMethod !== "QRIS") ||
            snapshot.length === 0) {
            showMessage("Lengkapi data pemesanan terlebih dahulu.");
            return;
        }

        // Build payload booking
        const payload = {
            scheduled_at: scheduledAt,
            payment_method: paymentMethod,
            delivery_mode: "map",
            delivery_address: deliveryAddress.value.trim(),
            delivery_landmark: deliveryLandmark.value.trim(),
            delivery_latitude: Number(deliveryLatitude.value),
            delivery_longitude: Number(deliveryLongitude.value),
            expected_shipping_cost: shippingEnabled ? deliveryQuote.shipping_cost : 0,
            additional_notes: $("notes").value.trim()
        };

        submitting = true;
        availabilityRequest++; // Batalkan cek stok lama
        loadingAvailability = false;
        checkout.textContent = "Creating booking...";
        renderCart();
        refresh();

        try {
            // Revalidasi stok & harga
            const items = await resolveItems(rentalStartTime, snapshot);

            // Submit booking
            const booking = await postAPI("bookings/create.php", { ...payload, items });

            const bookingCode = encodeURIComponent(booking.booking_code);
            checkout.textContent = "Redirecting...";

            if (paymentMethod === "QRIS") {
                window.location.replace(`/pages/payment.php?order=${bookingCode}`);
            } else {
                window.location.replace(`/pages/receipt.php?order=${bookingCode}`);
            }

        } catch (error) {
            console.error("Checkout error:", error);

            if (error.code === "SHIPPING_COST_CHANGED") {
                deliveryQuote = null;
                showMessage(
                    "Shipping cost has changed. " +
                    "Please select your delivery location again " +
                    "and review the updated total."
                );
                const retryButton = document.getElementById("retry-delivery-quote");
                if (retryButton) retryButton.hidden = false;
            } else {
                showMessage(error.message);
            }

            submitting = false;
            renderCart();
            refresh();
            updateAvailability();
        }
    });

    // ============================================================
    // INITIALIZATION
    // ============================================================

    // Pre-select console dari query parameter ?unit=ps3|ps4
    const wanted = new URLSearchParams(window.location.search).get("unit");
    if (wanted === "ps3" || wanted === "ps4") selectedConsole = wanted;

    renderCart();
    refresh();
    updateAvailability();

    // Refresh availability saat tab visible (bfcache handling)
    document.addEventListener("visibilitychange", () => {
        if (!document.hidden && !submitting) updateAvailability();
    });

    // Auto-refresh availability tiap 15 detik saat visible
    setInterval(() => {
        if (!document.hidden && !submitting && !loadingAvailability) updateAvailability();
    }, 15000);

})();