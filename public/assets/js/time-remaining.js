/**
 * NovaPS - Time Remaining Page (time-remaining.js)
 *
 * Halaman sisa waktu rental pelanggan dengan tab filter.
 * Fitur: tab filtering (All/4 Jam/1 Jam/Overdue/Returned),
 * live countdown clock per rental, progress bar persentase,
 * perhitungan denda keterlambatan real-time (Rp 10.000/jam),
 * auto-refresh saat status berubah atau tab visible (bfcache handling).
 *
 * @module pages/time-remaining
 * @version 1.0.0
 * @requires NovaPS namespace (session.js - auth check via data-require-login di HTML)
 *
 * ============================================================
 * DATA AWAL (SSR - Server Side Rendering)
 * ============================================================
 * - Data rental di-render oleh PHP di HTML
 * - Setiap rental card: <div data-rental-card data-end="..." data-duration="..." data-status="...">...</div>
 * - data-end: UNIX timestamp (detik) waktu berakhir rental (dari server)
 * - data-duration: total durasi rental dalam detik
 * - data-status: "Rented" | "Overdue" | "Returned"
 * - Clock element: <span data-rental-clock>--:--:--</span>
 * - Progress bar: [data-rental-progress] dengan [data-progress-fill], [data-progress-percent], [data-progress-track], [data-progress-message]
 * - Late fee: [data-late-fee] dengan [data-late-fee-amount]
 * - Server timestamp: document.body.dataset.serverTimestamp (UNIX detik)
 *
 * ============================================================
 * WAKTU & PERFORMANCE CLOCK
 * ============================================================
 * - Menggunakan performance.now() untuk akurasi (tidak terdengar clock drift)
 * - loadedAt = performance.now() saat script load
 * - serverTimestamp = timestamp server dari SSR
 * - nowSeconds() = serverTimestamp + (performance.now() - loadedAt) / 1000
 * - Alasan: performance.now() monotonik, tidak berubah saat user ganti jam sistem
 *
 * ============================================================
 * TAB FILTERING
 * ============================================================
 * - Tab buttons: <button role="tab" data-tab="...">...</button>
 * - Tab values: "all" | "4-hours" | "1-hour" | "overdue" | "returned"
 * - Filter logic (matchesTab):
 *   - "all": semua rental
 *   - "4-hours": status "4-hours" ATAU "1-hour" (ending soon)
 *   - "1-hour": status "1-hour" saja
 *   - "overdue": status "overdue" saja
 *   - "returned": status "returned" saja
 * - Empty state: pesan sesuai tab (messages object)
 * - CTA button: hanya di tab "all" & tidak ada rental sama sekali
 *
 * ============================================================
 * KEYBOARD NAVIGATION (Accessibility)
 * ============================================================
 * - ArrowRight/ArrowLeft: pindah tab
 * - Home: tab pertama
 * - End: tab terakhir
 * - Tabindex management: tab aktif = 0, lain = -1
 * - aria-selected untuk screen reader
 *
 * ============================================================
 * STATUS RENTAL (getStatus)
 * ============================================================
 * Berdasarkan data-status SSR & remaining time:
 * - "Returned" (dari SSR) → "returned"
 * - remaining <= 0 ATAU status SSR "Overdue" → "overdue"
 * - remaining <= 3600 (1 jam) → "1-hour"
 * - remaining <= 14400 (4 jam) → "4-hours"
 * - lainnya → "active"
 *
 * ============================================================
 * COUNTDOWN CLOCK (updateClock)
 * ============================================================
 * - Format: HH:MM:SS (padStart 2 digit)
 * - Overdue: tampil "-HH:MM:SS" dengan background merah (#dc2626)
 * - <= 1 jam: background oranye (#f97316)
 * - <= 4 jam: background kuning (#d97706)
 * - > 4 jam: background hijau (#16a34a)
 *
 * ============================================================
 * PROGRESS BAR (updateProgress)
 * ============================================================
 * - Persentase = (remaining / duration) * 100 (clamp 0-100)
 * - Overdue: 0%, merah, "Return deadline exceeded"
 * - <= 1 jam: oranye, "Less than 1 hour remaining"
 * - <= 4 jam: kuning, "Rental ending soon"
 * - > 4 jam: hijau, "Rental in progress"
 * - ARIA: aria-valuenow pada track untuk accessibility
 * - Class "is-overdue" pada progress container untuk styling
 *
 * ============================================================
 * DENDA KETERLAMBATAN (updateLateFee)
 * ============================================================
 * - Hanya untuk rental yang BELUM "Returned"
 * - overdueSeconds = max(0, nowSeconds() - endTimestamp)
 * - lateHours = floor(overdueSeconds / 3600) (per jam penuh)
 * - lateFee = lateHours * 10.000 (Rp 10.000 per jam)
 * - Format: Intl.NumberFormat IDR
 * - Sembunyikan container jika lateFee <= 0
 *
 * ============================================================
 * TICK & AUTO-RELOAD
 * ============================================================
 * - tick() dipanggil tiap 1000ms (setInterval)
 * - Update clock, progress, late fee untuk semua cards
 * - Cek newlyOverdue: status SSR "Rented" tapi getStatus() = "overdue"
 * - Jika newlyOverdue & !reloading → window.location.reload()
 *   - Backend akan update status Rented → Overdue di database
 *
 * ============================================================
 * BFCACHE & VISIBILITY HANDLING
 * ============================================================
 * - pageshow event (event.persisted): reload jika dari bfcache
 * - visibilitychange: reload saat tab visible kembali
 * - Alasan: countdown, progress, late fee & status harus sync dengan server
 *
 * ============================================================
 * KEAMANAN
 * ============================================================
 * - PHP Session = source of truth (server-side auth)
 * - Semua data dari SSR (server-side rendered)
 * - Tidak ada API call di halaman ini (read-only)
 * - Status & denda dihitung client-side untuk real-time UX
 * - Server WAJIB validasi ulang status & denda saat transaksi
 */

