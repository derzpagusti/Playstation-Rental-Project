/**
 * NovaPS - Password Visibility Toggle (password-toggle.js)
 *
 * Menambahkan tombol show/hide password pada input type=password
 * di form login (#login-form) dan sign up (#signup-form).
 * Menggunakan SVG icon mata (eye/eye-off) dengan aksesibilitas penuh.
 *
 * @module shared/password-toggle
 * @version 1.0.0
 * @requires Tidak ada dependensi eksternal (vanilla JS)
 *
 * ============================================================
 * TARGET ELEMENTS
 * ============================================================
 * - #login-form input[type="password"]
 * - #signup-form input[type="password"]
 *
 * ============================================================
 * DOM TRANSFORMASI
 * ============================================================
 * Sebelum:
 *   <input type="password" id="password" ...>
 *
 * Sesudah:
 *   <div class="password-input-wrapper">
 *     <input type="password" id="password" ...>
 *     <button type="button" class="password-toggle"
 *       aria-label="Show password"
 *       aria-pressed="false"
 *       aria-controls="password">
 *       <svg>...</svg>
 *     </button>
 *   </div>
 *
 * CSS (diharapkan di stylesheet):
 *   .password-input-wrapper { position: relative; }
 *   .password-toggle { position: absolute; right: 0.5rem; top: 50%; transform: translateY(-50%); }
 *
 * ============================================================
 * IKON SVG
 * ============================================================
 * - eyeIcon: mata terbuka (show password) - path ellipse + circle
 * - eyeOffIcon: mata tertutup (hide password) - slash + partial ellipse
 * - stroke-width: 1.8, size: 20x20, currentColor (inherit text color)
 *
 * ============================================================
 * ACCESSIBILITY (A11Y)
 * ============================================================
 * - button type="button" (bukan submit)
 * - aria-label berubah: "Show password" ↔ "Hide password"
 * - aria-pressed: "false" ↔ "true" (state toggle)
 * - aria-controls: id input target
 * - aria-hidden="true" pada SVG (dekoratif)
 */

(() => {
    "use strict";

    // ============================================================
    // SELECT TARGET INPUTS
    // ============================================================
    const inputs = document.querySelectorAll(
        '#login-form input[type="password"], ' +
        '#signup-form input[type="password"]'
    );

    // Jika tidak ada form target, hentikan
    if (!inputs.length) return;

    // ============================================================
    // SVG ICONS (inline string untuk innerHTML)
    // ============================================================

    // Ikon mata terbuka (Show password)
    const eyeIcon = `
        <svg viewBox="0 0 24 24" width="20" height="20"
             fill="none" stroke="currentColor" stroke-width="1.8"
             stroke-linecap="round" stroke-linejoin="round"
             aria-hidden="true">
          <!-- Ellipse utama mata -->
          <path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"/>
          <!-- Pupil -->
          <circle cx="12" cy="12" r="3"/>
        </svg>
    `;

    // Ikon mata tertutup (Hide password) - slash + partial ellipse
    const eyeOffIcon = `
        <svg viewBox="0 0 24 24" width="20" height="20"
             fill="none" stroke="currentColor" stroke-width="1.8"
             stroke-linecap="round" stroke-linejoin="round"
             aria-hidden="true">
          <!-- Slash line -->
          <path d="M3 3l18 18"/>
          <!-- Bagian atas ellipse -->
          <path d="M10.6 5.1A11.8 11.8 0 0 1 12 5c6.5 0 10 7 10 7a16 16 0 0 1-3.2 4.1"/>
          <!-- Bagian bawah ellipse -->
          <path d="M6.2 6.2C3.4 8.1 2 12 2 12s3.5 7 10 7a10.5 10.5 0 0 0 4-.8"/>
          <!-- Pupil (tersisa terlihat sebagian) -->
          <path d="M10 10a3 3 0 0 0 4 4"/>
        </svg>
    `;

    // ============================================================
    // PROCESS EACH INPUT
    // ============================================================
    inputs.forEach(input => {
        // 1. Buat wrapper div
        const wrapper = document.createElement("div");
        wrapper.className = "password-input-wrapper";

        // 2. Pindahkan input ke dalam wrapper
        input.parentNode.insertBefore(wrapper, input);
        wrapper.appendChild(input);

        // 3. Buat toggle button
        const toggle = document.createElement("button");
        toggle.type = "button";                    // Penting: bukan submit
        toggle.className = "password-toggle";
        toggle.setAttribute("aria-label", "Show password");
        toggle.setAttribute("aria-pressed", "false");
        toggle.setAttribute("aria-controls", input.id);
        toggle.innerHTML = eyeIcon;                // Default: show password icon

        // 4. Masukkan toggle ke wrapper (setelah input)
        wrapper.appendChild(toggle);

        // ============================================================
        // EVENT: Klik toggle → switch type & icon
        // ============================================================
        toggle.addEventListener("click", () => {
            // Cek state saat ini
            const isVisible = input.type === "text";

            // Toggle type: password ↔ text
            input.type = isVisible ? "password" : "text";

            // Update icon & aria attributes
            toggle.innerHTML = isVisible ? eyeIcon : eyeOffIcon;
            toggle.setAttribute(
                "aria-label",
                isVisible ? "Show password" : "Hide password"
            );
            toggle.setAttribute(
                "aria-pressed",
                String(!isVisible)
            );
        });
    });
})();