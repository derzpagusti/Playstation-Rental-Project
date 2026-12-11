/**
 * NovaPS - Homepage Logic (index.js)
 *
 * Logika halaman utama (homepage): Live stock update, modal login/unpaid order,
 * tombol Order Now / Choose & Rent dengan proteksi autentikasi.
 * Integrasi: session.js (auth state), api.js (API calls), popup.js (notifikasi).
 *
 * @module pages/index
 * @version 1.0.0
 * @requires NovaPS namespace (session.js)
 * @requires NovaPS.api (api.js)
 * @requires Popup (popup.js)
 *
 * ============================================================
 * KOMPONEN UTAMA
 * ============================================================
 * 1. Modal System: loginModal, unpaidModal (accessible, focus trap, ESC close)
 * 2. Live Stock: Auto-refresh stok PS3/PS4 setiap 15 detik
 * 3. Auth Protection: Cek session sebelum navigasi ke order form
 * 4. Unpaid Order Demo: Popup otomatis untuk order belum bayar
 * 5. Auth Change Listener: Tutup modal saat logout/session expired
 *
 * ============================================================
 * MODAL SYSTEM (createModal factory)
 * ============================================================
 * Factory function yang membuat object modal dengan method:
 * - isOpen(): boolean - cek apakah modal terbuka (data-open attribute)
 * - open(): buka modal, trap focus, prevent body scroll
 * - close(): tutup modal, restore focus, allow body scroll
 *
 * Accessibility:
 * - data-open attribute untuk state
 * - aria-hidden="true/false" untuk screen reader
 * - Focus management: simpan lastFocus, restore saat close
 * - Focus first focusable element (default: <a>) saat open
 * - ESC key listener global untuk close semua modal
 * - Click backdrop (element itself) atau [data-close] untuk close
 *
 * ============================================================
 * LIVE STOCK UPDATE
 * ============================================================
 * - Fungsi: updateStock() → GET /api/devices/list.php via NovaPS.api.get()
 * - Render: renderUnits(devices) → update DOM [data-stock="ps3/ps4"], [data-price="ps3/ps4"]
 * - Stok dihitung: device.status === "Available" && !device.is_rented
 * - Warna stok: Hijau (>5), Orange (1-5), Merah (0)
 * - Harga: terendah dari unit tersedia, prefix "From " jika harga bervariasi
 * - Auto-refresh: setInterval 15 detik, visibilitychange, pageshow (bfcache)
 * - Loading guard: loadingUnits flag mencegah request bersamaan
 *
 * ============================================================
 * UNPAID ORDER POPUP (Demo)
 * ============================================================
 * - showUnpaid(order): tampilkan modal dengan info order + countdown timer
 * - Countdown: performance.now() based, update tiap detik via setInterval
 * - Payment link: /pages/payment.php?order={booking_code}
 * - Auto-close saat deadline (seconds_left = 0) → cek unpaid baru
 * - getUnpaidBooking(): GET /api/me/unpaid-booking.php
 *
 * ============================================================
 * AUTHENTICATION FLOW (Order Now / Choose & Rent)
 * ============================================================
 * Selector: [data-order] pada tombol/link order
 * Flow click:
 * 1. event.preventDefault() (navigasi async)
 * 2. checkCustomerSession() → await NovaPS.authReady, lalu NovaPS.refreshSession()
 * 3. Jika error status → Popup.error connection error
 * 4. Jika guest → loginModal.open()
 * 5. Jika authenticated → cek unpaid booking via getUnpaidBooking()
 * 6. Ada unpaid → showUnpaid() (block navigasi)
 * 7. Tidak ada unpaid → window.location.assign(destination)
 *
 * ============================================================
 * AUTO CHECK UNPAID ON HOME
 * ============================================================
 * - checkUnpaidOnHome(): dijalankan saat load + pageshow (bfcache)
 * - Hanya jika authenticated (NovaPS.isLoggedIn())
 * - Cek unpaid booking, tampilkan modal jika ada
 *
 * ============================================================
 * AUTH CHANGE LISTENER
 * ============================================================
 * - Listen event "novaps:authchange" dari session.js
 * - Jika authenticated=false (logout/expired):
 *   - Close unpaidModal
 *   - Clear unpaidTimer interval
 *
 * ============================================================
 * KEAMANAN & PERFORMA
 * ============================================================
 * - Semua API calls via NovaPS.api.get() (credentials: same-origin)
 * - Loading guards mencegah request duplicate
 * - bfcache support: pageshow event.persisted → refresh data
 * - Visibility API: hanya refresh saat tab visible
 * - Modal focus management untuk accessibility (WCAG)
 */

