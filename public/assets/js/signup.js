/**
 * NovaPS - Customer Sign Up Page (signup.js)
 *
 * Halaman registrasi pelanggan baru dengan upload KTP (identity document).
 * Flow: Validasi form → Upload file → Konversi ke Data URL (base64) → Kirim ke API.
 * Integrasi: validation.js (declarative), image.js (resize + base64), Popup (notifikasi).
 *
 * @module pages/signup
 * @version 1.0.0
 * @requires NovaPS namespace (session.js)
 * @requires Popup (popup.js)
 * @requires validation.js (data-validate rules)
 * @requires image.js (NovaPS.imageToDataUrl)
 *
 * ============================================================
 * ALUR REGISTRASI
 * ============================================================
 * 1. User isi form: nama lengkap, email, WhatsApp, password, konfirmasi password
 * 2. Upload KTP (input type=file, accept=image/*, max 5MB) - REQUIRED
 * 3. Client-side validation via validation.js:
 *    - required, email, phone, password, match (confirm), file (KTP)
 * 4. Preview KTP: ObjectURL → <img> (revoke setelah load)
 * 5. Submit: image.js → resize max 800px → base64 JPEG 80% quality
 * 6. POST ke /api/auth/register.php dengan FormData (JSON body):
 *    {full_name, email, phone, password, identity_doc: "data:image/jpeg;base64,..."}
 * 7. Server: simpan user, status identity_status = "Pending"
 * 8. Response sukses → Popup.success → redirect ke /pages/login.php
 *
 * ============================================================
 * FILE UPLOAD & PREVIEW
 * ==================================================----------
 * - Input: #identity-doc (type=file, accept=image/*)
 * - Preview container: #ktp-preview (hidden by default)
 * - Preview image: #ktp-preview-img
 * - On change:
 *    a. Validasi file (type image/*, size <= 5MB) via validation.js rule "file"
 *    b. Buat Object URL: URL.createObjectURL(file)
 *    c. Set ke img.src, show preview container
 *    d. img.onload → URL.revokeObjectURL() (bebaskan memori)
 * - On submit: NovaPS.imageToDataUrl(file, 800) → Promise<DataURL>
 *
 * ============================================================
 * PASSWORD VISIBILITY TOGGLE
 * ============================================================
 * - Dihandle oleh password-toggle.js (shared module)
 * - Target: #signup-form input[type="password"] (password & confirm)
 * - Otomatis menambahkan tombol show/hide
 *
 * ============================================================
 * VALIDASI RULES (via data-validate)
 * ============================================================
 * - full_name: required
 * - email: required email
 * - phone: required phone (WA Indonesia format)
 * - password: required password (min 8 char + 1 digit)
 * - confirm_password: required match (#password)
 * - identity_doc: required file (image/*, max 5MB)
 *
 * ============================================================
 * KEAMANAN
 * ============================================================
 * - Validasi client-side HANYA untuk UX
 * - Server-side validation WAJIB di PHP (functions/*, API endpoints)
 * - Password tidak pernah di-log atau disimpan di client
 * - File KTP dikonversi base64 di client → kirim sebagai string JSON
 * - Base64 overhead ~33% - acceptable untuk demo/localStorage
 * - Production: upload langsung ke server (multipart/form-data)
 */

