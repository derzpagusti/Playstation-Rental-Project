/**
 * NovaPS - Admin Login (admin-login-ssr.js)
 *
 * Halaman login admin dengan validasi username/password.
 * Fitur: form login sederhana, validasi sisi client, redirect ke dashboard,
 * pengecekan role admin/owner, integrasi PHP Session.
 *
 * @module admin/login
 * @version 1.0.0
 * @requires PHP Session (server-side auth)
 *
 * ============================================================
 * STRUKTUR FORM (HTML)
 * ============================================================
 * - #admin-login-form: form login
 * - #admin-username: input username (required)
 * - #admin-password: input password (required)
 * - #admin-login-error: container pesan error
 * - #admin-login-submit: button submit
 *
 * ============================================================
 * STATE MANAGEMENT
 * ============================================================
 * - submitting: boolean - lock saat request API login
 *
 * ============================================================
 * API ENDPOINTS
 * ============================================================
 * - POST /api/admin/login.php: autentikasi admin
 *   Body: {username, password}
 *   Response sukses: {success: true, data: {role: "admin"|"owner"}}
 *   Response gagal: {success: false, message: "..."}
 *   Header: Content-Type: application/json
 *
 * Semua request: credentials: "same-origin" (PHPSESSID cookie)
 * Cache: no-store
 *
 * ============================================================
 * FLOW KERJA
 * ============================================================
 * 1. Admin isi username & password -> klik Login
 * 2. Client-side validasi: username & password tidak kosong
 * 3. POST /api/admin/login.php dengan credentials
 * 4. Server validasi: cek username/password, role admin/owner
 * 5. Jika sukses: set PHP Session, redirect ke /admin/dashboard.php
 * 6. Jika gagal: tampilkan error di #admin-login-error
 *
 * ============================================================
 * KEAMANAN
 * ============================================================
 * - PHP Session = source of truth (server-side auth)
 * - Server-side validasi: hanya role admin/owner yang bisa login
 * - Password tidak disimpan di client
 * - Rate limiting di server (brute force protection)
 * - CSRF protection tidak diperlukan untuk login (stateless sampai session dibuat)
 * - Redirect ke login.php jika sudah login (dicek di server)
 *
 * ============================================================
 * ACCESSIBILITY & UX
 * ============================================================
 * - Label terhubung ke input (for/id)
 * - Enter key submit form
 * - Loading state: button disabled, text "Signing in..."
 * - Error state: pesan merah di bawah form
 * - Focus management: username focus saat load
 */

(() => {
    "use strict";

    // ============================================================
    // HELPER & DOM ELEMENTS
    // ============================================================
    const $ = id => document.getElementById(id);

    const form = $("admin-login-form");
    const usernameInput = $("admin-username");
    const passwordInput = $("admin-password");
    const errorEl = $("admin-login-error");
    const submitButton = $("admin-login-submit");

    // Guard: jika form tidak ada, hentikan
    if (!form) return;

    // State
    let submitting = false;  // Lock saat request API login

    // ============================================================
    // HELPER: TAMPILKAN ERROR
    // ============================================================
    /**
     * Tampilkan pesan error di form
     * @param {string} message - Pesan error (kosong = sembunyikan)
     */
    function showError(message) {
        errorEl.textContent = message;
        errorEl.hidden = message === "";
    }

    // ============================================================
    // EVENT LISTENER: FORM SUBMIT
    // ============================================================
    form.addEventListener("submit", async event => {
        event.preventDefault();

        // Prevent double submit
        if (submitting) return;

        const username = usernameInput.value.trim();
        const password = passwordInput.value;

        // Client-side validasi dasar
        if (!username || !password) {
            showError("Username dan password wajib diisi.");
            return;
        }

        submitting = true;
        submitButton.disabled = true;
        submitButton.textContent = "Signing in...";
        showError("");

        try {
            const response = await fetch(
                "/api/admin/login.php",
                {
                    method: "POST",
                    credentials: "same-origin",
                    cache: "no-store",
                    headers: {
                        "Content-Type": "application/json"
                    },
                    body: JSON.stringify({ username, password })
                }
            );

            const result = await response.json();

            // Handle auth error (session expired, dst)
            if (response.status === 401 || response.status === 403) {
                throw new Error(result.message || "Sesi tidak valid. Silakan login kembali.");
            }

            // Validasi response sukses
            if (!response.ok || result.success !== true) {
                throw new Error(result.message || "Login gagal. Periksa kredensial Anda.");
            }

            // Validasi role: hanya admin/owner
            const role = result.data?.role;
            if (role !== "admin" && role !== "owner") {
                throw new Error("Akses ditolak. Hanya admin yang diperbolehkan.");
            }

            // Sukses: redirect ke dashboard admin
            location.replace("/admin/dashboard.php");

        } catch (error) {
            showError(error.message);
        } finally {
            submitting = false;
            submitButton.disabled = false;
            submitButton.textContent = "Sign In";
        }
    });

    // ============================================================
    // INITIALIZATION: FOCUS USERNAME
    // ============================================================
    // Fokus ke input username saat halaman dimuat untuk UX yang lebih baik
    usernameInput.focus();

})();