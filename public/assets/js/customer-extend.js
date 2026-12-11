/**
 * NovaPS - Customer Rental Extension (customer-extend.js)
 *
 * Modal untuk memperpanjang rental pelanggan.
 * Flow 2 tahap:
 *   1. Request Extension: pilih hari tambahan -> POST /api/rentals/extend-request.php
 *   2. Payment Proof: upload bukti transfer -> POST /api/rentals/extension-payment-proof.php
 * Fitur: countdown timer pembayaran (5 menit), preview bukti pembayaran,
 * validasi file (JPG/PNG max 2MB), integrasi Popup untuk notifikasi sukses.
 *
 * @module customer/extend
 * @version 1.0.0
 * @requires NovaPS namespace (session.js - auth check via data-require-login di HTML)
 * @requires Popup (popup.js - notifikasi sukses)
 *
 * ============================================================
 * STRUKTUR MODAL (HTML)
 * ============================================================
 * - #extend-modal: container modal (hidden default)
 * - #extend-request-form: form tahap 1 (pilih hari)
 * - #extend-payment-form: form tahap 2 (upload bukti)
 * - [data-extend-open]: button trigger pada rental card
 *   - data-rental-id: ID rental
 *   - data-price: harga per hari
 *   - data-device: nama device
 *   - data-max-days: maksimal hari perpanjangan
 *   - data-extension-id: ID perpanjangan (jika sudah ada)
 *   - data-extra-days: hari tambahan (jika sudah ada)
 *   - data-created-at: timestamp created (jika sudah ada)
 *
 * ============================================================
 * STATE MANAGEMENT
 * ============================================================
 * - rentalId: number|null (ID rental yang diperpanjang)
 * - extensionId: number|null (ID extension dari server)
 * - deadline: number (timestamp ms deadline pembayaran)
 * - pricePerDay: number (harga per hari dari data attribute)
 * - busy: boolean (lock saat request API)
 * - timerId: number|null (interval ID countdown)
 * - previewUrl: string|null (ObjectURL untuk preview bukti)
 *
 * ============================================================
 * TAHAP 1: REQUEST EXTENSION
 * ============================================================
 * - Dropdown hari: 1 sampai maxDays (dari data-max-days)
 * - Harga: pricePerDay * hari (real-time update via updatePrice)
 * - Submit: POST /api/rentals/extend-request.php (JSON)
 *   {rental_id, extra_days}
 * - Response sukses: data {extension_id, extra_days, payment_expires_at, total_cost?}
 * - Pindah ke tahap 2: showPayment(data)
 *
 * ============================================================
 * TAHAP 2: PAYMENT PROOF UPLOAD
 * ============================================================
 * - Countdown timer: 5 menit dari payment_expires_at
 * - Menggunakan Date.now() (bukan performance.now) karena deadline dari server
 * - Format: MM:SS
 * - Saat expired: disable submit, tampilkan error, clear interval
 * - File input: #extend-proof (accept="image/*")
 * - Preview: ObjectURL, validasi JPG/PNG max 2MB
 * - Submit: FormData {extension_id, payment_proof} -> POST /api/rentals/extension-payment-proof.php
 * - Response sukses: Popup.success + location.reload()
 *
 * ============================================================
 * MODAL HANDLING
 * ============================================================
 * - openModal(button): set rentalId, pricePerDay, render dropdown, show modal
 * - closeModal(): hide modal, clear timer, clear preview, reset forms
 * - Click overlay / Escape key: closeModal (jika !busy)
 * - Focus management: select.focus() saat buka request form
 *
 * ============================================================
 * KEAMANAN
 * ============================================================
 * - PHP Session = source of truth (server-side auth)
 * - Semua API: credentials: "same-origin" (PHPSESSID cookie)
 * - Server-side validasi: user hanya extend rental sendiri
 * - Server-side validasi: rental status harus "Rented"
 * - Server-side validasi: max hari sesuai konfigurasi
 * - File upload validasi tipe & ukuran di client & server
 * - Rate limiting di server
 * - Validasi client-side HANYA untuk UX, server WAJIB validasi ulang
 */