(function () {
    "use strict";

    // ============================================================
    // DOM ELEMENTS
    // ============================================================
    const form = document.getElementById("signup-form");
    const submitBtn = document.getElementById("signup-submit");
    const fileInput = document.getElementById("identity-doc");
    const previewContainer = document.getElementById("ktp-preview");
    const previewImg = document.getElementById("ktp-preview-img");
    const errorContainer = document.getElementById("signup-error");

    // Guard: jika form tidak ditemukan, hentikan
    if (!form) return;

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
        submitBtn.textContent = loading ? "Memproses..." : "Daftar";
    }

    // ============================================================
    // FILE PREVIEW HANDLER
    // ============================================================
    // Tampilkan preview KTP saat user memilih file
    fileInput.addEventListener("change", function () {
        const file = this.files[0];

        if (!file) {
            // Tidak ada file → sembunyikan preview
            previewContainer.hidden = true;
            previewImg.src = "";
            return;
        }

        // Validasi tipe file (image/*)
        if (!file.type.startsWith("image/")) {
            showError("File harus berupa gambar (JPG, PNG, WebP).");
            this.value = ""; // Reset input
            return;
        }

        // Validasi ukuran (max 5MB)
        if (file.size > 5 * 1024 * 1024) {
            showError("Ukuran file maksimal 5 MB.");
            this.value = "";
            return;
        }

        // Buat Object URL untuk preview
        const objectUrl = URL.createObjectURL(file);

        // Set ke image element
        previewImg.src = objectUrl;
        previewContainer.hidden = false;

        // Revoke Object URL setelah image load (hemat memori)
        previewImg.onload = function () {
            URL.revokeObjectURL(objectUrl);
        };

        // Error handling untuk image load
        previewImg.onerror = function () {
            URL.revokeObjectURL(objectUrl);
            showError("Gagal memuat preview gambar.");
            previewContainer.hidden = true;
            fileInput.value = "";
        };

        hideError();
    });

    // ============================================================
    // FORM SUBMIT HANDLER
    // ============================================================
    form.addEventListener("submit", async (event) => {
        event.preventDefault();
        hideError();

        // Validasi file KTP wajib dipilih
        if (!fileInput.files[0]) {
            showError("KTP/wajah wajib diupload.");
            return;
        }

        setLoading(true);

        try {
            // Konversi file ke Data URL (resize max 800px, JPEG 80% quality)
            // Menggunakan NovaPS.imageToDataUrl dari image.js
            const identityDocBase64 = await NovaPS.imageToDataUrl(fileInput.files[0], 800);

            // Siapkan payload registrasi
            const payload = {
                full_name: document.getElementById("full_name").value.trim(),
                email: document.getElementById("email").value.trim(),
                phone: document.getElementById("phone").value.trim(),
                password: document.getElementById("password").value,
                identity_doc: identityDocBase64 // Data URL base64
            };

            // Kirim ke API register
            const response = await fetch("/api/auth/register.php", {
                method: "POST",
                credentials: "same-origin",
                headers: {
                    "Content-Type": "application/json"
                },
                body: JSON.stringify(payload)
            });

            const result = await response.json();

            if (!response.ok || result.success !== true) {
                throw new Error(result.message || "Registrasi gagal. Silakan coba lagi.");
            }

            // Registrasi sukses
            await Popup.success(
                "Akun berhasil dibuat! Silakan login dengan akun baru Anda.",
                "Registrasi Berhasil"
            );

            // Redirect ke halaman login
            window.location.replace("/pages/login.php");

        } catch (error) {
            console.error("Signup error:", error);
            showError(error.message);
        } finally {
            setLoading(false);
        }
    });

    // ============================================================
    // REAL-TIME ERROR CLEARING
    // ============================================================
    // Sembunyikan error saat user mulai mengetik/mengubah field
    form.querySelectorAll("input, select").forEach(input => {
        input.addEventListener("input", () => {
            if (!errorContainer.hidden) {
                hideError();
            }
        });

        // Untuk file input, gunakan event change
        if (input.type === "file") {
            input.addEventListener("change", () => {
                if (!errorContainer.hidden) {
                    hideError();
                }
            });
        }
    });

    // ============================================================
    // VALIDATION INIT
    // ============================================================
    // validation.js (NovaPS.initForm) dijalankan otomatis via inline script di HTML
    // Atau bisa dipanggil manual di sini jika diperlukan:
    // NovaPS.initForm(form, async (validForm) => { ... });
    // Namun pada halaman ini, submit handler manual di atas digunakan
    // karena butuh konversi file ke base64 sebelum submit.

})();