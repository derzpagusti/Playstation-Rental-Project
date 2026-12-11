/**
 * NovaPS - Forgot Password Page (forgot-password.js)
 *
 * Halaman manajemen kata sandi: Lupa PIN Recovery, Reset PIN, Ganti Password.
 * Tiga mode operasi dikontrol via query parameter ?mode=pin|reset|change
 * Integrasi: validation.js (declarative), Popup (notifikasi), session.js (auth check).
 *
 * @module pages/forgot-password
 * @version 1.0.0
 * @requires NovaPS namespace (session.js)
 * @requires Popup (popup.js)
 * @requires validation.js (data-validate rules)
 *
 * ============================================================
 * MODE OPERASI (Query Parameter ?mode=)
 * ============================================================
 * 1. mode=pin (default): Lupa PIN Recovery
 *    - User masukkan email/phone → kirim PIN recovery ke WhatsApp/Email
 *    - Form: identifier (required, email/phone)
 *    - Endpoint: POST /api/auth/forgot-pin.php
 *
 * 2. mode=reset: Reset PIN Recovery (setelah menerima PIN via WA/Email)
 *    - User masukkan PIN 6 digit + PIN baru + konfirmasi
 *    - Validasi: recoveryPin (6 digit, bukan pola lemah), matchPin
 *    - Endpoint: POST /api/auth/reset-pin.php
 *
 * 3. mode=change: Ganti Password (user sudah login)
 *    - Butuh autentikasi (protected page via session.js data-require-login)
 *    - Form: password_lama (required), password_baru (required, password, different), konfirmasi (match)
 *    - Endpoint: POST /api/auth/change-password.php
 *
 * ============================================================
 * ALUR MODE PIN (Lupa PIN Recovery)
 * ============================================================
 * 1. User isi identifier (email/WA) → submit
 * 2. Client validation: required
 * 3. POST /api/auth/forgot-pin.php {identifier}
 * 4. Server: generate PIN 6 digit, kirim via WA/Email, simpan hash di DB
 * 5. Response sukses → Popup.success → redirect ke ?mode=reset
 *
 * ============================================================
 * ALUR MODE RESET (Reset PIN Recovery)
 * ============================================================
 * 1. User isi: pin_recovery (6 digit), pin_baru (6 digit, strong), konfirmasi_pin
 * 2. Client validation: required, recoveryPin, matchPin
 * 3. POST /api/auth/reset-pin.php {pin_recovery, pin_baru}
 * 4. Server: verifikasi PIN hash, update pin_recovery user
 * 5. Response sukses → Popup.success → redirect ke /pages/login.php
 *
 * ============================================================
 * ALUR MODE CHANGE (Ganti Password - Butuh Login)
 * ============================================================
 * 1. Protected page: session.js cek authentication (redirect ke login jika guest)
 * 2. User isi: password_lama, password_baru, konfirmasi_password_baru
 * 3. Client validation: required, password (min 8+1digit), different, match
 * 4. POST /api/auth/change-password.php {current_password, new_password}
 * 5. Server: verifikasi password lama, hash password baru, update
 * 6. Response sukses → Popup.success → stay di halaman (atau redirect)
 *
 * ============================================================
 * PASSWORD VISIBILITY TOGGLE
 * ============================================================
 * - Dihandle oleh password-toggle.js (shared module)
 * - Target: #forgot-password-form input[type="password"] (semua mode)
 * - Otomatis menambahkan tombol show/hide
 *
 * ============================================================
 * VALIDASI RULES PER MODE
 * ============================================================
 * mode=pin:
 *   - identifier: required
 *
 * mode=reset:
 *   - pin_recovery: required recoveryPin
 *   - pin_baru: required recoveryPin
 *   - konfirmasi_pin: required matchPin (#pin_baru)
 *
 * mode=change:
 *   - password_lama: required
 *   - password_baru: required password different (#password_lama)
 *   - konfirmasi_password_baru: required match (#password_baru)
 *
 * ============================================================
 * KEAMANAN
 * ============================================================
 * - PIN Recovery: 6 digit, validasi pola lemah di client (recoveryPin rule)
 * - Server-side: PIN di-hash (bcrypt/argon2) sebelum simpan
 * - Rate limiting di server (max 3 request/jam per identifier)
 * - Change password butuh password lama (re-authentication)
 * - Semua fetch: credentials: "same-origin" (PHPSESSID)
 * - Validasi client-side HANYA untuk UX, server WAJIB validasi ulang
 */

