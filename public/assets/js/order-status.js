/**
 * NovaPS - Order Status Page (order-status.js)
 *
 * Halaman riwayat pesanan pelanggan dengan tab filter status.
 * Fitur: tab filtering (All/Not Paid/Pending/Shipped/Complete/Canceled/Rejected),
 * countdown timer real-time untuk order belum bayar, modal pembatalan order,
 * auto-refresh saat tab visible (bfcache handling).
 *
 * @module pages/order-status
 * @version 1.0.0
 * @requires NovaPS namespace (session.js - auth check via data-require-login di HTML)
 * @requires Popup (popup.js - notifikasi error/sukses, jika diperlukan)
 *
 * ============================================================
 * STRUKTUR DATA (SSR - Server Side Rendering)
 * ============================================================
 * - Data order di-render oleh PHP di HTML (SSR)
 * - Setiap order card: <div data-order-card data-status="...">...</div>
 * - Status values: "not-paid" | "pending" | "shipped" | "complete" | "canceled" | "rejected"
 * - Countdown timer: <span data-countdown data-seconds="..."> --:-- </span>
 *   - data-seconds: detik tersisa dari backend (sudah dikurangi waktu server)
 *
 * ============================================================
 * TAB FILTERING
 * ============================================================
 * - Tab buttons: <button role="tab" data-tab="...">...</button>
 * - Tab values: "all" | "not-paid" | "pending" | "shipped" | "complete" | "canceled" | "rejected"
 * - Render: sembunyikan card yang tidak match currentTab
 * - Empty state: tampilkan pesan sesuai tab (messages object)
 * - CTA button: hanya tampil di tab "all" & tidak ada order sama sekali
 *
 * ============================================================
 * KEYBOARD NAVIGATION (Accessibility)
 * ============================================================
 * - ArrowRight/ArrowLeft: pindah tab
 * - Home: tab pertama
 * - End: tab terakhir
 * - Enter/Space: select tab (native button behavior)
 * - Tabindex management: tab aktif = 0, lain = -1
 *
 * ============================================================
 * COUNTDOWN TIMER (Real-time)
 * ============================================================
 * - Menggunakan performance.now() untuk akurasi (tidak terdengar clock drift)
 * - startedAt = performance.now() saat inisialisasi
 * - elapsed = floor((performance.now() - startedAt) / 1000)
 * - remaining = max(0, seconds - elapsed)
 * - Format: MM:SS (padStart 2 digit)
 * - Update interval: 1000ms (1 detik)
 * - Saat remaining === 0 (expired):
 *   - Flag refreshingExpired = true (prevent double reload)
 *   - window.location.reload() → backend proses expiry
 *
 * ============================================================
 * MODAL PEMBATALAN ORDER (CANCELLATION)
 * ============================================================
 * - Trigger: button[data-cancel-order] pada card status "not-paid" | "pending"
 * - Modal: <div id="cancelModal" data-open>...</div>
 * - Form: textarea#cancelReason (5-200 chars), quick reason buttons[data-reason]
 * - Submit: POST /api/bookings/cancel.php {booking_code, reason}
 * - Response sukses → redirect ke order-detail.php
 * - Error handling: tampilkan error di modal
 * - Accessibility:
 *   - aria-hidden pada modal
 *   - Focus trap: focus ke reason saat buka, restore lastFocus saat tutup
 *   - Escape key tutup modal
 *   - Click overlay tutup modal
 *   - Body overflow-hidden saat modal terbuka
 *
 * ============================================================
 * BFCACHE & VISIBILITY HANDLING
 * ============================================================
 * - pageshow event (event.persisted): reload jika dari bfcache
 * - visibilitychange: reload saat tab visible kembali
 * - Alasan: countdown timer & status order harus sync dengan server
 *
 * ============================================================
 * KEAMANAN
 * ============================================================
 * - PHP Session = source of truth (server-side auth)
 * - Cancel API: credentials: "same-origin" (PHPSESSID cookie)
 * - Server-side validasi: user hanya bisa cancel order sendiri
 * - Server-side validasi: hanya status "not-paid" | "pending" yang bisa cancel
 * - Rate limiting di server
 * - Validasi client-side HANYA untuk UX, server WAJIB validasi ulang
 */

