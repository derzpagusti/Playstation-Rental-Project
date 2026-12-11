/**
 * NovaPS - Shared API Helper (api.js)
 *
 * Modul ringan untuk permintaan GET ke endpoint API NovaPS.
 * Menggunakan fetch() dengan timeout, validasi Content-Type, dan error handling terstandarisasi.
 *
 * @module shared/api
 * @version 1.0.0
 * @requires NovaPS namespace (window.NovaPS)
 *
 * ============================================================
 * KONFIGURASI
 * ============================================================
 * - Base URL diambil dari atribut data-api-base pada <script> tag
 *   Contoh: <script src="/assets/js/shared/api.js" data-api-base="/api" defer>
 * - Default: "/api" (relative path)
 * - Trailing slash dihapus otomatis via .replace(/\/+$/, "")
 *
 * ============================================================
 * KEAMANAN
 * ============================================================
 * - credentials: "same-origin" → cookie PHP Session ikut terkirim
 * - cache: "no-store" → mencegah caching respons sensitif
 * - AbortSignal.timeout(15000) → batas 15 detik, mencegah hang
 * - Validasi Content-Type application/json sebelum parsing
 * - Hanya izinkan response.ok && result.success === true
 *
 * ============================================================
 * PENGGUNAAN
 * ============================================================
 * const devices = await NovaPS.api.get("devices/list.php");
 * const profile = await NovaPS.api.get("me/profile.php");
 *
 * ============================================================
 * ERROR HANDLING
 * ============================================================
 * - Lempar Error jika: non-JSON, HTTP error, success !== true
 * - Pesan error dari server (result.message) diteruskan
 * - Caller harus try/catch
 */

(() => {
    // Inisialisasi namespace global NovaPS
    window.NovaPS = window.NovaPS || {};

    // Ambil base URL dari data-api-base attribute, default "/api"
    // Hapus trailing slash untuk konsistensi path joining
    const baseUrl = (
        document.currentScript.dataset.apiBase || "/api"
    ).replace(/\/+$/, "");

    /**
     * NovaPS.api - Object berisi method HTTP
     * @namespace NovaPS.api
     */
    NovaPS.api = {
        /**
         * GET request ke endpoint API
         * @param {string} path - Path relatif (contoh: "devices/list.php")
         * @returns {Promise<any>} Data dari response.data
         * @throws {Error} Jika network error, non-JSON, HTTP error, atau success !== true
         */
        async get(path) {
            // Bangun URL lengkap: baseUrl + path (hapus leading slash dari path)
            const response = await fetch(
                `${baseUrl}/${path.replace(/^\/+/, "")}`,
                {
                    // Kirim cookie session (PHPSESSID) untuk autentikasi
                    credentials: "same-origin",
                    // Jangan cache respons (data sensitif/user-specific)
                    cache: "no-store",
                    // Timeout 15 detik mencegah request hang selamanya
                    signal: AbortSignal.timeout(15000),
                }
            );

            // Validasi Content-Type harus JSON
            const contentType = response.headers.get("content-type") || "";

            if (!contentType.includes("application/json")) {
                throw new Error("Respons server bukan JSON. Periksa alamat API.");
            }

            // Parse JSON body
            const result = await response.json();

            // Validasi: HTTP OK DAN success === true
            if (!response.ok || result.success !== true) {
                throw new Error(result.message || "Data gagal dimuat.");
            }

            // Kembalikan payload data saja
            return result.data;
        },
    };
})();