(() => {
    "use strict";

    // ============================================================
    // MODAL FACTORY
    // ============================================================
    /**
     * Factory function untuk membuat modal accessible
     * @param {HTMLElement} element - Modal element (dengan data-open attribute)
     * @param {string} focusSelector - Selector element yang difokuskan saat open (default: "a")
     * @returns {Object} Modal controller {isOpen, open, close}
     */
    function createModal(element, focusSelector = "a") {
        let lastFocus = null; // Simpan element yang terakhir difokuskan sebelum modal dibuka

        return {
            /**
             * Cek apakah modal sedang terbuka
             * @returns {boolean}
             */
            isOpen() {
                return Boolean(element?.hasAttribute("data-open"));
            },

            /**
             * Buka modal dengan focus management
             */
            open() {
                if (!element) return;

                // Simpan focus saat ini untuk restore nanti
                lastFocus = document.activeElement;

                // Set state attributes
                element.setAttribute("data-open", "");
                element.setAttribute("aria-hidden", "false");

                // Prevent body scroll
                document.body.classList.add("overflow-hidden");

                // Focus management: focus first focusable element setelah animasi
                setTimeout(() => {
                    element.querySelector(focusSelector)?.focus();
                }, 50);
            },

            /**
             * Tutup modal dan restore focus
             */
            close() {
                if (!element?.hasAttribute("data-open")) return;

                // Hapus state attributes
                element.removeAttribute("data-open");
                element.setAttribute("aria-hidden", "true");

                // Allow body scroll
                document.body.classList.remove("overflow-hidden");

                // Restore focus ke element sebelumnya
                lastFocus?.focus();
            }
        };
    }

    // ============================================================
    // MODAL INSTANCES
    // ============================================================
    const loginElement = document.getElementById("loginModal");
    const unpaidElement = document.getElementById("unpaidModal");

    const loginModal = createModal(loginElement);
    const unpaidModal = createModal(unpaidElement);

    // ============================================================
    // MODAL EVENT BINDINGS (Backdrop click & Close button)
    // ============================================================
    [
        [loginElement, loginModal],
        [unpaidElement, unpaidModal]
    ].forEach(([element, modal]) => {
        if (!element) return;

        // Click pada backdrop (element itself) atau tombol [data-close] → close modal
        element.addEventListener("click", event => {
            if (
                event.target === element ||              // Click backdrop
                event.target.hasAttribute("data-close")  // Click close button
            ) {
                modal.close();
            }
        });
    });

    // ============================================================
    // GLOBAL ESC KEY HANDLER
    // ============================================================
    document.addEventListener("keydown", event => {
        if (event.key === "Escape") {
            loginModal.close();
            unpaidModal.close();
        }
    });

    // ============================================================
    // LIVE STOCK: FORMATTING & RENDERING
    // ============================================================
    const unitMessage = document.getElementById("unitsMessage");

    // Formatter Rupiah (tanpa desimal)
    const rupiah = new Intl.NumberFormat("id-ID", {
        minimumFractionDigits: 0,
        maximumFractionDigits: 0
    });

    let loadingUnits = false; // Guard mencegah request bersamaan

    /**
     * Render stok & harga ke DOM
     * @param {Array<Object>} devices - Array device dari API
     */
    function renderUnits(devices) {
        // Loop kategori PS3 dan PS4
        for (const category of ["PS3", "PS4"]) {
            const key = category.toLowerCase(); // "ps3" / "ps4"

            // Filter device per kategori
            const units = devices.filter(
                device => device.category === category
            );

            // Hitung yang available (status Available & tidak disewa)
            const availableCount = units.filter(
                device =>
                    device.status === "Available" &&
                    !device.is_rented
            ).length;

            // DOM elements untuk stok & harga
            const stockElement = document.querySelector(`[data-stock="${key}"]`);
            const priceElement = document.querySelector(`[data-price="${key}"]`);

            // Update stok dengan warna kondisional
            if (stockElement) {
                stockElement.textContent = `Available now: ${availableCount}`;

                // Warna berdasarkan jumlah stok
                if (availableCount === 0) {
                    stockElement.style.color = "#dc2626"; // red-600
                } else if (availableCount <= 5) {
                    stockElement.style.color = "#f97316"; // orange-500
                } else {
                    stockElement.style.color = "#16a34a"; // green-600
                }
            }

            // Update harga (terendah dari unit tersedia)
            if (!priceElement) continue;

            if (units.length === 0) {
                priceElement.textContent = "—";
                continue;
            }

            // Ambil semua harga
            const prices = units.map(
                device => Number(device.price_per_day)
            );

            const lowestPrice = Math.min(...prices);
            const differentPrices = prices.some(price => price !== lowestPrice);

            // Format: "From RpXXXXX" jika harga bervariasi, else "RpXXXXX"
            priceElement.textContent =
                (differentPrices ? "From " : "") +
                "Rp" + rupiah.format(lowestPrice);
        }
    }

    // ============================================================
    // LIVE STOCK: UPDATE FUNCTION
    // ============================================================
    /**
     * Ambil data device terbaru dari API dan render ke UI
     */
    async function updateStock() {
        // Guard: sudah loading atau tab hidden
        if (loadingUnits || document.hidden) {
            return;
        }

        loadingUnits = true;

        try {
            // Fetch via NovaPS.api.get (credentials: same-origin, cache: no-store)
            const devices = await NovaPS.api.get("devices/list.php");

            // Validasi response format
            if (!Array.isArray(devices)) {
                throw new Error("Format daftar device tidak sesuai.");
            }

            // Render ke UI
            renderUnits(devices);

            // Update message jika kosong
            if (unitMessage) {
                unitMessage.textContent =
                    devices.length === 0
                        ? "No units are listed yet."
                        : "";
            }

        } catch (error) {
            // Error handling: tampilkan pesan, log ke console
            if (unitMessage) {
                unitMessage.textContent =
                    "Unable to refresh units. Displayed data may be outdated.";
            }

            console.error("Failed to update units:", error);

        } finally {
            // Selalu reset loading guard
            loadingUnits = false;
        }
    }

    // ============================================================
    // UNPAID ORDER POPUP
    // ============================================================
    let unpaidTimer = null; // Interval ID untuk countdown

    /**
     * Tampilkan modal unpaid order dengan countdown timer
     * @param {Object} order - Data order dari API {booking_code, total_cost, payment: {seconds_left}}
     */
    function showUnpaid(order) {
        if (!order || !unpaidElement) return;

        const payLink = document.getElementById("unpaidPay");
        const info = document.getElementById("unpaidInfo");
        const countdown = document.getElementById("unpaidCountdown");

        if (!payLink || !info || !countdown) return;

        // Set payment link
        payLink.href = "/pages/payment.php?order=" + encodeURIComponent(order.booking_code);

        // Set info text
        info.textContent = `${order.booking_code} · Rp${rupiah.format(order.total_cost)}`;

        // Countdown setup
        const hasDeadline = order.payment.seconds_left !== null;
        const initialSeconds = Number(order.payment.seconds_left);
        const startedAt = performance.now(); // High-res timestamp untuk akurasi

        // Clear timer sebelumnya
        clearInterval(unpaidTimer);

        /**
         * Update countdown display tiap detik
         */
        function tick() {
            if (!hasDeadline) {
                countdown.textContent = "--:--";
                return;
            }

            // Hitung elapsed time dari performance.now() (lebih akurat dari Date.now)
            const elapsed = Math.floor((performance.now() - startedAt) / 1000);
            const remaining = Math.max(0, initialSeconds - elapsed);

            // Format MM:SS
            countdown.textContent =
                String(Math.floor(remaining / 60)).padStart(2, "0") +
                ":" +
                String(remaining % 60).padStart(2, "0");

            // Deadline reached
            if (remaining === 0) {
                clearInterval(unpaidTimer);
                unpaidTimer = null;

                unpaidModal.close();

                // Cek apakah ada unpaid booking baru
                getUnpaidBooking()
                    .then(current => {
                        if (current) showUnpaid(current);
                        updateStock(); // Refresh stock juga
                    })
                    .catch(console.error);
            }
        }

        // Buka modal & mulai countdown
        unpaidModal.open();

        if (hasDeadline) {
            unpaidTimer = setInterval(tick, 1000);
        }

        // Initial tick
        tick();
    }

    // ============================================================
    // AUTHENTICATION HELPERS
    // ============================================================
    /**
     * Cek session customer: tunggu authReady lalu refreshSession
     * @returns {Promise<boolean>} True jika authenticated
     */
    async function checkCustomerSession() {
        // Tunggu proses pemeriksaan awal selesai (dari session.js)
        await NovaPS.authReady;

        // Periksa lagi sebelum navigasi agar session yang sudah expired tidak dianggap aktif
        return NovaPS.refreshSession();
    }

    /**
     * Ambil data unpaid booking customer
     * @returns {Promise<Object|null>}
     */
    async function getUnpaidBooking() {
        return NovaPS.api.get("me/unpaid-booking.php");
    }

    // ============================================================
    // ORDER NOW / CHOOSE & RENT BUTTON HANDLERS
    // ============================================================
    document.querySelectorAll("[data-order]").forEach(element => {
        let processing = false; // Guard mencegah double click

        element.addEventListener("click", async event => {
            // Batalkan navigasi default karena cek session async
            event.preventDefault();

            if (processing) return;
            processing = true;

            const destination = element.href; // URL tujuan (order form)

            try {
                // Cek autentikasi customer
                const authenticated = await checkCustomerSession();

                if (!authenticated) {
                    // Session error (network, dll)
                    if (NovaPS.getAuthStatus() === "error") {
                        await Popup.error(
                            "Tidak dapat memeriksa session. " +
                            "Periksa koneksi lalu coba lagi.",
                            "Connection Error"
                        );
                        return;
                    }

                    // Guest → buka login modal
                    loginModal.open();
                    return;
                }

                // Kompatibilitas sementara untuk order demo:
                // Cek unpaid booking sebelum lanjut ke order form
                const unpaidOrder = await getUnpaidBooking();

                if (unpaidOrder) {
                    // Ada unpaid → tampilkan popup, block navigasi
                    showUnpaid(unpaidOrder);
                    return;
                }

                // PHP Session valid & tidak ada unpaid → buka Order Form
                window.location.assign(destination);

            } catch (error) {
                console.error("Gagal membuka order form:", error);

                await Popup.error(
                    "Terjadi kesalahan saat memeriksa login.",
                    "Authentication Error"
                );

            } finally {
                processing = false;
            }
        });
    });

    // ============================================================
    // LIVE STOCK AUTO-REFRESH
    // ============================================================
    const STOCK_REFRESH_INTERVAL = 15000; // 15 detik

    // Refresh saat bfcache restore (back/forward navigation)
    window.addEventListener("pageshow", event => {
        if (event.persisted) {
            updateStock();
        }
    });

    // Refresh saat tab visible kembali (Visibility API)
    document.addEventListener("visibilitychange", () => {
        if (!document.hidden) {
            updateStock();
        }
    });

    // Interval berkala
    setInterval(updateStock, STOCK_REFRESH_INTERVAL);

    // ============================================================
    // AUTO CHECK UNPAID ON HOME LOAD
    // ============================================================
    /**
     * Cek unpaid order saat load homepage (hanya jika login)
     */
    async function checkUnpaidOnHome() {
        const authenticated = await NovaPS.authReady;

        // Hanya cek jika benar-benar login
        if (!authenticated || !NovaPS.isLoggedIn()) return;

        try {
            const unpaidOrder = await getUnpaidBooking();

            if (unpaidOrder) {
                showUnpaid(unpaidOrder);
            } else {
                // Tidak ada unpaid → clear timer & close modal jika terbuka
                clearInterval(unpaidTimer);
                unpaidTimer = null;
                unpaidModal.close();
            }

        } catch (error) {
            console.error("Failed to check unpaid booking:", error);
        }
    }

    // Jalankan saat load
    checkUnpaidOnHome();

    // Juga jalankan saat bfcache restore
    window.addEventListener("pageshow", event => {
        if (event.persisted) {
            checkUnpaidOnHome();
        }
    });

    // ============================================================
    // AUTH CHANGE LISTENER
    // ============================================================
    // Tutup popup unpaid apabila autentikasi berubah (logout/session expired)
    document.addEventListener("novaps:authchange", event => {
        if (!event.detail.authenticated) {
            unpaidModal.close();

            if (unpaidTimer) {
                clearInterval(unpaidTimer);
                unpaidTimer = null;
            }
        }
    });
})();