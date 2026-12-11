/**
 * NovaPS - Customer Session Management (session.js)
 *
 * Mengelola state autentikasi customer berbasis PHP Session.
 * - PHP Session (server-side) = source of truth
 * - Profil customer disimpan di memori (client-side) saja
 * - Verifikasi periodik via /api/me/profile.php
 * - Menyediakan API global: NovaPS.isLoggedIn, NovaPS.logout, NovaPS.refreshSession, NovaPS.profile
 *
 * @module shared/session
 * @version 1.0.0
 * @requires NovaPS namespace (window.NovaPS)
 * @requires fetch API, CustomEvent
 *
 * ============================================================
 * ARSITEKTUR STATE
 * ============================================================
 * - authenticated: boolean - apakah session valid
 * - currentUser: object|null - profil customer {user_id, full_name, phone, email, address, role: "customer"}
 * - authStatus: string - "checking" | "authenticated" | "guest" | "error"
 * - pendingCheck: Promise|null - deduplikasi verifikasi bersamaan
 *
 * ============================================================
 * ALUR VERIFIKASI (verifySession)
 * ============================================================
 * 1. Jika pendingCheck ada → return promise yang sama (dedup)
 * 2. GET /api/me/profile.php dengan credentials: same-origin
 * 3. Status 401/403/404 → clear state, authStatus="guest"
 * 4. Non-OK → throw error
 * 5. Parse JSON, validasi success=true, data.user_id integer > 0
 * 6. applyAuthenticatedProfile() → set authenticated=true, updateAuthUI()
 * 7. finally: pendingCheck = null
 *
 * ============================================================
 * PROTEKSI HALAMAN (protectedPage)
 * ============================================================
 * - Jika <script data-require-login="/pages/login.php"> ada → halaman dilindungi
 * - Sebelum verifikasi: document.documentElement.style.visibility = "hidden"
 * - Setelah verifikasi:
 *   - guest → redirect ke loginUrl
 *   - error → tampilkan pesan error, visibility visible
 *   - authenticated → visibility visible
 *
 * ============================================================
 * EVENT CUSTOM: novaps:authchange
 * ==========================================================--
 * Dikirim setiap kali updateAuthUI() dipanggil:
 * detail: { authenticated, status, user }
 * Digunakan oleh: navbar.js, index.js, order-form.js, dll
 *
 * ============================================================
 * KEAMANAN
 * ============================================================
 * - Semua fetch: credentials: "same-origin" (kirim PHPSESSID)
 * - cache: "no-store" (hindari caching profil)
 * - Logout: POST /api/auth/logout.php → hapus session server
 * - Tidak menyimpan token di localStorage (hanya memori)
 */

