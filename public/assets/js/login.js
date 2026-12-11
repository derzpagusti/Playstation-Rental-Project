/**
 * NovaPS - Customer Login Page (login.js)
 *
 * Halaman login pelanggan dengan autentikasi berbasis PHP Session.
 * Menggunakan identifier (email/phone) + password, verifikasi profil lengkap.
 * Integrasi dengan session.js untuk state management dan Popup untuk notifikasi.
 *
 * @module pages/login
 * @version 1.0.0
 * @requires NovaPS namespace (dari session.js)
 * @requires Popup (dari popup.js)
 * @requires validation.js (declarative validation via data-validate)
 *
 * ============================================================
 * ALUR AUTENTIKASI
 * ============================================================
 * 1. User submit form #login-form (identifier + password)
 * 2. Client-side validation via validation.js (required, email/phone format)
 * 3. POST ke /api/auth/login.php dengan credentials: same-origin
 * 4. Server verifikasi → set PHPSESSID cookie (HttpOnly, Secure, SameSite)
 * 5. Response sukses: {user_id, full_name, phone, email, address, identity_status}
 * 6. Client: NovaPS.refreshSession() → verifikasi profil via /api/me/profile.php
 * 7. Jika identity_status !== "Verified" → redirect ke /pages/complete-profile.php
 * 8. Jika verified → redirect ke / (homepage) atau returnUrl dari query param
 *
 * ============================================================
 * IDENTIFIER (Email/Phone)
 * ============================================================
 * - Input name="identifier" menerima email ATAU nomor WhatsApp
 * - Server-side: cek apakah mengandung "@" → email, else → phone
 * - Client-side: validasi required saja (format dicek server)
 * - Placeholder: "Email atau Nomor WhatsApp"
 *
 * ============================================================
 * PASSWORD VISIBILITY TOGGLE
 * ============================================================
 * - Dihandle oleh password-toggle.js (shared module)
 * - Otomatis menambahkan tombol show/hide pada input[type="password"]
 * - Target: #login-form input[type="password"]
 *
 * ============================================================
 * KEAMANAN
 * ============================================================
 * - Semua fetch: credentials: "same-origin" (kirim PHPSESSID cookie)
 * - Password tidak pernah disimpan di memori client
 * - PHP Session = source of truth (server-side)
 * - CSRF protection via SameSite cookie + Same-Origin policy
 */

(function () {
    "use strict";

    // ============================================================
    // DOM ELEMENTS
    // ============================================================
    const form = document.getElementById("login-form");
    const submitBtn = document.getElementById("login-submit");
    const identifierInput = document.getElementById("identifier");
    const passwordInput = document.getElementById("password");
    const rememberCheckbox = document.getElementById("remember");
    const errorContainer = document.getElementById("login-error");

    // Guard: jika form tidak ditemukan (bukan halaman login), hentikan
    if (!form) return;

    // ============================================================
    // HELPER: Tampilkan/SEMBUNYIKAN error message
    // ============================================================
    /**
     * Tampilkan pesan error di container
     * @param {string} message - Pesan error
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
    // HELPER: Loading state pada submit button
    // ============================================================
    /**
     * Set loading state pada tombol submit
     * @param {boolean} loading - True = loading, false = normal
     */
    function setLoading(loading) {
        submitBtn.disabled = loading;
        submitBtn.textContent = loading ? "Memproses..." : "Masuk";
    }

    // ============================================================
    // RETURN URL HANDLING
    // ============================================================
    // Ambil returnUrl dari query parameter (untuk redirect setelah login)
    const urlParams = new URLSearchParams(window.location.search);
    const returnUrl = urlParams.get("returnUrl") || "/";

    // ============================================================
    // FORM SUBMIT HANDLER
    // ============================================================
    form.addEventListener("submit", async (event) => {
        event.preventDefault();
        hideError();

        // Validasi sederhana client-side (required)
        const identifier = identifierInput.value.trim();
        const password = passwordInput.value;

        if (!identifier || !password) {
            showError("Email/Telepon dan kata sandi wajib diisi.");
            return;
        }

        setLoading(true);

        try {
            // Kirim ke API login
            const response = await fetch("/api/auth/login.php", {
                method: "POST",
                credentials: "same-origin", // Kirim PHPSESSID cookie
                headers: {
                    "Content-Type": "application/json"
                },
                body: JSON.stringify({
                    identifier,
                    password,
                    remember: rememberCheckbox.checked // Extended session (30 hari)
                })
            });

            const result = await response.json();

            if (!response.ok || result.success !== true) {
                // Error dari server (invalid credentials, dll)
                throw new Error(result.message || "Login gagal. Periksa kredensial Anda.");
            }

            // Login sukses: refresh session untuk dapatkan profil lengkap
            const isAuthenticated = await NovaPS.refreshSession();

            if (!isAuthenticated) {
                throw new Error("Gagal memverifikasi sesi setelah login.");
            }

            // Cek status verifikasi identitas
            const user = NovaPS.getCurrentUser();

            if (user.identity_status !== "Verified") {
                // Belum verifikasi identitas → redirect ke complete-profile
                window.location.replace("/pages/complete-profile.php");
                return;
            }

            // Sudah verified → redirect ke returnUrl atau homepage
            window.location.replace(returnUrl);

        } catch (error) {
            console.error("Login error:", error);
            showError(error.message);
        } finally {
            setLoading(false);
        }
    });

    // ============================================================
    // REAL-TIME VALIDATION FEEDBACK
    // ============================================================
    // Sembunyikan error saat user mengetik
    [identifierInput, passwordInput].forEach(input => {
        input.addEventListener("input", () => {
            if (!errorContainer.hidden) {
                hideError();
            }
        });
    });

    // ============================================================
    // PASSWORD TOGGLE INIT
    // ============================================================
    // password-toggle.js berjalan otomatis via IIFE saat dimuat
    // Target: #login-form input[type="password"]
    // Tidak perlu inisialisasi manual di sini

})();