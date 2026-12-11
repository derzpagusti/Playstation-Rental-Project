/**
 * NovaPS - Shared Form Validation (validation.js)
 *
 * Validasi form deklaratif untuk: login, sign up, forgot password, my profile.
 * Input opt-in via atribut data-validate dengan rule terpisah spasi.
 * Rule pertama yang gagal menang (short-circuit).
 *
 * @module shared/validation
 * @version 1.0.0
 * @requires NovaPS namespace dari session.js
 * @exposes NovaPS.rules, NovaPS.checkField, NovaPS.initForm
 *
 * ============================================================
 * HTML STRUCTURE YANG DIHARAPKAN
 * ============================================================
 * <div data-field>                    <- Container field (untuk styling group-data-[invalid])
 *   <input data-validate="required email" data-match="#confirmPassword" />
 *   <span data-error></span>          <- Element pesan error
 * </div>
 *
 * - data-validate: daftar rule dipisah spasi (required, email, phone, password, match, different, file, recoveryPin, matchPin)
 * - data-match: selector untuk rule "match" (password confirmation)
 * - data-other: selector untuk rule "different" (new vs current password)
 * - [data-invalid] attribute di container → Tailwind group-data-[invalid]:border-red dst
 *
 * ============================================================
 * RULES (Aturan Validasi)
 * ============================================================
 * - required: tidak kosong (trim)
 * - email: format email sederhana
 * - phone: WA Indonesia (+62/62/0 + 8 + 7-12 digit)
 * - password: min 8 char + minimal 1 angka
 * - match: value === form.querySelector(data-match).value
 * - different: value !== form.querySelector(data-other).value
 * - file: required, type image/*, max 5MB
 * - recoveryPin: 6 digit, bukan pola lemah (sequential, repeated, common)
 * - matchPin: value === form.querySelector(data-match).value (untuk PIN)
 *
 * ============================================================
 * API
 * ============================================================
 * NovaPS.checkField(input, form) → boolean
 *   Validasi single field, update UI (data-invalid, data-error text)
 *
 * NovaPS.initForm(form, onValid) → void
 *   - Bind input/change event untuk validasi real-time
 *   - On submit: validasi semua, focus field pertama invalid, disable submit button, call onValid(form)
 *
 * ============================================================
 * CATATAN KEAMANAN
 * ============================================================
 * - Validasi client-side HANYA untuk UX, bukan keamanan
 * - Server-side validation WAJIB di PHP (functions/*, API endpoints)
 * - Password rule minimal (8 char + 1 digit) - server bisa lebih ketat
 */

