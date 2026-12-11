/**
 * NovaPS - Payment Confirmation Page (payment.js)
 *
 * Halaman konfirmasi pembayaran untuk order QRIS.
 * Fitur: countdown timer pembayaran, upload bukti pembayaran (bukti transfer),
 * preview gambar, validasi file (JPG/PNG max 2MB), modal pembatalan order,
 * auto-refresh saat tab visible (bfcache handling).
 *
 * @module pages/payment
 * @version 1.0.0
 * @requires NovaPS namespace (session.js - auth check via data-require-login di HTML)
 * @requires Popup (popup.js - notifikasi error/sukses, jika diperlukan)
 *
 * ============================================================
 * DATA AWAL (SSR - Server Side Rendering)
 * ============================================================
 * - Data booking di-render oleh PHP di HTML: #initial-payment-data (JSON)
 * - Structure booking:
 *   {
 *     booking_code: string,
 *     payment: {
 *       seconds_left: number|null,  // detik tersisa, null = tidak ada deadline
 *       is_payable: boolean         // apakah masih bisa bayar
 *     },
 *     is_payable: boolean           // alias untuk payment.is_payable
 *   }
 *
 * ============================================================
 * COUNTDOWN TIMER (Real-time)
 * ============================================================
 * - Menggunakan performance.now() untuk akurasi (hindari clock drift)
 * - startedAt = performance.now() saat inisialisasi
 * - elapsed = floor((performance.now() - startedAt) / 1000)
 * - remaining = max(0, initialSeconds - elapsed)
 * - Format: MM:SS (padStart 2 digit)
 * - Visual feedback:
 *   - remaining <= 60 detik: text-red-600 + animate-pulse
 * - Update interval: 1000ms (1 detik)
 * - Saat remaining === 0 (expired):
 *   - updateButtons() disable input
 *   - Jika tidak busy: status = "Checking payment status..." → reload halaman
 *   - Backend akan memeriksa status pembayaran aktual
 *
 * ============================================================
 * UPLOAD BUKTI PEMBAYARAN (Payment Proof)
 * ============================================================
 * - Input: #proof (type=file, accept="image/*")
 * - Preview: <img> di dalam [data-upload]
 * - Validasi client-side:
 *   - Type: image/jpeg atau image/png
 *   - Size: 1 byte - 2 MB
 * - ObjectURL untuk preview: URL.createObjectURL(file)
 *   - onload: set selectedFile, show preview, set [data-has-image]
 *   - onerror: clearPreview, reset input
 * - Submit: FormData append booking_code + payment_proof (file)
 * - POST ke /api/bookings/payment-proof.php (multipart/form-data)
 * - Response sukses → redirect ke receipt.php
 *
 * ============================================================
 * MODAL PEMBATALAN ORDER
 * ============================================================
 * - Trigger: #cancel-btn (hanya jika tidak expired & tidak busy)
 * - Modal: #cancelModal dengan [data-open] attribute
 * - Form: textarea#reason (5-200 chars), quick reason chips[data-reason]
 * - Submit: POST /api/bookings/cancel.php (JSON)
 * - Response sukses → close modal → redirect ke order-detail.php
 * - Accessibility:
 *   - aria-hidden pada modal
 *   - Focus trap: focus ke reason saat buka, restore lastFocus saat tutup
 *   - Escape key tutup modal
 *   - Click overlay atau [data-close] tutup modal
 *   - Body overflow-hidden saat modal terbuka
 *
 * ============================================================
 * STATE MANAGEMENT
 * ============================================================
 * - previewUrl: string|null (ObjectURL untuk preview)
 * - selectedFile: File|null (file yang dipilih user)
 * - busy: boolean (lock saat request API)
 * - finished: boolean (flag transaksi selesai, hentikan timer)
 * - timer: interval ID untuk countdown
 * - lastFocus: Element|null (element focus sebelum modal buka)
 *
 * ============================================================
 * BFCACHE & VISIBILITY HANDLING
 * ============================================================
 * - pageshow event (event.persisted): reload jika dari bfcache
 * - visibilitychange: tick() saat tab visible kembali (sync countdown)
 * - Alasan: countdown timer harus akurat & sync dengan server
 *
 * ============================================================
 * KEAMANAN
 * ============================================================
 * - PHP Session = source of truth (server-side auth)
 * - Semua API: credentials: "same-origin" (PHPSESSID cookie)
 * - Server-side validasi: user hanya bisa bayar/cancel order sendiri
 * - Server-side validasi: hanya status "not-paid" yang bisa bayar/cancel
 * - File upload validasi tipe & ukuran di client & server
 * - Rate limiting di server
 * - Validasi client-side HANYA untuk UX, server WAJIB validasi ulang
 */