(() => {
    // ============================================================
    // HELPER & DOM ELEMENTS
    // ============================================================
    const $ = id => document.getElementById(id);

    // Tab container
    const tabs = $("tabs");
    // Empty state elements
    const emptyState = $("empty-state");
    const emptyMessage = $("empty-message");
    const emptyCta = $("empty-cta");

    // Guard: jika elemen utama tidak ditemukan, hentikan
    if (!tabs || !emptyState || !emptyMessage) return;

    // Rental cards (dirender oleh PHP SSR)
    const cards = Array.from(
        document.querySelectorAll("[data-rental-card]")
    );

    // Tab buttons
    const buttons = Array.from(
        tabs.querySelectorAll('[role="tab"]')
    );

    // Server timestamp dari SSR (UNIX detik)
    const serverTimestamp = Number(
        document.body.dataset.serverTimestamp
    );

    // Performance clock: monotonik, tidak berubah saat jam sistem diganti
    const loadedAt = performance.now();

    // State
    let currentTab = "all";
    let reloading = false; // Flag prevent double reload

    // ============================================================
    // KONFIGURASI PESAN EMPTY STATE PER TAB
    // ============================================================
    const messages = {
        all: "Tidak ada rental yang sedang berlangsung.",
        "4-hours": "Tidak ada rental yang berakhir dalam 4 jam.",
        "1-hour": "Tidak ada rental yang berakhir dalam 1 jam.",
        overdue: "Tidak ada rental yang terlambat.",
        returned: "Belum ada rental yang dikembalikan."
    };

    // ============================================================
    // WAKTU SEKARANG (Real-time)
    // ============================================================
    /**
     * Dapatkan waktu saat ini dalam detik (UNIX timestamp)
     * Menggunakan performance.now() untuk akurasi (hindari clock drift)
     * @returns {number} Timestamp detik
     */
    function nowSeconds() {
        return serverTimestamp +
            (performance.now() - loadedAt) / 1000;
    }

    // ============================================================
    // HELPER: REMAINING TIME & STATUS
    // ============================================================

    /**
     * Hitung detik tersisa untuk rental card
     * @param {HTMLElement} card - Rental card element
     * @returns {number} Detik tersisa (bisa negatif jika overdue)
     */
    function getRemaining(card) {
        return Math.ceil(
            Number(card.dataset.end) - nowSeconds()
        );
    }

    /**
     * Tentukan status rental berdasarkan SSR data & remaining time
     * @param {HTMLElement} card - Rental card element
     * @returns {string} "active" | "4-hours" | "1-hour" | "overdue" | "returned"
     */
    function getStatus(card) {
        const status = card.dataset.status;

        // Sudah dikembalikan (dari SSR)
        if (status === "Returned") {
            return "returned";
        }

        const remaining = getRemaining(card);

        // Overdue: remaining <= 0 ATAU status SSR "Overdue"
        if (status === "Overdue" || remaining <= 0) {
            return "overdue";
        }

        // <= 1 jam tersisa
        if (remaining <= 3600) {
            return "1-hour";
        }

        // <= 4 jam tersisa
        if (remaining <= 14400) {
            return "4-hours";
        }

        // Masih lama
        return "active";
    }

    // ============================================================
    // FORMAT WAKTU
    // ============================================================
    /**
     * Format detik ke HH:MM:SS
     * @param {number} seconds - Detik
     * @returns {string} "HH:MM:SS"
     */
    function formatTime(seconds) {
        const total = Math.max(0, seconds);

        const hours = Math.floor(total / 3600);
        const minutes = Math.floor((total % 3600) / 60);
        const remainder = total % 60;

        return [
            hours,
            minutes,
            remainder
        ].map(value =>
            String(value).padStart(2, "0")
        ).join(":");
    }

    // ============================================================
    // UPDATE CLOCK DISPLAY
    // ============================================================
    /**
     * Update tampilkan clock pada rental card
     * @param {HTMLElement} card - Rental card element
     */
    function updateClock(card) {
        const clock = card.querySelector(
            "[data-rental-clock]"
        );

        if (!clock) return;

        const state = getStatus(card);
        const remaining = getRemaining(card);

        // Overdue: tampilkan negatif dengan background merah
        if (state === "overdue") {
            const overdueSeconds = Math.max(0, Math.ceil(nowSeconds() - Number(card.dataset.end)));
            clock.textContent = `-${formatTime(overdueSeconds)}`;
            clock.style.backgroundColor = "#dc2626"; // merah
            return;
        }

        // Normal countdown
        clock.textContent = formatTime(remaining);

        // Warna background berdasarkan urgency
        if (remaining <= 3600) {
            clock.style.backgroundColor = "#f97316"; // oranye (<= 1 jam)
        } else if (remaining <= 14400) {
            clock.style.backgroundColor = "#d97706"; // kuning (<= 4 jam)
        } else {
            clock.style.backgroundColor = "#16a34a"; // hijau (> 4 jam)
        }
    }

    // ============================================================
    // UPDATE PROGRESS BAR
    // ============================================================
    /**
     * Update progress bar persentase rental
     * @param {HTMLElement} card - Rental card element
     */
    function updateProgress(card) {
        const progress = card.querySelector(
            "[data-rental-progress]"
        );

        if (!progress) return;

        const fill = progress.querySelector(
            "[data-progress-fill]"
        );

        const percentLabel = progress.querySelector(
            "[data-progress-percent]"
        );

        const track = progress.querySelector(
            "[data-progress-track]"
        );

        const message = progress.querySelector(
            "[data-progress-message]"
        );

        if (!fill || !percentLabel || !track || !message) {
            return;
        }

        const duration = Number(card.dataset.duration);

        if (!Number.isFinite(duration) || duration <= 0) {
            return;
        }

        const state = getStatus(card);

        // Remaining: 0 jika overdue, else max(0, remaining)
        const remaining = state === "overdue"
            ? 0
            : Math.max(0, getRemaining(card));

        // Persentase (0-100)
        const percentage = Math.min(
            100,
            Math.max(0, (remaining / duration) * 100)
        );

        const displayPercent = Math.ceil(percentage);

        // Default: hijau, "Rental in progress"
        let color = "#16a34a";
        let description = "Rental sedang berlangsung";

        if (state === "overdue") {
            color = "#dc2626"; // merah
            description = "Batas waktu pengembalian terlampaui";

        } else if (state === "1-hour") {
            color = "#f97316"; // oranye
            description = "Kurang dari 1 jam tersisa";

        } else if (state === "4-hours") {
            color = "#d97706"; // kuning
            description = "Rental akan segera berakhir";
        }

        // Update visual
        fill.style.width = `${percentage}%`;
        fill.style.backgroundColor = color;

        percentLabel.textContent = `${displayPercent}%`;
        percentLabel.style.color = color;

        // ARIA untuk accessibility
        track.setAttribute(
            "aria-valuenow",
            String(displayPercent)
        );

        message.textContent = description;
        message.style.color = color;

        // Class untuk styling CSS
        progress.classList.toggle(
            "is-overdue",
            state === "overdue"
        );
    }

    // ============================================================
    // TAB FILTER MATCHING
    // ============================================================
    /**
     * Cek apakah rental card match dengan tab aktif
     * @param {HTMLElement} card - Rental card element
     * @returns {boolean}
     */
    function matchesTab(card) {
        const state = getStatus(card);

        switch (currentTab) {
            case "all":
                return true;

            case "4-hours":
                return state === "4-hours" ||
                    state === "1-hour";

            case "1-hour":
                return state === "1-hour";

            case "overdue":
                return state === "overdue";

            case "returned":
                return state === "returned";

            default:
                return false;
        }
    }

    // ============================================================
    // RENDER TAB & CARDS
    // ============================================================
    /**
     * Render ulang tampilkan rental cards berdasarkan tab aktif
     */
    function render() {
        let visible = 0;

        for (const card of cards) {
            const matches = matchesTab(card);

            card.hidden = !matches;

            if (matches) {
                visible++;
            }
        }

        emptyState.hidden = visible > 0;

        if (visible > 0) return;

        if (currentTab === "all") {
            // Pesan SSR dipertahankan (tidak diubah)
            emptyCta.hidden = false;
        } else {
            emptyMessage.textContent =
                messages[currentTab] || "Tidak ada rental.";

            emptyCta.hidden = true;
        }
    }

    // ============================================================
    // TAB SELECTION & KEYBOARD NAVIGATION
    // ============================================================
    /**
     * Pilih tab & update UI
     * @param {HTMLButtonElement} button - Tab button yang dipilih
     * @param {boolean} focus - Apakah focus ke button setelah select
     */
    function selectTab(button, focus = false) {
        currentTab = button.dataset.tab;

        buttons.forEach(tab => {
            const selected = tab === button;

            tab.setAttribute(
                "aria-selected",
                String(selected)
            );

            tab.tabIndex = selected ? 0 : -1;
        });

        if (focus) button.focus();

        render();
    }

    // Event listeners untuk tab buttons
    buttons.forEach((button, index) => {
        // Click handler
        button.addEventListener("click", () => {
            selectTab(button);
        });

        // Keyboard navigation
        button.addEventListener("keydown", event => {
            let next = -1;

            if (event.key === "ArrowRight") {
                next = (index + 1) % buttons.length;
            } else if (event.key === "ArrowLeft") {
                next = (
                    index - 1 + buttons.length
                ) % buttons.length;
            } else if (event.key === "Home") {
                next = 0;
            } else if (event.key === "End") {
                next = buttons.length - 1;
            }

            if (next !== -1) {
                event.preventDefault();

                selectTab(buttons[next], true);
            }
        });
    });

    // ============================================================
    // UPDATE DENDA KETERLAMBATAN (LATE FEE)
    // ============================================================
    /**
     * Update tampilan denda keterlambatan
     * Hanya untuk rental yang BELUM "Returned"
     * @param {HTMLElement} card - Rental card element
     */
    function updateLateFee(card) {
        // Denda rental yang sudah dikembalikan tidak berubah
        if (card.dataset.status === "Returned") {
            return;
        }

        const feeContainer = card.querySelector("[data-late-fee]");
        const feeAmount = card.querySelector("[data-late-fee-amount]");

        if (!feeContainer || !feeAmount) {
            return;
        }

        const endTimestamp = Number(card.dataset.end);

        const overdueSeconds = Math.max(0, nowSeconds() - endTimestamp);

        const lateHours = Math.floor(overdueSeconds / 3600);

        // Rp 10.000 per jam keterlambatan
        const lateFee = lateHours * 10000;

        feeContainer.hidden = lateFee <= 0;

        feeAmount.textContent = new Intl.NumberFormat("id-ID", {
            style: "currency",
            currency: "IDR",
            maximumFractionDigits: 0
        }).format(lateFee);
    }

    // ============================================================
    // MAIN TICK FUNCTION (Dipanggil tiap detik)
    // ============================================================
    /**
     * Update semua rental cards: clock, progress, late fee
     * Cek newlyOverdue untuk trigger reload
     */
    function tick() {
        let newlyOverdue = false;

        for (const card of cards) {
            const previousStatus = card.dataset.status;

            updateClock(card);
            updateProgress(card);
            updateLateFee(card);

            // Cek transisi Rented -> Overdue
            if (
                previousStatus === "Rented" &&
                getStatus(card) === "overdue"
            ) {
                newlyOverdue = true;
            }
        }

        render();

        // Backend harus mengubah Rented menjadi Overdue.
        if (newlyOverdue && !reloading) {
            reloading = true;
            window.location.reload();
        }
    }

    // ============================================================
    // INITIALIZATION
    // ============================================================
    tick(); // Initial render

    // Update tiap 1 detik
    setInterval(tick, 1000);

    // ============================================================
    // BFCACHE & VISIBILITY HANDLING
    // ============================================================

    // Reload jika halaman dimuat dari bfcache (back/forward cache)
    window.addEventListener("pageshow", event => {
        if (event.persisted) {
            window.location.reload();
        }
    });

    // Reload saat tab visible kembali (user switch tab)
    document.addEventListener("visibilitychange", () => {
        if (!document.hidden) {
            window.location.reload();
        }
    });
})();