(() => {
    // ============================================================
    // HELPER & DOM ELEMENTS
    // ============================================================
    const $ = id => document.getElementById(id);

    // Tab container
    const tabs = $("tabs");

    // Order cards (dirender oleh PHP SSR)
    const cards = Array.from(
        document.querySelectorAll("[data-order-card]")
    );

    // Empty state elements
    const emptyState = $("empty-state");
    const emptyMessage = $("empty-message");
    const emptyCta = $("empty-cta");

    // Guard: jika elemen utama tidak ditemukan, hentikan
    if (!tabs || !emptyState || !emptyMessage || !emptyCta) {
        return;
    }

    // ============================================================
    // KONFIGURASI PESAN EMPTY STATE PER TAB
    // ============================================================
    const messages = {
        "all": "Anda belum memesan apa pun",
        "not-paid": "Tidak ada pesanan yang belum dibayar.",
        "pending": "Tidak ada pesanan yang menunggu konfirmasi.",
        "shipped": "Tidak ada pesanan yang sedang dikirim.",
        "complete": "Belum ada pesanan yang selesai.",
        "canceled": "Tidak ada pesanan yang dibatalkan.",
        "rejected": "Tidak ada pesanan yang ditolak."
    };

    // State tab aktif
    let currentTab = "all";

    // ============================================================
    // RENDER TAB & ORDER CARDS
    // ============================================================
    /**
     * Render ulang tampilkan order cards berdasarkan tab aktif
     * Sembunyikan card yang tidak match, update empty state
     */
    function render() {
        let visible = 0;

        cards.forEach(card => {
            const matches =
                currentTab === "all" ||
                card.dataset.status === currentTab;

            card.hidden = !matches;

            if (matches) visible++;
        });

        // Tampilkan/sembunyikan empty state
        emptyState.hidden = visible > 0;

        // Update pesan empty state
        emptyMessage.textContent =
            messages[currentTab] || "Tidak ada pesanan.";

        // CTA hanya di tab "all" & tidak ada order sama sekali
        emptyCta.hidden =
            currentTab !== "all" || cards.length > 0;
    }

    // ============================================================
    // TAB BUTTONS & KEYBOARD NAVIGATION
    // ============================================================
    const tabButtons = Array.from(
        tabs.querySelectorAll('[role="tab"]')
    );

    /**
     * Pilih tab & update UI
     * @param {HTMLButtonElement} button - Tab button yang dipilih
     * @param {boolean} focus - Apakah focus ke button setelah select
     */
    function selectTab(button, focus = false) {
        currentTab = button.dataset.tab;

        tabButtons.forEach(tab => {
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
    tabButtons.forEach((tab, index) => {
        // Click handler
        tab.addEventListener("click", () => {
            selectTab(tab);
        });

        // Keyboard navigation
        tab.addEventListener("keydown", event => {
            let next = -1;

            if (event.key === "ArrowRight") {
                next = (index + 1) % tabButtons.length;
            } else if (event.key === "ArrowLeft") {
                next =
                    (index - 1 + tabButtons.length) %
                    tabButtons.length;
            } else if (event.key === "Home") {
                next = 0;
            } else if (event.key === "End") {
                next = tabButtons.length - 1;
            }

            if (next >= 0) {
                event.preventDefault();
                selectTab(tabButtons[next], true);
            }
        });
    });

    // ============================================================
    // COUNTDOWN TIMER (Real-time)
    // ============================================================
    // Inisialisasi clock dari elemen [data-countdown]
    const clocks = Array.from(
        document.querySelectorAll("[data-countdown]")
    ).map(element => ({
        element,
        seconds: Number(element.dataset.seconds),
        startedAt: performance.now()
    }));

    let refreshingExpired = false;

    /**
     * Update semua countdown timer
     * Menggunakan performance.now() untuk akurasi (hindari clock drift)
     * Trigger reload saat ada timer expired
     */
    function updateCountdowns() {
        let expired = false;

        for (const clock of clocks) {
            // Hitung elapsed time dalam detik
            const elapsed = Math.floor(
                (performance.now() - clock.startedAt) / 1000
            );

            // Remaining time (min 0)
            const remaining = Math.max(
                0,
                clock.seconds - elapsed
            );

            // Format MM:SS
            const minutes = Math.floor(remaining / 60);
            const seconds = remaining % 60;

            clock.element.textContent =
                String(minutes).padStart(2, "0") +
                ":" +
                String(seconds).padStart(2, "0");

            // Cek expired
            if (remaining === 0) {
                expired = true;
            }
        }

        // Jika ada yang expired & belum refreshing → reload halaman
        // Backend akan memproses expiry saat halaman dimuat ulang
        if (expired && !refreshingExpired) {
            refreshingExpired = true;
            window.location.reload();
        }
    }

    // ============================================================
    // MODAL PEMBATALAN ORDER
    // ============================================================
    const modal = $("cancelModal");
    const reason = $("cancelReason");
    const error = $("cancelError");
    const keepOrder = $("keepOrder");
    const confirmCancel = $("confirmCancel");

    let selectedCode = null;      // booking_code yang akan dibatalkan
    let busy = false;             // Lock saat request cancel
    let lastFocus = null;         // Element terakhir focus sebelum modal buka

    /**
     * Buka/tutup modal pembatalan
     * @param {boolean} open - True = buka, False = tutup
     */
    function setModal(open) {
        modal.toggleAttribute("data-open", open);
        modal.setAttribute("aria-hidden", String(!open));

        document.body.classList.toggle(
            "overflow-hidden",
            open
        );

        if (open) {
            lastFocus = document.activeElement;
            reason.focus(); // Focus ke textarea
        } else {
            lastFocus?.focus(); // Restore focus
        }
    }

    // Trigger buka modal: button[data-cancel-order] pada order card
    document.querySelectorAll("[data-cancel-order]")
        .forEach(button => {
            button.addEventListener("click", () => {
                if (busy) return;

                selectedCode = button.dataset.bookingCode;

                reason.value = "";
                error.textContent = "";

                setModal(true);
            });
        });

    // Quick reason buttons: button[data-reason]
    modal.querySelectorAll("[data-reason]")
        .forEach(button => {
            button.addEventListener("click", () => {
                reason.value = button.dataset.reason;
                error.textContent = "";
                reason.focus();
            });
        });

    // Tombol "Jaga Pesanan" (tutup modal)
    keepOrder.addEventListener("click", () => {
        if (!busy) setModal(false);
    });

    // Click overlay (modal background) untuk tutup
    modal.addEventListener("click", event => {
        if (event.target === modal && !busy) {
            setModal(false);
        }
    });

    // Escape key tutup modal
    document.addEventListener("keydown", event => {
        if (
            event.key === "Escape" &&
            modal.hasAttribute("data-open") &&
            !busy
        ) {
            setModal(false);
        }
    });

    // ============================================================
    // CONFIRM CANCEL (Submit Pembatalan)
    // ============================================================
    confirmCancel.addEventListener("click", async () => {
        if (busy || !selectedCode) return;

        const cancellationReason = reason.value.trim();

        // Validasi panjang alasan (5-200 karakter)
        if (
            cancellationReason.length < 5 ||
            cancellationReason.length > 200
        ) {
            error.textContent =
                "Masukkan alasan pembatalan (5–200 karakter).";

            reason.focus();
            return;
        }

        busy = true;
        confirmCancel.disabled = true;
        keepOrder.disabled = true;

        confirmCancel.textContent = "Membatalkan...";
        error.textContent = "";

        try {
            // POST ke API cancel booking
            const response = await fetch(
                "/api/bookings/cancel.php",
                {
                    method: "POST",
                    credentials: "same-origin", // Kirim PHPSESSID
                    headers: {
                        "Content-Type": "application/json"
                    },
                    body: JSON.stringify({
                        booking_code: selectedCode,
                        reason: cancellationReason
                    })
                }
            );

            // 401 = session expired → redirect login
            if (response.status === 401) {
                window.location.replace("/pages/login.php");
                return;
            }

            const result = await response.json();

            if (!response.ok || result.success !== true) {
                throw new Error(
                    result.message || "Pembatalan gagal."
                );
            }

            // Sukses → redirect ke detail order
            window.location.replace(
                "/pages/order-detail.php?order=" +
                encodeURIComponent(selectedCode)
            );

        } catch (err) {
            error.textContent = err.message;

        } finally {
            busy = false;
            confirmCancel.disabled = false;
            keepOrder.disabled = false;
            confirmCancel.textContent = "Batalkan Pesanan";
        }
    });

    // ============================================================
    // INITIALIZATION
    // ============================================================
    render();
    updateCountdowns();

    // Update countdown tiap 1 detik
    setInterval(updateCountdowns, 1000);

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