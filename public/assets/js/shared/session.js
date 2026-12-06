/*
 * NovaPS - Customer Session
 *
 * PHP Session is the source of authentication.
 * Customer profile is stored in memory only.
 */

(() => {
    "use strict";

    const API_BASE = "/api";

    let authenticated = false;
    let currentUser = null;
    let authStatus = "checking";
    let pendingCheck = null;

    const loginUrl =
        document.currentScript?.dataset.requireLogin || null;

    const protectedPage = Boolean(loginUrl);

    function updateAuthUI() {
        document.documentElement.classList.toggle(
            "logged-in",
            authenticated
        );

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

    function clearCustomerState() {
        authenticated = false;
        currentUser = null;
    }

    function applyAuthenticatedProfile(profile) {
        authenticated = true;
        authStatus = "authenticated";

        currentUser = {
            ...profile,
            role: "customer"
        };

        updateAuthUI();
    }

    async function verifySession() {
        if (pendingCheck) {
            return pendingCheck;
        }

        pendingCheck = (async () => {
            try {
                const response = await fetch(
                    `${API_BASE}/me/profile.php`,
                    {
                        method: "GET",
                        credentials: "same-origin",
                        cache: "no-store"
                    }
                );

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

                if (!response.ok) {
                    throw new Error(
                        `Session check failed: HTTP ${response.status}`
                    );
                }

                const result = await response.json();

                const userId = Number(
                    result.data?.user_id
                );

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

                applyAuthenticatedProfile(result.data);

                return true;

            } catch (error) {
                clearCustomerState();
                authStatus = "error";

                console.error(
                    "Gagal memverifikasi session:",
                    error
                );

                updateAuthUI();

                return false;

            } finally {
                pendingCheck = null;
            }
        })();

        return pendingCheck;
    }

    const NovaPS = window.NovaPS || {};

    NovaPS.isLoggedIn = () => authenticated;

    NovaPS.getAuthStatus = () => authStatus;

    NovaPS.getCurrentUser = () => currentUser;

    NovaPS.refreshSession = verifySession;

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

        // Selesaikan verifikasi yang mungkin masih berjalan.
        if (pendingCheck) {
            await pendingCheck;
        }

        clearCustomerState();
        authStatus = "guest";
        updateAuthUI();

        return true;
    };

    NovaPS.profile = {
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

        set(patch) {
            if (!authenticated || !currentUser) {
                return;
            }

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
                        currentUser[backendKey] =
                            patch[localKey];
                    }
                }
            );
        }
    };

    window.NovaPS = NovaPS;

    // Prevent protected pages from appearing
    // before session verification.
    if (protectedPage) {
        document.documentElement.style.visibility =
            "hidden";
    }

    NovaPS.authReady = verifySession().then(
        isAuthenticated => {
            if (protectedPage) {
                if (authStatus === "guest") {
                    window.location.replace(loginUrl);

                    return false;
                }

                if (authStatus === "error") {
                    const message =
                        document.createElement("p");

                    message.textContent =
                        "Tidak dapat memverifikasi sesi. " +
                        "Periksa koneksi lalu muat ulang halaman.";

                    message.style.padding = "24px";

                    document.body?.replaceChildren(message);

                    document.documentElement.style.visibility =
                        "visible";

                    return false;
                }

                if (isAuthenticated) {
                    document.documentElement.style.visibility =
                        "visible";
                }
            }

            return isAuthenticated;
        }
    );
})();