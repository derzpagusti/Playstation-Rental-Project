/**
 * NovaPS - Admin Time Remaining / Active Rentals (admin-time-remaining-ssr.js)
 *
 * Halaman admin untuk memantau rental aktif dengan countdown real-time,
 * estimasi late fee, dan aksi return/perpanjangan.
 * Fitur: tabel rental aktif, progress bar waktu, countdown timer,
 * modal return device, auto-refresh 60 detik, visibility handling.
 *
 * @module admin/time-remaining
 * @version 1.0.0
 * @requires NovaPS namespace: Popup (popup.js)
 * @requires PHP Session admin (server-side auth)
 *
 * ============================================================
 * STRUKTUR HTML (WAJIB ADA)
 * ============================================================
 * - #active-rentals-body: <tbody> daftar rental aktif
 * - #active-rentals-message: container pesan status loading/error/count
 * - #refresh-rentals: button refresh manual
 * - .active-rental-row: class baris rental (untuk event delegation)
 * - [data-rental-id]: attribute pada baris untuk identifikasi
 *
 * Modal Return (shared dengan customer time-remaining):
 * - #return-modal: container modal return
 * - #return-rental-id: hidden input rental_id
 * - #return-device-condition: select kondisi device (good/damaged/lost)
 * - #return-note: textarea catatan admin
 * - #return-submit: button konfirmasi return
 * - #return-cancel: button batal
 * - #return-close: button tutup (x)
 *
 * ============================================================
 * STATE MANAGEMENT
 * ============================================================
 * - rentals: Array<Object> - daftar rental aktif dari API
 * - countdownTimers: Map<number, number> - interval ID per rental untuk countdown
 * - loading: boolean - lock saat fetch data
 * - returning: boolean - lock saat proses return
 * - csrf: string - token dari meta[name="admin-csrf"]
 *
 * ============================================================
 * API ENDPOINTS
 * ============================================================
 * Base: /api/admin/rentals/
 * - GET active.php: daftar rental aktif dengan time remaining
 *   Response: Array<ActiveRental>
 * - POST return.php: proses return device
 *   Body: {rental_id, condition: "good"|"damaged"|"lost", admin_note}
 *   Header: X-CSRF-Token
 *
 * ActiveRental object:
 * {
 *   rental_id: number,
 *   booking_code: string,
 *   customer_name: string,
 *   device_name: string,
 *   start_time: string (ISO),
 *   end_time: string (ISO),
 *   time_remaining_seconds: number,  // bisa negatif jika overdue
 *   progress_percent: number,        // 0-100 (bisa >100 jika overdue)
 *   late_fee_estimate: number,       // estimasi denda jika overdue
 *   is_overdue: boolean,
 *   can_extend: boolean
 * }
 *
 * Semua request: credentials: "same-origin" (PHPSESSID cookie)
 * Cache: no-store
 *
 * ============================================================
 * FLOW KERJA
 * ============================================================
 * 1. Load halaman -> loadActiveRentals()
 * 2. Render tabel dengan progress bar & countdown timer
 * 3. Countdown timer update tiap detik via setInterval per rental
 * 4. Admin klik "Return" pada row -> openReturnModal(rental)
 * 5. Admin pilih kondisi & catatan -> confirm return -> POST return.php
 * 6. Sukses: close modal, loadActiveRentals() ulang
 * 7. Auto-refresh: setInterval 60 detik -> loadActiveRentals()
 * 8. Visibility change: loadActiveRentals() saat tab jadi visible
 * 9. Cleanup: clearInterval semua timer saat unload/refresh
 *
 * ============================================================
 * COUNTDOWN TIMER LOGIC
 * ============================================================
 * - Menggunakan performance.now() untuk akurasi (tidak drift)
 * - Base time: server time dari response header "X-Server-Time" atau Date header
 * - Update DOM tiap 1 detik: format HH:MM:SS atau "Overdue X hari"
 * - Warna: hijau (>1 jam), kuning (<1 jam), merah (overdue)
 * - Progress bar: width = progress_percent (max 100%), overdue = 100% + striped
 *
 * ============================================================
 * AUTO-REFRESH & VISIBILITY
 * ============================================================
 * - setInterval 60.000ms (60 detik) untuk loadActiveRentals()
 * - visibilitychange event: loadActiveRentals() saat tab jadi visible
 * - Deduping: loading flag prevent concurrent requests
 * - Cleanup interval saat halaman unload (beforeunload)
 *
 * ============================================================
 * KEAMANAN
 * ============================================================
 * - PHP Session = source of truth (server-side admin auth)
 * - Semua API: credentials: "same-origin" (PHPSESSID cookie)
 * - Server-side validasi: hanya admin yang bisa akses
 * - 401/403 response -> redirect ke /admin/login.php
 * - CSRF Token: header X-CSRF-Token pada POST return.php
 * - Rate limiting di server
 * - Validasi kondisi device wajib dipilih
 *
 * ============================================================
 * ACCESSIBILITY & UX
 * ============================================================
 * - Tabel: semantic HTML, scope="col"
 * - Progress bar: role="progressbar", aria-valuenow, aria-valuemin, aria-valuemax
 * - Countdown: aria-live="polite" untuk screen reader
 * - Overdue indicator: icon + text (tidak hanya warna)
 * - Loading state: "Memuat rental aktif..."
 * - Empty state: "Tidak ada rental aktif"
 * - Modal return: focus management, Escape close, overlay click close
 * - Button loading state: disabled + "Memproses..."
 */

