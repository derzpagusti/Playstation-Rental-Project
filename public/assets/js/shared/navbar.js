/**
 * NovaPS - Shared Navbar Component (navbar.js)
 *
 * Mengelola interaksi navbar customer: dropdown profil, logout, dan sinkronisasi
 * dengan state autentikasi dari session.js.
 *
 * @module shared/navbar
 * @version 1.0.0
 * @requires NovaPS namespace dari session.js (NovaPS.isLoggedIn, NovaPS.logout, NovaPS.authReady)
 * @requires Popup dari popup.js (untuk error logout)
 *
 * ============================================================
 * ELEMEN DOM YANG DIHARAPKAN
 * ============================================================
 * - #profileBtn: Tombol trigger dropdown profil (aria-expanded, aria-haspopup)
 * - #logoutBtn: Tombol logout di dalam dropdown
 * - .profile-menu (parent #profileBtn): Container dropdown dengan [data-open]
 *
 * ============================================================
 * PERILAKU (BEHAVIOR)
 * ============================================================
 * 1. Klik #profileBtn → toggle dropdown (hanya jika logged in)
 * 2. Klik di luar / Escape → tutup dropdown
 * 3. Event novaps:authchange (dari session.js) → tutup jika logged out
 * 4. Logout → POST /api/auth/logout.php → redirect ke /index.php (atau data-logoutRedirect)
 * 5. Saat load: NovaPS.authReady promise → tutup dropdown jika guest
 *
 * ============================================================
 * ACESSIBILITY (A11Y)
 * ============================================================
 * - aria-expanded pada #profileBtn mengindikasikan state dropdown
 * - Escape key menutup dropdown
 * - Focus management: logout disabled saat loading, restore text setelahnya
 *
 * ============================================================
 * KEAMANAN
 * ============================================================
 * - Logout via POST (bukan GET) mencegah CSRF trivial
 * - Credentials same-origin dikirim otomatis oleh fetch di session.js
 * - loggingOut flag mencegah double-click logout
 */

(() => {
    // Ambil referensi elemen DOM utama
    const profileBtn = document.getElementById("profileBtn");
    const logoutBtn = document.getElementById("logoutBtn");

    // Jika elemen tidak ada (halaman non-customer), hentikan inisialisasi
    if (!profileBtn || !logoutBtn) {
        return;
    }

    // Container dropdown (parent dari profileBtn)
    const profileMenu = profileBtn.parentElement;

    // Flag mencegah double-submit logout
    let loggingOut = false;

    /**
     * Set state buka/tutup dropdown
     * @param {boolean} open - true = buka, false = tutup
     */
    function setOpen(open) {
        // data-open attribute digunakan oleh CSS untuk show/hide (Tailwind group-data-[open])
        profileMenu.toggleAttribute("data-open", open);
        // aria-expanded untuk screen reader
        profileBtn.setAttribute("aria-expanded", String(open));
    }

    /**
     * Tutup dropdown (helper)
     */
    function closeMenu() {
        setOpen(false);
    }

    // ============================================================
    // EVENT: Klik tombol profil → toggle dropdown
    // ============================================================
    profileBtn.addEventListener("click", event => {
        // Hentikan propagasi agar klik di dalam dropdown tidak menutupnya
        event.stopPropagation();

        // Jika belum login, jangan buka dropdown (redirect ditangani oleh order buttons)
        if (!NovaPS.isLoggedIn()) {
            closeMenu();
            return;
        }

        // Toggle state
        const isOpen = profileMenu.hasAttribute("data-open");
        setOpen(!isOpen);
    });

    // ============================================================
    // EVENT: Klik di luar dropdown → tutup
    // ============================================================
    document.addEventListener("click", closeMenu);

    // ============================================================
    // EVENT: Escape key → tutup dropdown
    // ============================================================
    document.addEventListener("keydown", event => {
        if (event.key === "Escape") {
            closeMenu();
        }
    });

    // ============================================================
    // EVENT: Sinkronisasi dengan auth state (dari session.js)
    // ============================================================
    // session.js memfire novaps:authchange saat status berubah
    document.addEventListener("novaps:authchange", () => {
        // Jika user logged out (session expired/manual), tutup dropdown
        if (!NovaPS.isLoggedIn()) {
            closeMenu();
        }
    });

    // ============================================================
    // EVENT: Logout
    // ============================================================
    logoutBtn.addEventListener("click", async event => {
        // Mencegah navigasi default (jika <a>) dan bubbling
        event.preventDefault();
        event.stopPropagation();

        // Guard: sudah sedang logout
        if (loggingOut) {
            return;
        }

        loggingOut = true;
        logoutBtn.disabled = true;

        const originalText = logoutBtn.textContent;
        logoutBtn.textContent = "Logging out...";

        try {
            // ----------------------------------------------------
            // Panggil NovaPS.logout() dari session.js
            // - POST /api/auth/logout.php
            // - Menghapus PHP Session di server
            // ----------------------------------------------------
            await NovaPS.logout();

            closeMenu();

            // Redirect setelah logout sukses
            // data-logoutRedirect di <body> bisa override default
            const redirect = document.body.dataset.logoutRedirect || "/index.php";
            window.location.replace(redirect);

        } catch (error) {
            console.error("Logout gagal:", error);

            // Tampilkan error via SweetAlert2 (Popup wrapper)
            await Popup.error(
                "Gagal logout dari server. " +
                "Silahkan coba lagi.",
                "Logout Failed"
            );

        } finally {
            // Reset state tombol
            loggingOut = false;
            logoutBtn.disabled = false;
            logoutBtn.textContent = originalText;
        }
    });

    // ============================================================
    // INIT: Tutup dropdown jika session tidak valid saat load
    // ============================================================
    // NovaPS.authReady adalah Promise yang resolve setelah verifySession() selesai
    NovaPS.authReady.then(isAuthenticated => {
        if (!isAuthenticated) {
            closeMenu();
        }
    });
})();