(() => {
    // ============================================================
    // HELPER & DOM ELEMENTS
    // ============================================================
    const $ = id => document.getElementById(id);

    // Data awal dari SSR
    const initialElement = $("initial-payment-data");

    // Guard: jika tidak di halaman payment, hentikan
    if (!initialElement) return;

    // Parse booking data dari JSON
    const booking = JSON.parse(initialElement.textContent);

    // UI Elements
    const countdown = $("countdown");
    const status = $("payment-status");
    const sendBtn = $("send-btn");
    const cancelBtn = $("cancel-btn");

    const proof = $("proof");
    const upload = proof.closest("[data-upload]");
    const preview = upload.querySelector("img");
    const proofField = proof.closest("[data-field]");

    // Modal cancel elements
    const modal = $("cancelModal");
    const reason = $("reason");
    const reasonField = reason.closest("[data-field]");
    const confirmCancel = $("confirm-cancel");

    // URL detail order (untuk redirect)
    const detailUrl =
        "/pages/order-detail.php?order=" +
        encodeURIComponent(booking.booking_code);

    // ============================================================
    // COUNTDOWN STATE
    // ============================================================
    const hasDeadline = booking.payment.seconds_left !== null;
    const initialSeconds = Number(booking.payment.seconds_left);
    const startedAt = performance.now();

    let timer = null;           // Interval ID
    let previewUrl = null;      // ObjectURL untuk preview
    let selectedFile = null;    // File yang dipilih user
    let busy = false;           // Lock saat request API
    let finished = false;       // Flag transaksi selesai

    // ============================================================
    // HELPER: HITUNG DETIK TERSISA
    // ============================================================
    /**
     * Hitung detik tersisa berdasarkan performance.now()
     * @returns {number} Detik tersisa (Infinity jika tidak ada deadline)
     */
    function secondsLeft() {
        if (!hasDeadline) return Infinity;

        const elapsed = Math.floor(
            (performance.now() - startedAt) / 1000
        );

        return Math.max(0, initialSeconds - elapsed);
    }

    // ============================================================
    // HELPER: NAVIGASI KE DETAIL ORDER
    // ============================================================
    function goToDetail() {
        finished = true;
        clearInterval(timer);
        location.replace(detailUrl);
    }

    // ============================================================
    // UPDATE BUTTON STATES
    // ============================================================
    /**
     * Update disabled state semua tombol berdasarkan kondisi saat ini
     */
    function updateButtons() {
        const expired = secondsLeft() <= 0;

        // Input file bukti pembayaran
        proof.disabled =
            busy || expired || !booking.is_payable;

        // Tombol kirim bukti
        sendBtn.disabled =
            busy || expired ||
            !booking.is_payable || !selectedFile;

        // Tombol batalkan order
        cancelBtn.disabled = busy || expired;
        confirmCancel.disabled = busy || expired;
    }

    // ============================================================
    // COUNTDOWN TIMER TICK
    // ============================================================
    /**
     * Update countdown display tiap detik
     * Trigger reload saat expired & tidak busy
     */
    function tick() {
        if (finished || !hasDeadline) return;

        const remaining = secondsLeft();
        const minutes = Math.floor(remaining / 60);
        const seconds = remaining % 60;

        // Format MM:SS
        countdown.textContent =
            String(minutes).padStart(2, "0") + ":" +
            String(seconds).padStart(2, "0");

        // Visual warning: <= 60 detik
        countdown.classList.toggle(
            "text-red-600",
            remaining <= 60
        );

        countdown.classList.toggle(
            "animate-pulse",
            remaining > 0 && remaining <= 60
        );

        // Expired handling
        if (remaining === 0) {
            updateButtons();

            if (!busy) {
                status.textContent = "Memeriksa status pembayaran...";

                // Server memeriksa status sebenarnya
                location.replace(
                    "/pages/payment.php?order=" +
                    encodeURIComponent(booking.booking_code)
                );
                finished = true;
                clearInterval(timer);
            }
        }
    }

    // ============================================================
    // ERROR MESSAGE HELPER
    // ============================================================
    /**
     * Set/tampilkan error pada field
     * @param {HTMLElement} field - Field container [data-field]
     * @param {string} message - Pesan error (kosong = sembunyikan)
     */
    function setError(field, message) {
        field.toggleAttribute(
            "data-invalid",
            Boolean(message)
        );

        field.querySelector("[data-error]").textContent =
            message;
    }

    // ============================================================
    // API REQUEST HELPER
    // ============================================================
    /**
     * POST request ke API bookings
     * @param {string} path - Path relatif (contoh: "payment-proof.php")
     * @param {FormData|Object} body - Request body
     * @param {boolean} isJson - True = JSON, False = FormData
     * @returns {Promise<any>} Response data
     */
    async function post(path, body, isJson = false) {
        const options = {
            method: "POST",
            credentials: "same-origin", // Kirim PHPSESSID
            body
        };

        if (isJson) {
            options.headers = {
                "Content-Type": "application/json"
            };
            options.body = JSON.stringify(body);
        }

        const response = await fetch(
            `/api/bookings/${path}`,
            options
        );

        // 401 = session expired
        if (response.status === 401) {
            location.replace("/pages/login.php");
            throw new Error("Sesi berakhir. Silakan login kembali.");
        }

        const result = await response.json();

        if (!response.ok || result.success !== true) {
            const error = new Error(
                result.message || "Permintaan gagal."
            );

            error.status = response.status;
            error.code = result.code;

            throw error;
        }

        return result.data;
    }

    // ============================================================
    // IMAGE PREVIEW HANDLING
    // ============================================================

    /**
     * Bersihkan preview gambar & revoke ObjectURL
     */
    function clearPreview() {
        if (previewUrl) {
            URL.revokeObjectURL(previewUrl);
            previewUrl = null;
        }

        preview.removeAttribute("src");
        preview.style.display = "none";

        upload.removeAttribute("data-has-image");

        selectedFile = null;
    }

    // File input change handler
    proof.addEventListener("change", () => {
        clearPreview();
        setError(proofField, "");

        const file = proof.files[0];

        if (!file) {
            updateButtons();
            return;
        }

        // Validasi tipe file (JPG/PNG only)
        if (!["image/jpeg", "image/png"].includes(file.type)) {
            setError(proofField, "Hanya file JPG dan PNG yang diterima.");
            proof.value = "";
            updateButtons();
            return;
        }

        // Validasi ukuran (max 2 MB)
        if (file.size < 1 || file.size > 2 * 1024 * 1024) {
            setError(proofField, "Ukuran gambar maksimal 2 MB.");
            proof.value = "";
            updateButtons();
            return;
        }

        // Buat ObjectURL untuk preview
        previewUrl = URL.createObjectURL(file);

        preview.onload = () => {
            selectedFile = file;

            preview.classList.remove("hidden");
            preview.style.display = "block";
            preview.style.width = "100%";
            preview.style.height = "100%";
            preview.style.objectFit = "contain";

            upload.setAttribute("data-has-image", "");

            updateButtons();
        };

        preview.onerror = () => {
            clearPreview();
            proof.value = "";

            setError(proofField, "Gambar tidak valid.");
            updateButtons();
        };

        preview.src = previewUrl;
        updateButtons();
    });

    // ============================================================
    // PAYMENT PROOF UPLOAD
    // ============================================================
    sendBtn.addEventListener("click", async () => {
        if (
            busy ||
            !selectedFile ||
            !booking.is_payable ||
            secondsLeft() <= 0
        ) return;

        busy = true;
        updateButtons();

        sendBtn.textContent = "Mengirim...";
        setError(proofField, "");

        try {
            // FormData untuk multipart upload
            const data = new FormData();

            data.append("booking_code", booking.booking_code);
            data.append("payment_proof", selectedFile);

            // Kirim ke API (FormData, bukan JSON)
            await post("payment-proof.php", data);

            finished = true;
            clearInterval(timer);

            // Redirect ke receipt
            window.location.replace("/pages/receipt.php?order=" + encodeURIComponent(booking.booking_code));

        } catch (error) {
            setError(proofField, error.message);

            // 409 = conflict (sudah dibayar/dibatalkan oleh user lain/race condition)
            if (error.status === 409) {
                location.reload();
                return;
            }

        } finally {
            busy = false;
            sendBtn.textContent = "Kirim Pembayaran";

            updateButtons();
            tick();
        }
    });

    // ============================================================
    // CANCEL ORDER MODAL
    // ============================================================

    let lastFocus = null; // Element focus sebelum modal buka

    /**
     * Buka/tutup modal pembatalan
     * @param {boolean} open - True = buka, False = tutup
     */
    function setModal(open) {
        modal.toggleAttribute("data-open", open);
        modal.setAttribute("aria-hidden", String(!open));

        document.body.classList.toggle("overflow-hidden", open);

        if (open) {
            lastFocus = document.activeElement;
            reason.focus(); // Focus ke textarea
        } else {
            lastFocus?.focus(); // Restore focus
        }
    }

    // Buka modal: tombol batalkan
    cancelBtn.addEventListener("click", () => {
        if (busy || secondsLeft() <= 0) return;

        setError(reasonField, "");
        setModal(true);
    });

    // Tutup modal: click overlay atau [data-close]
    modal.addEventListener("click", event => {
        if (
            event.target === modal ||
            event.target.closest("[data-close]")
        ) {
            if (!busy) setModal(false);
        }
    });

    // Tutup modal: Escape key
    document.addEventListener("keydown", event => {
        if (event.key === "Escape" && !busy) {
            setModal(false);
        }
    });

    // Quick reason chips
    modal.querySelectorAll("[data-reason]").forEach(chip => {
        chip.addEventListener("click", () => {
            reason.value = chip.dataset.reason;
            setError(reasonField, "");
            reason.focus();
        });
    });

    // Clear error saat user mengetik
    reason.addEventListener("input", () => {
        if (reason.value.trim().length >= 5) {
            setError(reasonField, "");
        }
    });

    // Confirm cancel
    confirmCancel.addEventListener("click", async () => {
        if (busy || secondsLeft() <= 0) return;

        const text = reason.value.trim();

        // Validasi panjang alasan (5-200 karakter)
        if (text.length < 5 || text.length > 200) {
            setError(
                reasonField,
                "Masukkan alasan pembatalan (5–200 karakter)."
            );

            return;
        }

        busy = true;
        updateButtons();

        confirmCancel.textContent = "Membatalkan...";

        try {
            // POST ke API cancel (JSON)
            await post(
                "cancel.php",
                {
                    booking_code: booking.booking_code,
                    reason: text
                },
                true // isJson = true
            );

            setModal(false);
            goToDetail();

        } catch (error) {
            setError(reasonField, error.message);

            if (error.status === 409) {
                location.reload();
                return;
            }

        } finally {
            busy = false;
            confirmCancel.textContent = "Batalkan Pesanan";

            updateButtons();
            tick();
        }
    });

    // ============================================================
    // INITIALIZATION
    // ============================================================
    updateButtons();

    if (hasDeadline) {
        timer = setInterval(tick, 1000);
        tick();
    }

    // ============================================================
    // BFCACHE & VISIBILITY HANDLING
    // ============================================================

    // Sync countdown saat tab visible kembali
    document.addEventListener("visibilitychange", () => {
        if (!document.hidden) tick();
    });

    // Reload jika halaman dimuat dari bfcache
    window.addEventListener("pageshow", event => {
        if (event.persisted) location.reload();
    });
})();