(function () {
    "use strict";

    // ============================================================
    // MODE DETECTION
    // ============================================================
    const urlParams = new URLSearchParams(window.location.search);
    const mode = urlParams.get("mode") || "pin"; // default: pin

    // ============================================================
    // DOM ELEMENTS (Common)
    // ============================================================
    const form = document.getElementById("forgot-password-form");
    const submitBtn = document.getElementById("fp-submit");
    const errorContainer = document.getElementById("fp-error");
    const modeTitle = document.getElementById("fp-mode-title");
    const modeDescription = document.getElementById("fp-mode-description");

    // Guard: jika form tidak ditemukan, hentikan
    if (!form) return;

    // ============================================================
    // MODE-SPECIFIC ELEMENTS & CONFIG
    // ============================================================
    let currentConfig = {};
    let currentEndpoint = "";
    let currentSuccessMessage = "";
    let currentRedirectUrl = "";

    // Konfigurasi per mode
    const modeConfigs = {
        pin: {
            title: "Lupa PIN Recovery",
            description: "Masukkan email atau nomor WhatsApp terdaftar. Kami akan mengirimkan PIN recovery 6 digit ke WhatsApp/Email Anda.",
            endpoint: "/api/auth/forgot-pin.php",
            successMessage: "PIN recovery telah dikirim ke WhatsApp/Email Anda. Silakan cek dan masukkan PIN di halaman selanjutnya.",
            redirectUrl: "?mode=reset",
            fields: {
                identifier: { required: true }
            }
        },
        reset: {
            title: "Reset PIN Recovery",
            description: "Masukkan PIN recovery 6 digit yang Anda terima, lalu buat PIN recovery baru.",
            endpoint: "/api/auth/reset-pin.php",
            successMessage: "PIN recovery berhasil direset. Silakan login dengan PIN baru Anda.",
            redirectUrl: "/pages/login.php",
            fields: {
                pin_recovery: { required: true, recoveryPin: true },
                pin_baru: { required: true, recoveryPin: true },
                konfirmasi_pin: { required: true, matchPin: "#pin_baru" }
            }
        },
        change: {
            title: "Ganti Password",
            description: "Masukkan password lama Anda, lalu buat password baru yang berbeda.",
            endpoint: "/api/auth/change-password.php",
            successMessage: "Password berhasil diubah. Silakan login kembali dengan password baru.",
            redirectUrl: "/pages/login.php",
            fields: {
                password_lama: { required: true },
                password_baru: { required: true, password: true, different: "#password_lama" },
                konfirmasi_password_baru: { required: true, match: "#password_baru" }
            }
        }
    };

    // Set konfigurasi berdasarkan mode
    currentConfig = modeConfigs[mode] || modeConfigs.pin;

    // Update UI title & description
    if (modeTitle) modeTitle.textContent = currentConfig.title;
    if (modeDescription) modeDescription.textContent = currentConfig.description;

    currentEndpoint = currentConfig.endpoint;
    currentSuccessMessage = currentConfig.successMessage;
    currentRedirectUrl = currentConfig.redirectUrl;

    // ============================================================
    // HELPER: Error Display
    // ============================================================
    /**
     * Tampilkan pesan error
     * @param {string} message
     */
    function showError(message) {
        errorContainer.textContent = message;
        errorContainer.hidden = false;
    }

    /**
     * Sembunyikan pesan error
     */
    function hideError() {
        errorContainer.hidden = true;
        errorContainer.textContent = "";
    }

    // ============================================================
    // HELPER: Loading State
    // ============================================================
    /**
     * Set loading state pada tombol submit
     * @param {boolean} loading
     */
    function setLoading(loading) {
        submitBtn.disabled = loading;
        submitBtn.textContent = loading ? "Memproses..." : getSubmitButtonText();
    }

    /**
     * Dapatkan teks tombol submit berdasarkan mode
     * @returns {string}
     */
    function getSubmitButtonText() {
        switch (mode) {
            case "pin": return "Kirim PIN Recovery";
            case "reset": return "Reset PIN";
            case "change": return "Ubah Password";
            default: return "Kirim";
        }
    }

    // Set initial button text
    submitBtn.textContent = getSubmitButtonText();

    // ============================================================
    // BUILD PAYLOAD BASED ON MODE
    // ============================================================
    /**
     * Bangun payload request berdasarkan mode dan form data
     * @returns {Object} Payload untuk API
     */
    function buildPayload() {
        const formData = new FormData(form);
        const payload = {};

        switch (mode) {
            case "pin":
                payload.identifier = formData.get("identifier").trim();
                break;

            case "reset":
                payload.pin_recovery = formData.get("pin_recovery").trim();
                payload.pin_baru = formData.get("pin_baru").trim();
                break;

            case "change":
                payload.current_password = formData.get("password_lama");
                payload.new_password = formData.get("password_baru");
                break;
        }

        return payload;
    }

    // ============================================================
    // FORM SUBMIT HANDLER
    // ============================================================
    form.addEventListener("submit", async (event) => {
        event.preventDefault();
        hideError();

        // Validasi sederhana: cek field required (validation.js handle real-time)
        const payload = buildPayload();

        // Cek field kosong untuk required fields
        for (const [key, value] of Object.entries(payload)) {
            if (value === "" || value === undefined || value === null) {
                showError("Semua field wajib diisi.");
                return;
            }
        }

        setLoading(true);

        try {
            // Kirim ke API sesuai mode
            const response = await fetch(currentEndpoint, {
                method: "POST",
                credentials: "same-origin", // Kirim PHPSESSID (penting untuk mode=change)
                headers: {
                    "Content-Type": "application/json"
                },
                body: JSON.stringify(payload)
            });

            const result = await response.json();

            if (!response.ok || result.success !== true) {
                throw new Error(result.message || "Permintaan gagal. Silakan coba lagi.");
            }

            // Sukses
            await Popup.success(currentSuccessMessage, "Berhasil");

            // Redirect setelah delay singkat (biarkan user baca popup)
            setTimeout(() => {
                window.location.replace(currentRedirectUrl);
            }, 1500);

        } catch (error) {
            console.error(`Forgot password (${mode}) error:`, error);
            showError(error.message);
        } finally {
            setLoading(false);
        }
    });

    // ============================================================
    // REAL-TIME ERROR CLEARING
    // ============================================================
    form.querySelectorAll("input").forEach(input => {
        input.addEventListener("input", () => {
            if (!errorContainer.hidden) {
                hideError();
            }
        });
    });

    // ============================================================
    // VALIDATION INIT
    // ============================================================
    // validation.js (NovaPS.initForm) dijalankan via inline script di HTML
    // dengan konfigurasi rules sesuai mode.
    // Atau bisa inisialisasi manual di sini jika diperlukan:
    // NovaPS.initForm(form, async (validForm) => { ... });
    // Namun pada halaman ini, submit handler manual di atas digunakan.

})();