(() => {
    "use strict";

    // Base URL API (relative)
    const API_BASE = "/api";

    // ============================================================
    // STATE INTERNAL
    // ============================================================
    /** @type {boolean} Apakah session customer valid */
    let authenticated = false;

    /** @type {Object|null} Profil customer {user_id, full_name, phone, email, address, role} */
    let currentUser = null;

    /** @type {string} Status autentikasi: "checking" | "authenticated" | "guest" | "error" */
    let authStatus = "checking";

    /** @type {Promise<boolean>|null} Promise verifikasi yang sedang berjalan (dedup) */
    let pendingCheck = null;

    // ============================================================
    // KONFIGURASI HALAMAN TERLINDUNGI
    // ============================================================
    // data-require-login pada script tag menandakan halaman butuh login
    const loginUrl =
        document.currentScript?.dataset.requireLogin || null;

    /** @type {boolean} True jika halaman ini butuh autentikasi */
    const protectedPage = Boolean(loginUrl);

    // ============================================================
    // HELPER: Update UI & Fire Event
    // ============================================================
    /**
     * Perbarui class CSS di <html> dan fire event novaps:authchange
     * - .logged-in pada <html> untuk styling kondisional (Tailwind group-has-[.logged-in])
     * - Event detail: { authenticated, status, user }
     */
    function updateAuthUI() {
        // Toggle class .logged-in di <html> untuk CSS conditional
        document.documentElement.classList.toggle(
            "logged-in",
            authenticated
        );

        // Fire custom event untuk listener lain (navbar, index, dll)
        document.dispatchEvent(
            new CustomEvent("novaps:authchange", {
                detail: {
                    authenticated,
                    status: authStatus,
                    user: currentUser
                }
            })
        );
    }

    /**
     * Hapus state customer (logout/expired)
     */
    function clearCustomerState() {
        authenticated = false;
        currentUser = null;
    }

    /**
     * Terapkan profil yang diverifikasi ke state
     * @param {Object} profile - Data dari API {user_id, full_name, phone, email, address}
     */
    function applyAuthenticatedProfile(profile) {
        authenticated = true;
        authStatus = "authenticated";

        currentUser = {
            ...profile,
            role: "customer"  // Hardcoded: customer session selalu role customer
        };

        updateAuthUI();
    }

    // ============================================================
    // CORE: Verifikasi Session ke Backend
    // ============================================================
    /**
     * Verifikasi session ke server via /api/me/profile.php
     * Deduplikasi: jika verifikasi sudah berjalan, return promise yang sama
     * @returns {Promise<boolean>} True jika authenticated
     */
    async function verifySession() {
        // Deduplikasi: return pending check jika ada
        if (pendingCheck) {
            return pendingCheck;
        }

        // Buat promise verifikasi baru
        pendingCheck = (async () => {
            try {
                const response = await fetch(
                    `${API_BASE}/me/profile.php`,
                    {
                        method: "GET",
                        credentials: "same-origin",  // Kirim PHPSESSID cookie
                        cache: "no-store"            // Jangan cache profil
                    }
                );

                // Status unauthorised/forbidden/not found → guest
                if (
                    response.status === 401 ||
                    response.status === 403 ||
                    response.status === 404
                ) {
                    clearCustomerState();
                    authStatus = "guest";
                    updateAuthUI();
                    return false;
                }

                // HTTP error lain
                if (!response.ok) {
                    throw new Error(
                        `Session check failed: HTTP ${response.status}`
                    );
                }

                const result = await response.json();

                // Validasi struktur respons
                const userId = Number(result.data?.user_id);

                if (
                    result.success !== true ||
                    !result.data ||
                    !Number.isInteger(userId) ||
                    userId < 1
                ) {
                    throw new Error(
                        "Respons profil customer tidak valid."
                    );
                }

                // Sukses: terapkan profil
                applyAuthenticatedProfile(result.data);
                return true;

            } catch (error) {
                // Error network/parsing → clear state, status error
                clearCustomerState();
                authStatus = "error";

                console.error(
                    "Gagal memverifikasi session:",
                    error
                );

                updateAuthUI();
                return false;

            } finally {
                // Selalu clear pendingCheck agar verifikasi berikutnya bisa jalan
                pendingCheck = null;
            }
        })();

        return pendingCheck;
    }

    // ============================================================
    // EXPOSE PUBLIC API: window.NovaPS
    // ============================================================
    const NovaPS = window.NovaPS || {};

    /**
     * Cek apakah user sedang login (synchronous, dari memori)
     * @returns {boolean}
     */
    NovaPS.isLoggedIn = () => authenticated;

    /**
     * Dapatkan status autentikasi detail
     * @returns {string} "checking" | "authenticated" | "guest" | "error"
     */
    NovaPS.getAuthStatus = () => authStatus;

    /**
     * Dapatkan profil user saat ini (shallow copy)
     * @returns {Object|null}
     */
    NovaPS.getCurrentUser = () => currentUser;

    /**
     * Paksa verifikasi ulang session ke server
     * @returns {Promise<boolean>}
     */
    NovaPS.refreshSession = verifySession;

    /**
     * Logout: hapus session di server + clear state lokal
     * @returns {Promise<boolean>}
     */
    NovaPS.logout = async () => {
        const response = await fetch(
            `${API_BASE}/auth/logout.php`,
            {
                method: "POST",
                credentials: "same-origin",
                cache: "no-store"
            }
        );

        if (!response.ok) {
            throw new Error(
                `Logout gagal: HTTP ${response.status}`
            );
        }

        const result = await response.json();

        if (result.success !== true) {
            throw new Error(
                result.message || "Logout gagal."
            );
        }

        // Tunggu verifikasi yang mungkin sedang berjalan selesai
        if (pendingCheck) {
            await pendingCheck;
        }

        // Clear state lokal
        clearCustomerState();
        authStatus = "guest";
        updateAuthUI();

        return true;
    };

    // ============================================================
    // PROFILE HELPER: Get/Set profil di memori (tanpa hit API)
    // ============================================================
    NovaPS.profile = {
        /**
         * Ambil profil untuk form (prefill)
         * @returns {Object} {fullname, phone, email, address}
         */
        get() {
            if (!currentUser) {
                return {};
            }
            return {
                fullname: currentUser.full_name || "",
                phone: currentUser.phone || "",
                email: currentUser.email || "",
                address: currentUser.address || ""
            };
        },

        /**
         * Update profil di memori (setelah edit profil sukses)
         * @param {Object} patch - {fullname?, phone?, email?, address?}
         */
        set(patch) {
            if (!authenticated || !currentUser) {
                return;
            }

            // Mapping key form → key backend
            const fields = {
                fullname: "full_name",
                phone: "phone",
                email: "email",
                address: "address"
            };

            Object.entries(fields).forEach(
                ([localKey, backendKey]) => {
                    if (
                        Object.prototype.hasOwnProperty.call(
                            patch,
                            localKey
                        )
                    ) {
                        currentUser[backendKey] = patch[localKey];
                    }
                }
            );
        }
    };

    // Simpan ke global
    window.NovaPS = NovaPS;

    // ============================================================
    // INIT: Proteksi halaman yang butuh login
    // ============================================================
    // Sembunyikan konten sampai verifikasi selesai (anti-flash)
    if (protectedPage) {
        document.documentElement.style.visibility = "hidden";
    }

    // Jalankan verifikasi awal, handle redirect/error untuk protected page
    NovaPS.authReady = verifySession().then(
        isAuthenticated => {
            if (protectedPage) {
                if (authStatus === "guest") {
                    // Belum login → redirect ke halaman login
                    window.location.replace(loginUrl);
                    return false;
                }

                if (authStatus === "error") {
                    // Error verifikasi → tampilkan pesan, jangan redirect
                    const message = document.createElement("p");
                    message.textContent =
                        "Tidak dapat memverifikasi sesi. " +
                        "Periksa koneksi lalu muat ulang halaman.";
                    message.style.padding = "24px";
                    document.body?.replaceChildren(message);
                    document.documentElement.style.visibility = "visible";
                    return false;
                }

                if (isAuthenticated) {
                    // Login valid → tampilkan halaman
                    document.documentElement.style.visibility = "visible";
                }
            }
            return isAuthenticated;
        }
    );
})();