(function () {
    // ============================================================
    // DEFINISI RULES
    // ============================================================
    /** @type {Object<string, Function>} */
    var rules = {
        /**
         * Required: tidak boleh kosong (setelah trim)
         * @param {string} v - Value input
         * @returns {string} Error message atau "" jika valid
         */
        required: function (v) {
            return v.trim() ? "" : "This field is required.";
        },

        /**
         * Email: format sederhana (non-RFC5322, cukup untuk UX)
         * @param {string} v
         * @returns {string}
         */
        email: function (v) {
            return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(v.trim())
                ? ""
                : "Enter a valid email address.";
        },

        /**
         * Phone: Nomor WhatsApp Indonesia
         * Format: +628xx, 628xx, 08xx (7-12 digit setelah 8)
         * @param {string} v
         * @returns {string}
         */
        phone: function (v) {
            return /^(\+62|62|0)8\d{7,12}$/.test(v.replace(/[\s-]/g, ""))
                ? ""
                : "Enter a valid WhatsApp number (e.g. 0812-3456-7890).";
        },

        /**
         * Password: minimal 8 karakter + minimal 1 angka
         * @param {string} v
         * @returns {string}
         */
        password: function (v) {
            return /^(?=.*\d).{8,}$/.test(v)
                ? ""
                : "Must have 8 characters & number.";
        },

        /**
         * Match: value harus sama dengan field lain (password confirmation)
         * @param {string} v - Value input ini
         * @param {HTMLInputElement} el - Element input ini
         * @param {HTMLFormElement} form - Form parent
         * @returns {string}
         */
        match: function (v, el, form) {
            return v === form.querySelector(el.dataset.match).value
                ? ""
                : "Passwords do not match.";
        },

        /**
         * Different: value harus BERBEDA dari field lain (new vs current password)
         * @param {string} v
         * @param {HTMLInputElement} el
         * @param {HTMLFormElement} form
         * @returns {string}
         */
        different: function (v, el, form) {
            return v !== form.querySelector(el.dataset.other).value
                ? ""
                : "New password must be different from your current password.";
        },

        /**
         * File: required, image/*, max 5MB
         * @param {string} v - Value (tidak dipakai, cek el.files)
         * @param {HTMLInputElement} el - Input type=file
         * @returns {string}
         */
        file: function (v, el) {
            var f = el.files[0];
            if (!f) return "Please upload your ID card.";
            if (!/^image\//.test(f.type)) return "The file must be an image.";
            if (f.size > 5 * 1024 * 1024) return "The image must be 5 MB or smaller.";
            return "";
        },

        /**
         * Recovery PIN: 6 digit, bukan pola lemah
         * - Bukan 6 digit sama (111111)
         * - Bukan sequential (123456, 654321, 012345, 543210)
         * - Bukan repeated pairs (121212, 112233, 123123)
         * - Bukan common (696969)
         * @param {string} v
         * @returns {string}
         */
        recoveryPin: function (v) {
            if (!/^[0-9]{6}$/.test(v)) {
                return "Recovery PIN must contain 6 digits.";
            }

            const weakPins = [
                "123456",
                "654321",
                "012345",
                "543210",
                "121212",
                "112233",
                "123123",
                "696969"
            ];

            if (
                new Set(v).size === 1 ||  // semua digit sama
                weakPins.includes(v)
            ) {
                return "Please choose a stronger recovery PIN.";
            }

            return "";
        },

        /**
         * Match PIN: sama seperti match tapi untuk recovery PIN
         * @param {string} v
         * @param {HTMLInputElement} el
         * @param {HTMLFormElement} form
         * @returns {string}
         */
        matchPin: function (v, el, form) {
            return v === form.querySelector(el.dataset.match).value
                ? ""
                : "Recovery PINs do not match.";
        },
    };

    // ============================================================
    // CORE: Validasi Single Field
    // ============================================================
    /**
     * Validasi satu field, update UI (data-invalid attribute + data-error text)
     * @param {HTMLInputElement} el - Input element
     * @param {HTMLFormElement} form - Form parent
     * @returns {boolean} True jika valid
     */
    function checkField(el, form) {
        // Pisahkan rules by space
        var names = el.dataset.validate.split(" ");
        var msg = "";

        // Short-circuit: rule pertama yang gagal menang
        for (var i = 0; i < names.length && !msg; i++) {
            msg = rules[names[i]](el.value, el, form);
        }

        // Container [data-field] untuk styling group-data-[invalid]
        var field = el.closest("[data-field]");
        // Toggle attribute untuk Tailwind: group-data-[invalid]:border-red-500 dll
        field.toggleAttribute("data-invalid", !!msg);
        // Set pesan error
        field.querySelector("[data-error]").textContent = msg;

        return !msg;
    }

    // ============================================================
    // EXPOSE RULES & CHECKFIELD
    // ============================================================
    NovaPS.rules = rules;
    NovaPS.checkField = checkField;

    // ============================================================
    // INIT FORM: Bind events + handle submit
    // ============================================================
    /**
     * Inisialisasi validasi form
     * @param {HTMLFormElement} form
     * @param {Function} onValid - Callback(form) dipanggil jika semua valid
     */
    NovaPS.initForm = function (form, onValid) {
        // Ambil semua input dengan data-validate
        var inputs = [].slice.call(form.querySelectorAll("[data-validate]"));

        // Bind real-time validation pada input & change
        inputs.forEach(function (el) {
            ["input", "change"].forEach(function (evt) {
                el.addEventListener(evt, function () {
                    var field = el.closest("[data-field]");
                    // Hanya validasi real-time jika:
                    // - type=file (karena value tidak berubah via input event)
                    // - ATAU field sudah invalid (user memperbaiki)
                    if (el.type === "file" || field.hasAttribute("data-invalid")) {
                        checkField(el, form);
                    }
                });
            });
        });

        // Handle submit
        form.addEventListener("submit", function (e) {
            e.preventDefault();

            var ok = true;
            // Validasi semua field
            inputs.forEach(function (el) {
                if (!checkField(el, form)) ok = false;
            });

            // Jika ada invalid: focus ke field pertama invalid
            if (!ok) {
                var bad = form.querySelector("[data-invalid] input");
                if (bad) bad.focus();
                return;
            }

            // Semua valid: disable submit button, ubah text, call onValid
            var btn = form.querySelector('button[type="submit"]');
            btn.disabled = true;
            btn.textContent = "Please wait…";
            onValid(form);
        });
    };
})();