(() => {
    "use strict";

    // ============================================================
    // HELPER & DOM ELEMENTS
    // ============================================================
    const $ = id => document.getElementById(id);
    const modal = $("extend-modal");

    // Guard: jika modal tidak ada, hentikan
    if (!modal) return;

    const requestForm = $("extend-request-form");
    const paymentForm = $("extend-payment-form");

    // State
    let rentalId = null;
    let extensionId = null;
    let deadline = 0;
    let pricePerDay = 0;
    let busy = false;
    let timerId = null;
    let previewUrl = null;

    // ============================================================
    // HELPER: FORMAT RUPIAH
    // ============================================================
    /**
     * Format angka ke Rupiah Indonesia
     * @param {number} amount - Jumlah uang
     * @returns {string} "Rp 10.000"
     */
    const money = amount =>
        new Intl.NumberFormat("id-ID", {
            style: "currency",
            currency: "IDR",
            maximumFractionDigits: 0
        }).format(amount);

    // ============================================================
    // HELPER: API RESPONSE HANDLING
    // ============================================================
    /**
     * Parse JSON response & validasi success
     * @param {Response} response - Fetch response
     * @returns {Promise<any>} result.data
     * @throws {Error} Jika response tidak ok atau success !== true
     */
    async function readJSON(response) {
        const result = await response.json();

        if (!response.ok || result.success !== true) {
            throw new Error(
                result.message || "Permintaan gagal diproses."
            );
        }

        return result.data;
    }

    // ============================================================
    // HELPER: ERROR DISPLAY
    // ============================================================
    /**
     * Tampilkan error di modal
     * @param {string} message - Pesan error (kosong = sembunyikan)
     */
    function showError(message) {
        $("extend-error").textContent = message;
    }

    // ============================================================
    // HELPER: UPDATE HARGA (TAHAP 1)
    // ============================================================
    /**
     * Update tampilan harga berdasarkan hari yang dipilih
     */
    function updatePrice() {
        const days = Number($("extend-days").value);

        $("extend-price").textContent =
            `Biaya Tambahan: ${money(pricePerDay * days)}`;
    }

    // ============================================================
    // HELPER: COUNTDOWN TIMER (TAHAP 2)
    // ============================================================
    /**
     * Update countdown timer pembayaran
     * Menggunakan Date.now() karena deadline dari server (ISO string)
     */
    function updateTimer() {
        const seconds = Math.max(
            0,
            Math.ceil((deadline - Date.now()) / 1000)
        );

        $("extend-payment-timer").textContent =
            `Batas pembayaran: ${String(Math.floor(seconds / 60)).padStart(2, "0")}:${String(seconds % 60).padStart(2, "0")}`;

        // Disable submit jika expired atau busy
        $("extend-upload-submit").disabled =
            seconds === 0 || busy;

        // Expired handling
        if (seconds === 0) {
            showError("Batas pembayaran telah habis. Silakan ajukan kembali.");
            clearInterval(timerId);
            timerId = null;
        }
    }

    // ============================================================
    // TAHAP 2: TAMPILKAN FORM PEMBAYARAN
    // ============================================================
    /**
     * Pindah ke tahap pembayaran setelah request extension sukses
     * @param {Object} data - Response dari extend-request.php
     *   {extension_id, extra_days, payment_expires_at, total_cost?}
     */
    function showPayment(data) {
        extensionId = Number(data.extension_id);

        // Tampilkan total biaya
        if (data.total_cost !== undefined) {
            $("extend-payment-amount").textContent =
                money(Number(data.total_cost));
        } else {
            $("extend-payment-amount").textContent =
                money(pricePerDay * Number(data.extra_days));
        }

        // Deadline dari server (ISO string -> timestamp ms)
        deadline = Date.parse(data.payment_expires_at);

        // Switch form
        requestForm.hidden = true;
        paymentForm.hidden = false;

        // Start countdown
        clearInterval(timerId);
        timerId = setInterval(updateTimer, 1000);
        updateTimer();
    }

    // ============================================================
    // PROOF PREVIEW HANDLING
    // ============================================================
    /**
     * Bersihkan preview bukti pembayaran
     */
    function clearProofPreview() {
        const image = $("extend-preview-image");

        if (previewUrl !== null) {
            URL.revokeObjectURL(previewUrl);
            previewUrl = null;
        }

        image.removeAttribute("src");

        $("extend-proof").value = "";
        $("extend-file-name").textContent = "";
        $("extend-preview-wrapper").hidden = true;
    }

    /**
     * Update preview bukti pembayaran saat file dipilih
     * Validasi: JPG/PNG, max 2MB
     */
    function updateProofPreview() {
        const file = $("extend-proof").files[0];

        // Bersihkan preview lama tanpa menghapus pilihan baru
        if (previewUrl !== null) {
            URL.revokeObjectURL(previewUrl);
            previewUrl = null;
        }

        $("extend-preview-image").removeAttribute("src");
        $("extend-preview-wrapper").hidden = true;
        $("extend-file-name").textContent = "";

        if (!file) return;

        const allowedTypes = [
            "image/jpeg",
            "image/png"
        ];

        // Validasi tipe file
        if (!allowedTypes.includes(file.type)) {
            clearProofPreview();
            showError("File harus berupa JPG atau PNG.");
            return;
        }

        // Validasi ukuran (max 2 MB)
        if (file.size === 0 || file.size > 2 * 1024 * 1024) {
            clearProofPreview();
            showError("Ukuran gambar maksimal 2 MB.");
            return;
        }

        showError("");

        // Buat ObjectURL untuk preview
        previewUrl = URL.createObjectURL(file);

        $("extend-preview-image").src = previewUrl;
        $("extend-file-name").textContent =
            `${file.name} · ${(file.size / 1024).toFixed(1)} KB`;

        $("extend-preview-wrapper").hidden = false;
    }

    // ============================================================
    // MODAL OPEN / CLOSE
    // ============================================================
    /**
     * Buka modal perpanjangan rental
     * @param {HTMLButtonElement} button - Trigger button dengan data attributes
     */
    function openModal(button) {
        rentalId = Number(button.dataset.rentalId);
        pricePerDay = Number(button.dataset.price);

        $("extend-device").textContent = button.dataset.device;
        $("extend-error").textContent = "";
        clearProofPreview();

        requestForm.hidden = false;
        paymentForm.hidden = true;

        // Render dropdown hari (1 sampai maxDays)
        const select = $("extend-days");
        select.replaceChildren();

        const maxDays = Number(button.dataset.maxDays);

        for (let days = 1; days <= maxDays; days++) {
            const option = new Option(
                `${days} hari`,
                String(days)
            );

            select.add(option);
        }

        updatePrice();

        modal.hidden = false;

        // Jika sudah ada extension_id (sudah request tapi belum bayar)
        if (button.dataset.extensionId) {
            const createdAt = Date.parse(button.dataset.createdAt);

            showPayment({
                extension_id: button.dataset.extensionId,
                extra_days: Number(button.dataset.extraDays),
                payment_expires_at: new Date(
                    createdAt + 5 * 60 * 1000 // 5 menit dari created
                ).toISOString()
            });
        } else {
            select.focus(); // Fokus ke dropdown hari
        }
    }

    /**
     * Tutup modal & bersihkan state
     */
    function closeModal() {
        if (busy) return;

        clearProofPreview();

        modal.hidden = true;
        clearInterval(timerId);
        timerId = null;
    }

    // ============================================================
    // EVENT LISTENERS
    // ============================================================

    // Trigger buka modal dari rental cards
    document.querySelectorAll("[data-extend-open]")
        .forEach(button => {
            button.addEventListener("click", () => openModal(button));
        });

    // Tutup modal: button close
    $("extend-close").addEventListener("click", closeModal);

    // File input change: preview bukti
    $("extend-proof").addEventListener("change", updateProofPreview);

    // Hapus bukti
    $("extend-remove-proof").addEventListener("click", clearProofPreview);

    // Click overlay (modal background) untuk tutup
    modal.addEventListener("click", event => {
        if (event.target === modal) closeModal();
    });

    // Escape key tutup modal
    document.addEventListener("keydown", event => {
        if (event.key === "Escape" && !modal.hidden) {
            closeModal();
        }
    });

    // Dropdown hari change: update harga
    $("extend-days").addEventListener("change", updatePrice);

    // ============================================================
    // TAHAP 1 SUBMIT: REQUEST EXTENSION
    // ============================================================
    requestForm.addEventListener("submit", async event => {
        event.preventDefault();
        if (busy) return;

        busy = true;
        showError("");
        $("extend-request-submit").disabled = true;

        try {
            const response = await fetch(
                "/api/rentals/extend-request.php",
                {
                    method: "POST",
                    credentials: "same-origin",
                    headers: {
                        "Content-Type": "application/json"
                    },
                    body: JSON.stringify({
                        rental_id: rentalId,
                        extra_days: Number($("extend-days").value)
                    })
                }
            );

            const data = await readJSON(response);

            showPayment(data);

        } catch (error) {
            showError(error.message);
        } finally {
            busy = false;
            $("extend-request-submit").disabled = false;
            updateTimerIfPaymentOpen();
        }
    });

    /**
     * Update timer jika form pembayaran terbuka
     */
    function updateTimerIfPaymentOpen() {
        if (!paymentForm.hidden) updateTimer();
    }

    // ============================================================
    // TAHAP 2 SUBMIT: UPLOAD BUKTI PEMBAYARAN
    // ============================================================
    paymentForm.addEventListener("submit", async event => {
        event.preventDefault();
        if (busy || !extensionId) return;

        const file = $("extend-proof").files[0];

        if (!file) {
            showError("Pilih bukti pembayaran terlebih dahulu.");
            return;
        }

        // Validasi ulang (defense in depth)
        if (
            file.size > 2 * 1024 * 1024 ||
            !["image/jpeg", "image/png"].includes(file.type)
        ) {
            showError("File harus JPG/PNG maksimal 2 MB.");
            return;
        }

        busy = true;
        showError("");
        $("extend-upload-submit").disabled = true;

        try {
            const formData = new FormData();

            formData.append("extension_id", String(extensionId));
            formData.append("payment_proof", file);

            const response = await fetch(
                "/api/rentals/extension-payment-proof.php",
                {
                    method: "POST",
                    credentials: "same-origin",
                    body: formData
                }
            );

            await readJSON(response);

            // Sukses: notifikasi + reload halaman
            await Popup.success(
                "Bukti pembayaran berhasil dikirim. " +
                "Menunggu verifikasi admin.",
                "Bukti Pembayaran Terkirim"
            );

            location.reload();

        } catch (error) {
            showError(error.message);
        } finally {
            busy = false;
            updateTimerIfPaymentOpen();
        }
    });
})();