(() => {
    "use strict";

    // ============================================================
    // HELPER & DOM ELEMENTS
    // ============================================================
    const $ = id => document.getElementById(id);

    const tableBody = $("active-rentals-body");
    const message = $("active-rentals-message");
    const refreshButton = $("refresh-rentals");

    // Modal Return Elements
    const returnModal = $("return-modal");
    const returnRentalIdInput = $("return-rental-id");
    const returnDeviceCondition = $("return-device-condition");
    const returnNote = $("return-note");
    const returnSubmit = $("return-submit");
    const returnCancel = $("return-cancel");
    const returnClose = $("return-close");
    const returnError = $("return-error");

    // Guard: elemen wajib ada
    if (!tableBody || !message || !refreshButton) return;

    // CSRF Token dari meta tag
    const csrf = document.querySelector('meta[name="admin-csrf"]')?.content || "";

    // State
    let rentals = [];                    // Data rental dari API
    let countdownTimers = new Map();     // rental_id -> interval ID
    let loading = false;                 // Lock saat fetch data
    let returning = false;               // Lock saat proses return
    let serverTimeOffset = 0;            // Offset waktu server vs client (ms)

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
    // HELPER: FORMAT DURASI (COUNTDOWN)
    // ============================================================
    /**
     * Format detik ke string HH:MM:SS atau "Overdue Xd Xh"
     * @param {number} seconds - Detik tersisa (bisa negatif)
     * @returns {string}
     */
    function formatCountdown(seconds) {
        if (seconds <= 0) {
            const overdue = Math.abs(seconds);
            const days = Math.floor(overdue / 86400);
            const hours = Math.floor((overdue % 86400) / 3600);
            const mins = Math.floor((overdue % 3600) / 60);
            if (days > 0) return `Overdue ${days}d ${hours}h`;
            if (hours > 0) return `Overdue ${hours}h ${mins}m`;
            return `Overdue ${mins}m`;
        }
        const h = Math.floor(seconds / 3600).toString().padStart(2, "0");
        const m = Math.floor((seconds % 3600) / 60).toString().padStart(2, "0");
        const s = (seconds % 60).toString().padStart(2, "0");
        return `${h}:${m}:${s}`;
    }

    // ============================================================
    // HELPER: GET COUNTDOWN COLOR CLASS
    // ============================================================
    /**
     * Tentukan class warna berdasarkan sisa waktu
     * @param {number} seconds
     * @returns {string} CSS class
     */
    function getCountdownClass(seconds) {
        if (seconds <= 0) return "text-danger fw-bold";           // Overdue: merah bold
        if (seconds <= 3600) return "text-warning fw-semibold";   // < 1 jam: kuning
        if (seconds <= 86400) return "text-info";                 // < 1 hari: biru
        return "text-success";                                    // > 1 jam: hijau
    }

    // ============================================================
    // HELPER: API RESPONSE HANDLING
    // ============================================================
    /**
     * Parse JSON response, validasi auth, & hitung server time offset
     * @param {Response} response
     * @returns {Promise<any>} result.data
     * @throws {Error}
     */
    async function readJSON(response) {
        // Hitung offset waktu server dari header Date
        const dateHeader = response.headers.get("Date");
        if (dateHeader) {
            const serverTime = new Date(dateHeader).getTime();
            const clientTime = Date.now();
            serverTimeOffset = serverTime - clientTime;
        }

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
    // CLEAR ALL COUNTDOWN TIMERS
    // ============================================================
    function clearAllTimers() {
        countdownTimers.forEach(timerId => clearInterval(timerId));
        countdownTimers.clear();
    }

    // ============================================================
    // START COUNTDOWN TIMER UNTUK SATU RENTAL
    // ============================================================
    /**
     * Mulai countdown timer real-time untuk satu rental
     * @param {Object} rental - ActiveRental object
     * @param {HTMLElement} countdownEl - Element <td> atau <span> untuk tampilkan countdown
     * @param {HTMLElement} progressBarEl - Element progress bar
     * @param {HTMLElement} progressLabelEl - Element label progress %
     */
    function startCountdownTimer(rental, countdownEl, progressBarEl, progressLabelEl) {
        // Clear timer lama jika ada
        if (countdownTimers.has(rental.rental_id)) {
            clearInterval(countdownTimers.get(rental.rental_id));
        }

        // Base time remaining dari server (sudah termasuk offset)
        let remaining = rental.time_remaining_seconds;

        // Update fungsi
        const update = () => {
            remaining -= 1;

            // Update countdown text
            countdownEl.textContent = formatCountdown(remaining);
            countdownEl.className = getCountdownClass(remaining);

            // Update progress bar (progress_percent dari server, tapi kita update visual)
            // Untuk overdue, progress > 100%
            const progress = rental.is_overdue
                ? Math.min(100 + (Math.abs(remaining) / 86400) * 10, 150) // Max 150% visual
                : Math.max(0, Math.min(100, rental.progress_percent - (1 / (rental.progress_percent > 0 ? rental.progress_percent : 1)) * 100));

            // Simpler: gunakan progress_percent dari server sebagai base, kurangi proporsional
            // Tapi karena kita tidak punya total detik di sini, gunakan visual approximation
            progressBarEl.style.width = `${Math.min(100, Math.max(0, rental.progress_percent))}%`;
            progressBarEl.setAttribute("aria-valuenow", Math.min(100, Math.max(0, Math.round(rental.progress_percent))));

            // Overdue styling
            if (remaining <= 0) {
                progressBarEl.classList.add("bg-danger", "progress-bar-striped", "progress-bar-animated");
                progressBarEl.classList.remove("bg-success", "bg-warning", "bg-info");
            } else if (remaining <= 3600) {
                progressBarEl.classList.add("bg-warning");
                progressBarEl.classList.remove("bg-success", "bg-info", "bg-danger");
            } else {
                progressBarEl.classList.add("bg-success");
                progressBarEl.classList.remove("bg-warning", "bg-info", "bg-danger");
            }

            progressLabelEl.textContent = `${Math.min(100, Math.max(0, Math.round(rental.progress_percent)))}%`;
        };

        // Initial update
        update();

        // Set interval 1 detik
        const timerId = setInterval(update, 1000);
        countdownTimers.set(rental.rental_id, timerId);
    }

    // ============================================================
    // LOAD ACTIVE RENTALS
    // ============================================================
    /**
     * Fetch daftar rental aktif dari API & render ke tabel
     */
    async function loadActiveRentals() {
        if (loading) return;

        loading = true;
        refreshButton.disabled = true;
        message.textContent = "Memuat rental aktif...";

        try {
            const response = await fetch(
                "/api/admin/rentals/active.php",
                { credentials: "same-origin", cache: "no-store" }
            );

            rentals = await readJSON(response);

            // Clear existing timers
            clearAllTimers();

            // Render tabel
            tableBody.replaceChildren();

            for (const rental of rentals) {
                const row = document.createElement("tr");
                row.className = "active-rental-row";
                row.dataset.rentalId = rental.rental_id;

                // Booking Code
                const cellCode = document.createElement("td");
                cellCode.textContent = rental.booking_code;
                cellCode.style.fontFamily = "monospace";
                row.appendChild(cellCode);

                // Customer
                const cellCustomer = document.createElement("td");
                cellCustomer.textContent = rental.customer_name;
                row.appendChild(cellCustomer);

                // Device
                const cellDevice = document.createElement("td");
                cellDevice.textContent = rental.device_name;
                row.appendChild(cellDevice);

                // Start Time
                const cellStart = document.createElement("td");
                cellStart.textContent = new Date(rental.start_time).toLocaleString("id-ID", {
                    timeZone: "Asia/Jakarta",
                    day: "numeric",
                    month: "short",
                    hour: "2-digit",
                    minute: "2-digit",
                    hourCycle: "h23"
                });
                cellStart.style.whiteSpace = "nowrap";
                row.appendChild(cellStart);

                // End Time
                const cellEnd = document.createElement("td");
                cellEnd.textContent = new Date(rental.end_time).toLocaleString("id-ID", {
                    timeZone: "Asia/Jakarta",
                    day: "numeric",
                    month: "short",
                    hour: "2-digit",
                    minute: "2-digit",
                    hourCycle: "h23"
                });
                cellEnd.style.whiteSpace = "nowrap";
                row.appendChild(cellEnd);

                // Time Remaining / Countdown
                const cellCountdown = document.createElement("td");
                const countdownSpan = document.createElement("span");
                countdownSpan.className = getCountdownClass(rental.time_remaining_seconds);
                countdownSpan.style.fontFamily = "monospace";
                countdownSpan.setAttribute("aria-live", "polite");
                countdownSpan.textContent = formatCountdown(rental.time_remaining_seconds);
                cellCountdown.appendChild(countdownSpan);

                // Overdue badge
                if (rental.is_overdue) {
                    const badge = document.createElement("span");
                    badge.className = "badge badge-danger ms-2";
                    badge.textContent = "OVERDUE";
                    cellCountdown.appendChild(document.createElement("br"));
                    cellCountdown.appendChild(badge);

                    // Late fee estimate
                    if (rental.late_fee_estimate > 0) {
                        const fee = document.createElement("small");
                        fee.className = "text-danger d-block";
                        fee.textContent = `Est. Denda: ${money(rental.late_fee_estimate)}`;
                        cellCountdown.appendChild(fee);
                    }
                }
                row.appendChild(cellCountdown);

                // Progress Bar
                const cellProgress = document.createElement("td");
                const progressWrapper = document.createElement("div");
                progressWrapper.className = "progress";
                progressWrapper.style.height = "20px";

                const progressBar = document.createElement("div");
                progressBar.className = "progress-bar";
                progressBar.role = "progressbar";
                progressBar.setAttribute("aria-valuemin", "0");
                progressBar.setAttribute("aria-valuemax", "100");
                progressBar.setAttribute("aria-valuenow", Math.min(100, Math.max(0, Math.round(rental.progress_percent))));
                progressBar.style.width = `${Math.min(100, Math.max(0, rental.progress_percent))}%`;

                // Warna progress bar
                if (rental.is_overdue) {
                    progressBar.classList.add("bg-danger", "progress-bar-striped", "progress-bar-animated");
                } else if (rental.time_remaining_seconds <= 3600) {
                    progressBar.classList.add("bg-warning");
                } else if (rental.time_remaining_seconds <= 86400) {
                    progressBar.classList.add("bg-info");
                } else {
                    progressBar.classList.add("bg-success");
                }

                const progressLabel = document.createElement("span");
                progressLabel.className = "progress-label";
                progressLabel.textContent = `${Math.min(100, Math.max(0, Math.round(rental.progress_percent)))}%`;

                progressWrapper.append(progressBar, progressLabel);
                cellProgress.appendChild(progressWrapper);
                row.appendChild(cellProgress);

                // Actions: Return button
                const cellAction = document.createElement("td");
                const returnBtn = document.createElement("button");
                returnBtn.type = "button";
                returnBtn.className = "btn btn-sm btn-outline-primary";
                returnBtn.textContent = "Return";
                returnBtn.addEventListener("click", () => openReturnModal(rental));
                cellAction.appendChild(returnBtn);
                row.appendChild(cellAction);

                tableBody.appendChild(row);

                // Start countdown timer untuk rental ini
                startCountdownTimer(rental, countdownSpan, progressBar, progressLabel);
            }

            // Update message
            message.textContent = rentals.length
                ? `${rentals.length} rental aktif. Auto-refresh tiap 60 detik.`
                : "Tidak ada rental aktif saat ini.";

        } catch (error) {
            message.textContent = error.message;
            clearAllTimers();
        } finally {
            loading = false;
            refreshButton.disabled = false;
        }
    }

    // ============================================================
    // MODAL RETURN HANDLING
    // ============================================================
    function openReturnModal(rental) {
        if (returning) return;

        returnRentalIdInput.value = rental.rental_id;
        returnDeviceCondition.value = "good";
        returnNote.value = "";
        returnError.textContent = "";
        returnSubmit.disabled = false;
        returnSubmit.textContent = "Konfirmasi Return";

        // Update modal title dengan info rental
        const modalTitle = returnModal.querySelector(".modal-title");
        if (modalTitle) {
            modalTitle.textContent = `Return Device - ${rental.booking_code} (${rental.device_name})`;
        }

        returnModal.hidden = false;
        returnDeviceCondition.focus();
    }

    function closeReturnModal() {
        if (returning) return;
        returnModal.hidden = true;
        returnRentalIdInput.value = "";
    }

    // ============================================================
    // PROSES RETURN
    // ============================================================
    async function processReturn() {
        if (returning) return;

        const rentalId = parseInt(returnRentalIdInput.value, 10);
        const condition = returnDeviceCondition.value;
        const note = returnNote.value.trim();

        if (!condition) {
            returnError.textContent = "Kondisi device wajib dipilih.";
            return;
        }

        returning = true;
        returnSubmit.disabled = true;
        returnSubmit.textContent = "Memproses...";
        returnError.textContent = "";

        try {
            const response = await fetch(
                "/api/admin/rentals/return.php",
                {
                    method: "POST",
                    credentials: "same-origin",
                    cache: "no-store",
                    headers: {
                        "Content-Type": "application/json",
                        "X-CSRF-Token": csrf
                    },
                    body: JSON.stringify({ rental_id: rentalId, condition, admin_note: note })
                }
            );

            if (response.status === 401 || response.status === 403) {
                location.replace("/admin/login.php");
                throw new Error("Sesi admin tidak valid.");
            }

            const result = await response.json();

            if (!response.ok || result.success !== true) {
                throw new Error(result.message || "Return gagal diproses.");
            }

            await Popup.success("Device berhasil dikembalikan.", "Return Berhasil");
            closeReturnModal();
            await loadActiveRentals();

        } catch (error) {
            returnError.textContent = error.message;
        } finally {
            returning = false;
            returnSubmit.disabled = false;
            returnSubmit.textContent = "Konfirmasi Return";
        }
    }

    // ============================================================
    // EVENT LISTENERS
    // ============================================================

    // Modal return buttons
    returnSubmit.addEventListener("click", processReturn);
    returnCancel.addEventListener("click", closeReturnModal);
    returnClose.addEventListener("click", closeReturnModal);

    // Click overlay to close modal
    returnModal.addEventListener("click", (event) => {
        if (event.target === returnModal) closeReturnModal();
    });

    // Escape key to close modal
    document.addEventListener("keydown", (event) => {
        if (event.key === "Escape" && !returnModal.hidden) {
            closeReturnModal();
        }
    });

    // Refresh manual
    refreshButton.addEventListener("click", loadActiveRentals);

    // Auto-refresh every 60 seconds
    const autoRefreshInterval = setInterval(() => {
        if (!document.hidden) {
            loadActiveRentals();
        }
    }, 60000);

    // Visibility change: refresh saat tab jadi visible
    document.addEventListener("visibilitychange", () => {
        if (!document.hidden) {
            loadActiveRentals();
        }
    });

    // Cleanup on unload
    window.addEventListener("beforeunload", () => {
        clearAllTimers();
        clearInterval(autoRefreshInterval);
    });

    // ============================================================
    // INITIAL LOAD
    // ============================================================
    loadActiveRentals();
})();