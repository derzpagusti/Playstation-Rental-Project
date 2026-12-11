/**
 * NovaPS - Shared Popup Wrapper (popup.js)
 *
 * Wrapper tipis di atas SweetAlert2 (Swal) dengan tema konsisten NovaPS.
 * Menyediakan: success, error, warning, info, confirm.
 * Tema berbeda untuk admin vs customer (berdasarkan path URL).
 *
 * @module shared/popup
 * @version 1.0.0
 * @requires SweetAlert2 (window.Swal) - dimuat via popup-assets.php
 * @exposes window.Popup (Object.freeze)
 *
 * ============================================================
 * TEMA (THEME)
 * ==================================================----------
 * - Admin (/admin/*): class novaps-swal-admin (warna indigo primary)
 * - Customer (lainnya): class novaps-swal-customer (warna cyan primary)
 * - Custom class prefix: novaps-swal-* untuk isolasi style
 *
 * ============================================================
 * OPSI DASAR (baseOption)
 * ============================================================
 * - theme: "light"
 * - target: "body"
 * - buttonsStyling: false (custom CSS via Tailwind)
 * - allowOutsideClick: false (modal harus ditutup eksplisit)
 * - allowEscapeKey: true
 * - stopKeydownPropagation: true
 * - heightAuto: false (mencegah jump saat animasi)
 * - reverseButtons: true (Confirm kanan, Cancel kiri)
 * - confirmButtonText: "OK"
 *
 * ============================================================
 * KEAMANAN & PERFORMA
 * ============================================================
 * - active flag mencegah multiple modal bersamaan (queue sederhana)
 * - finally block selalu reset active=false
 * - Jika Swal belum load → log error, return dismissed
 * - Object.freeze pada export mencegah modifikasi runtime
 */

(function () {
    "use strict";

    // Deteksi konteks admin dari URL path
    const isAdmin = window.location.pathname.startsWith("/admin/");

    // Class primary button berbeda per konteks
    const primaryClass = isAdmin ? "novaps-swal-admin" : "novaps-swal-customer";

    // Flag mencegah multiple Swal bersamaan
    let active = false;

    // ============================================================
    // BASE OPTIONS (default untuk semua Swal)
    // ============================================================
    const baseOption = {
        theme: "light",
        target: "body",
        buttonsStyling: false,
        allowOutsideClick: false,
        allowEscapeKey: true,
        stopKeydownPropagation: true,
        keydownListenerCapture: true,
        heightAuto: false,
        reverseButtons: true,
        confirmButtonText: "OK",

        // Custom class mapping untuk Tailwind styling
        customClass: {
            container: "novaps-swal-container",
            popup: "novaps-swal-popup",
            title: "novaps-swal-title",
            htmlContainer: "novaps-swal-content",
            icon: "novaps-swal-icon",
            actions: "novaps-swal-actions",
            confirmButton: `novaps-swal-button ${primaryClass}`,
            cancelButton: "novaps-swal-button novaps-swal-cancel"
        }
    };

    // ============================================================
    // CORE: show() - Wrapper Swal.fire dengan guard & merge options
    // ============================================================
    /**
     * Tampilkan SweetAlert2 dengan opsi merged
     * @param {Object} options - Opsi Swal.fire (akan di-merge ke baseOption)
     * @returns {Promise<Object>} Result Swal {isConfirmed, isDismissed, ...}
     */
    async function show(options) {
        // Guard: jika modal lain sedang aktif, abaikan (return dismissed)
        if (active) {
            return {
                isConfirmed: false,
                isDismissed: true
            };
        }

        // Guard: SweetAlert2 harus sudah dimuat
        if (!window.Swal) {
            console.error("SweetAlert2 belum dimuat");
            return {
                isConfirmed: false,
                isDismissed: true
            };
        }

        active = true;

        try {
            // Merge baseOption + options (shallow merge, customClass deep merge)
            return await window.Swal.fire({
                ...baseOption,
                ...options,
                customClass: {
                    ...baseOption.customClass,
                    ...(options.customClass || {})
                }
            });

        } finally {
            // Selalu reset flag
            active = false;
        }
    }

    // ============================================================
    // PRESET METHODS
    // ============================================================

    /**
     * Toast sukses (icon hijau)
     * @param {string} message
     * @param {string} [title="Success"]
     */
    function success(message, title = "Success") {
        return show({
            icon: "success",
            iconColor: "#16a34a",  // green-600
            titleText: title,
            text: String(message ?? "")
        });
    }

    /**
     * Toast error (icon merah)
     * @param {string} message
     * @param {string} [title="Something Went Wrong"]
     */
    function error(message, title = "Something Went Wrong") {
        return show({
            icon: "error",
            iconColor: "#dc2626",  // red-600
            titleText: title,
            text: String(message ?? "")
        });
    }

    /**
     * Toast peringatan (icon oranye)
     * @param {string} message
     * @param {string} [title="Warning"]
     */
    function warning(message, title = "Warning") {
        return show({
            icon: "warning",
            iconColor: "#d97706",  // amber-600
            titleText: title,
            text: String(message ?? "")
        });
    }

    /**
     * Toast info (icon biru)
     * @param {string} message
     * @param {string} [title="Information"]
     */
    function info(message, title = "Information") {
        return show({
            icon: "info",
            iconColor: "#0891b2",  // cyan-600
            titleText: title,
            text: String(message ?? "")
        });
    }

    /**
     * Dialog konfirmasi (OK/Cancel)
     * @param {string} message
     * @param {Object} [options={}]
     * @param {boolean} [options.danger=false] - True = tombol merah (destructive)
     * @param {string} [options.title="Confirmation"]
     * @param {string} [options.confirmText="Confirm"]
     * @param {string} [options.cancelText="Cancel"]
     * @returns {Promise<boolean>} True jika user klik Confirm
     */
    async function confirm(message, options = {}) {
        const danger = options.danger === true;

        const result = await show({
            icon: "warning",
            // Warna icon: merah jika danger, oranye jika normal
            iconColor: danger ? "#dc2626" : "#d97706",
            titleText: options.title || "Confirmation",
            text: String(message ?? ""),

            showCancelButton: true,
            confirmButtonText: options.confirmText || "Confirm",
            cancelButtonText: options.cancelText || "Cancel",

            // Fokus ke Cancel secara default (lebih aman)
            focusConfirm: false,
            focusCancel: true,

            customClass: {
                // Tombol confirm: merah jika danger, else primary theme
                confirmButton: "novaps-swal-button " + (danger ? "novaps-swal-danger" : primaryClass)
            }
        });

        return result.isConfirmed === true;
    }

    // ============================================================
    // EXPORT: Frozen object ke window.Popup
    // ============================================================
    window.Popup = Object.freeze({
        success,
        error,
        warning,
        info,
        confirm
    });
})();