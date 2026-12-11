/**
 * NovaPS - Admin Users Management (admin-users-ssr.js)
 *
 * Halaman admin untuk manajemen customer dengan fitur verifikasi dokumen identitas.
 * Fitur: tabel customer dengan pagination, search, filter status identitas,
 * modal detail customer, preview dokumen identitas, approve/reject verifikasi,
 * anti-race condition dengan versioning, logout admin.
 *
 * @module admin/users
 * @version 1.0.0
 * @requires NovaPS namespace: Popup (popup.js)
 * @requires PHP Session admin (server-side auth)
 *
 * ============================================================
 * STRUKTUR HTML (WAJIB ADA)
 * ============================================================
 * - #search-users: input pencarian (nama, email, phone)
 * - #users-body: <tbody> untuk render daftar customer
 * - #users-message: container pesan status loading/error/count
 * - #users-empty: element pesan "tidak ada data" (hidden default)
 * - #users-count: text total customer ditemukan
 * - #users-page: text pagination "Page X of Y"
 * - #users-prev: button halaman sebelumnya
 * - #users-next: button halaman selanjutnya
 * - #refresh-users: button refresh manual
 * - #identity-filter: select filter status identitas (all/pending/verified/rejected)
 * - #userModal: modal detail customer
 * - #user-detail: <dl> untuk detail customer (dl/dt/dd)
 * - #identity-preview: <img> preview dokumen identitas
 * - #identity-document-message: status loading/error dokumen
 * - #identity-confirmed: checkbox konfirmasi review dokumen
 * - #identity-reject-reason: textarea alasan penolakan
 * - #identity-review-actions: container aksi approve/reject
 * - #identity-reject-form: form alasan penolakan (hidden default)
 * - #approve-identity: button approve
 * - #reject-identity: button reject (buka form reject)
 * - #confirm-identity-reject: button konfirmasi reject
 * - #cancel-identity-reject: button batal reject
 * - #close-user-modal: button tutup modal (header)
 * - #close-user-bottom: button tutup modal (footer)
 * - #identity-review-error: error message di modal
 * - #adminBtn: button dropdown admin (header)
 * - #adminLogout: button logout admin
 *
 * ============================================================
 * STATE MANAGEMENT
 * ============================================================
 * - page: number - halaman aktif (1-based)
 * - totalPages: number - total halaman dari server
 * - requestVersion: number - version counter untuk deduping request
 * - searchTimer: number|null - timeout ID untuk debounce search
 * - lastFocused: Element|null - element terakhir fokus sebelum modal
 * - activeUser: Object|null - customer yang sedang ditampilkan di modal
 * - identityVersion: string - SHA256 hash dari dokumen identitas (dari header X-Identity-Version)
 * - identityObjectUrl: string|null - ObjectURL untuk preview gambar
 * - identityRequestVersion: number - version counter untuk request dokumen identitas
 * - identitySubmitting: boolean - lock saat proses approve/reject
 *
 * ============================================================
 * API ENDPOINTS
 * ============================================================
 * Base: /api/admin/users/
 * - GET list.php: daftar customer dengan pagination & filter
 *   Query params: page, per_page, search, identity_status
 *   Response: {data: User[], meta: {page, total_pages, total}}
 * - GET identity-document.php?user_id={id}: file gambar identitas
 *   Header response: X-Identity-Version (SHA256 hash untuk versioning)
 * - POST identity-decision.php: approve/reject verifikasi identitas
 *   Body: {user_id, decision: "approve"|"reject", document_version, identity_confirmed, reason?}
 * - POST /api/admin/logout.php: logout admin
 *
 * User object:
 * {
 *   user_id: number,
 *   full_name: string,
 *   email: string,
 *   phone: string,
 *   address: string,
 *   identity_doc_type: string,      // "KTP", "SIM", "Passport"
 *   identity_status: string,        // "Verified", "Pending", "Rejected", "Not Uploaded"
 *   identity_reject_reason: string|null,
 *   identity_verified_at: string|null (ISO),
 *   identity_verified_by: number|null,
 *   has_identity_doc: boolean,
 *   total_orders: number,
 *   completed_orders: number
 * }
 *
 * Semua request: credentials: "same-origin" (PHPSESSID cookie)
 * Cache: no-store
 * Header POST: Content-Type: application/json
 * CSRF: tidak diperlukan untuk identity-decision.php (server validasi via session + document_version)
 *
 * ============================================================
 * FLOW KERJA
 * ============================================================
 * 1. Load halaman -> loadUsers()
 * 2. Render tabel customer dengan badge status identitas
 * 3. Search input: debounce 350ms -> loadUsers(page=1)
 * 4. Filter identity_status: immediate -> loadUsers(page=1)
 * 5. Pagination: prev/next -> loadUsers(page±1)
 * 6. Klik "Review"/"Detail" -> openModal(user)
 * 7. Modal terbuka -> loadIdentityDocument(user)
 * 8. Preview gambar: fetch blob -> ObjectURL -> decode() -> tampilkan
 * 9. Admin review: checkbox "Saya telah meninjau" -> enable approve
 * 10. Approve: POST identity-decision.php (decision: approve)
 * 11. Reject: buka form reject -> isi alasan -> POST identity-decision.php (decision: reject)
 * 12. Sukses: closeModal(), loadUsers(page=1), show message
 * 13. Race condition handling: version check (requestVersion, identityRequestVersion, identityVersion)
 * 14. Logout: POST /api/admin/logout.php -> redirect ke /admin/login.php
 *
 * ============================================================
 * VERSIONING & RACE CONDITION PREVENTION
 * ============================================================
 * - requestVersion: increment setiap loadUsers(), ignore response jika version != current
 * - identityRequestVersion: increment setiap loadIdentityDocument(), ignore response jika version != current
 * - identityVersion: SHA256 hash dari file dokumen (dari header X-Identity-Version)
 *   - Dipakai sebagai "document_version" di POST identity-decision.php
 *   - Server reject (409) jika version tidak match (dokumen sudah berubah)
 * - identitySubmitting: lock button saat submit approve/reject
 * - Double-check: sebelum submit, validasi ulang activeUser.identity_status === "Pending"
 *
 * ============================================================
 * IDENTITY STATUS BADGE MAPPING
 * ============================================================
 * - Verified: "Verified" (class users-verified, hijau)
 * - Pending: "Pending" (class users-pending, kuning)
 * - Rejected: "Rejected" (class users-rejected, merah)
 * - Not Uploaded / default: "Not Uploaded" (class users-missing, abu-abu)
 *
 * ============================================================
 * KEAMANAN
 * ============================================================
 * - PHP Session = source of truth (server-side admin auth)
 * - Semua API: credentials: "same-origin" (PHPSESSID cookie)
 * - Server-side validasi: hanya admin yang bisa akses
 * - 401/403 response -> redirect ke /admin/login.php
 * - Validasi tipe file gambar (jpeg/png only) & ukuran > 0
 * - Validasi hash SHA256 (64 hex chars) dari header X-Identity-Version
 * - Document versioning prevent TOCTOU (Time-of-check to time-of-use)
 * - Revoke ObjectURL setelah modal ditutup (memory leak prevention)
 * - Rate limiting di server
 *
 * ============================================================
 * ACCESSIBILITY & UX
 * ============================================================
 * - Tabel: semantic HTML, scope="col"
 * - Search input: label terhubung, placeholder deskriptif
 * - Pagination: aria-label, disabled state visual
 * - Loading state: "Loading customers..." di message area
 * - Empty state: "Tidak ada customer ditemukan"
 * - Badge status: color + text (tidak hanya warna)
 * - Modal: focus management, Escape close, overlay click close
 * - Preview gambar: await img.decode() sebelum tampilkan (prevent broken image)
 * - Checkbox konfirmasi: wajib dicentang sebelum approve
 * - Validasi alasan reject: min 5 char, max 255 char
 * - Button loading state: disabled + "Processing..."
 * - Toast feedback via Popup (success/error)
 */

(() => {
    "use strict";

    // ============================================================
    // HELPER & DOM ELEMENTS
    // ============================================================
    const $ = id => document.getElementById(id);

    const search = $("search-users");
    const tbody = $("users-body");
    const message = $("users-message");
    const modal = $("userModal");

    // State
    let page = 1;
    let totalPages = 1;
    let requestVersion = 0;
    let searchTimer = null;
    let lastFocused = null;
    let activeUser = null;
    let identityVersion = "";
    let identityObjectUrl = null;
    let identityRequestVersion = 0;
    let identitySubmitting = false;

    const PAGE_SIZE = 20;

    // ============================================================
    // HELPER: CREATE TABLE CELL
    // ============================================================
    /**
     * Buat elemen <td> dengan teks value
     * @param {*} value
     * @returns {HTMLTableCellElement}
     */
    function cell(value) {
        const td = document.createElement("td");
        td.textContent = String(value ?? "—");
        return td;
    }

    // ============================================================
    // HELPER: IDENTITY STATUS BADGE
    // ============================================================
    /**
     * Mapping status identitas ke label & class CSS
     * @param {Object} user
     * @returns {[string, string]} [label, className]
     */
    function identityStatus(user) {
        switch (user.identity_status) {
            case "Verified":
                return ["Verified", "users-verified"];
            case "Pending":
                return ["Pending", "users-pending"];
            case "Rejected":
                return ["Rejected", "users-rejected"];
            default:
                return ["Not Uploaded", "users-missing"];
        }
    }

    // ============================================================
    // HELPER: DETAIL LINE (DL/DT/DD)
    // ============================================================
    /**
     * Tambahkan baris detail ke <dl id="user-detail">
     * @param {string} label
     * @param {*} value
     */
    function detailLine(label, value) {
        const dt = document.createElement("dt");
        const dd = document.createElement("dd");

        dt.textContent = label;
        dd.textContent = String(value ?? "—");

        $("user-detail").append(dt, dd);
    }

    // ============================================================
    // IDENTITY PREVIEW HELPERS
    // ============================================================
    /**
     * Bersihkan preview gambar identitas & revoke ObjectURL
     */
    function clearIdentityPreview() {
        const preview = $("identity-preview");

        preview.hidden = true;
        preview.removeAttribute("src");

        if (identityObjectUrl) {
            URL.revokeObjectURL(identityObjectUrl);
            identityObjectUrl = null;
        }

        identityVersion = "";
    }

    /**
     * Tampilkan/sembunyikan error di modal identitas
     * @param {string} text
     */
    function showIdentityError(text = "") {
        const error = $("identity-review-error");

        error.textContent = text;
        error.hidden = text === "";
    }

    /**
     * Reset state review identitas ke awal
     */
    function resetIdentityReview() {
        identityRequestVersion++;

        clearIdentityPreview();
        showIdentityError();

        $("identity-confirmed").checked = false;
        $("identity-reject-reason").value = "";

        $("identity-review-actions").hidden = true;
        $("identity-reject-form").hidden = true;

        $("identity-document-message").textContent = "";

        updateIdentityButtons();
    }

    /**
     * Update state button approve/reject berdasarkan kondisi
     */
    function updateIdentityButtons() {
        const ready =
            activeUser?.identity_status === "Pending" &&
            Boolean(identityVersion) &&
            !identitySubmitting;

        const rejecting =
            !$("identity-reject-form").hidden;

        const reason =
            $("identity-reject-reason").value.trim();

        $("identity-confirmed").disabled =
            !ready || rejecting;

        $("approve-identity").disabled =
            !ready ||
            rejecting ||
            !$("identity-confirmed").checked;

        $("reject-identity").disabled =
            !ready || rejecting;

        $("identity-reject-reason").disabled =
            !ready;

        $("confirm-identity-reject").disabled =
            !ready ||
            reason.length < 5 ||
            reason.length > 255;

        $("cancel-identity-reject").disabled =
            identitySubmitting;

        $("close-user-modal").disabled =
            identitySubmitting;

        $("close-user-bottom").disabled =
            identitySubmitting;
    }

    // ============================================================
    // LOAD IDENTITY DOCUMENT
    // ============================================================
    /**
     * Fetch & tampilkan dokumen identitas customer
     * @param {Object} user
     */
    async function loadIdentityDocument(user) {
        const version = ++identityRequestVersion;

        const preview = $("identity-preview");
        const documentMessage = $("identity-document-message");

        clearIdentityPreview();
        showIdentityError();

        if (!user.has_identity_doc) {
            documentMessage.textContent =
                "Tidak ada dokumen identitas yang diunggah.";

            return;
        }

        documentMessage.textContent =
            "Memuat dokumen identitas...";

        try {
            const response = await fetch(
                `/api/admin/users/identity-document.php?user_id=${encodeURIComponent(user.user_id)}`,
                {
                    credentials: "same-origin",
                    cache: "no-store"
                }
            );

            if (
                response.status === 401 ||
                response.status === 403
            ) {
                location.replace("/admin/login.php");
                return;
            }

            if (!response.ok) {
                throw new Error(
                    "Gagal memuat dokumen identitas."
                );
            }

            const documentVersion =
                response.headers.get("X-Identity-Version");

            // Validasi SHA256 hash (64 hex chars)
            if (
                !documentVersion ||
                !/^[a-f0-9]{64}$/.test(documentVersion)
            ) {
                throw new Error(
                    "Versi dokumen identitas tidak valid."
                );
            }

            const blob = await response.blob();

            // Validasi tipe file & ukuran
            if (
                !["image/jpeg", "image/png"].includes(blob.type) ||
                blob.size === 0
            ) {
                throw new Error(
                    "File gambar identitas tidak valid."
                );
            }

            // Cek apakah request masih current (anti-race condition)
            if (
                version !== identityRequestVersion ||
                modal.hidden
            ) {
                return;
            }

            const objectUrl = URL.createObjectURL(blob);

            identityObjectUrl = objectUrl;
            preview.src = objectUrl;

            // Pastikan gambar benar-benar bisa dibaca (decode async)
            await preview.decode();

            // Double-check version setelah decode
            if (
                version !== identityRequestVersion ||
                modal.hidden
            ) {
                return;
            }

            identityVersion = documentVersion;

            preview.hidden = false;
            documentMessage.textContent = "";

            // Tampilkan aksi review hanya jika status Pending
            $("identity-review-actions").hidden =
                user.identity_status !== "Pending";

            updateIdentityButtons();

        } catch (error) {
            if (version !== identityRequestVersion) {
                return;
            }

            clearIdentityPreview();

            documentMessage.textContent =
                error.message;

            $("identity-review-actions").hidden = true;

            updateIdentityButtons();
        }
    }

    // ============================================================
    // MODAL OPEN / CLOSE
    // ============================================================
    /**
     * Tutup modal & bersihkan state
     */
    function closeModal() {
        if (identitySubmitting) return;

        resetIdentityReview();

        activeUser = null;

        modal.hidden = true;

        lastFocused?.focus();
    }

    /**
     * Buka modal detail customer
     * @param {Object} user
     */
    function openModal(user) {
        if (identitySubmitting) return;

        lastFocused = document.activeElement;

        activeUser = user;

        resetIdentityReview();

        $("user-detail").replaceChildren();

        const [identity] = identityStatus(user);

        detailLine("User ID", user.user_id);
        detailLine("Nama", user.full_name);
        detailLine("Email", user.email || "—");
        detailLine("WhatsApp", user.phone || "—");
        detailLine("Alamat", user.address || "—");

        detailLine(
            "Jenis Identitas",
            user.identity_doc_type || "—"
        );

        detailLine("Status Identitas", identity);

        if (user.identity_status === "Rejected") {
            detailLine(
                "Alasan Penolakan",
                user.identity_reject_reason || "—"
            );
        }

        if (user.identity_status === "Verified") {

            const verifiedAt = user.identity_verified_at
                ? new Date(
                    user.identity_verified_at
                ).toLocaleString("id-ID", {
                    timeZone: "Asia/Jakarta"
                })
                : "—";

            detailLine("Diverifikasi Pada", verifiedAt);

            detailLine(
                "Diverifikasi Oleh (User ID)",
                user.identity_verified_by ?? "—"
            );
        }

        detailLine("Total Order", user.total_orders);
        detailLine("Order Selesai", user.completed_orders);

        modal.hidden = false;

        $("close-user-modal").focus();

        loadIdentityDocument(user);
    }

    // ============================================================
    // RENDER TABLE ROWS
    // ============================================================
    /**
     * Render daftar customer ke tabel
     * @param {Array} users
     */
    function renderRows(users) {
        tbody.replaceChildren();

        for (const user of users) {
            const row = document.createElement("tr");

            row.appendChild(cell(user.full_name));
            row.appendChild(cell(user.email || "—"));
            row.appendChild(cell(user.phone || "—"));
            row.appendChild(cell(user.total_orders));

            const statusCell = cell("");
            const badge = document.createElement("span");
            const [label, className] = identityStatus(user);

            badge.className = `users-badge ${className}`;
            badge.textContent = label;
            statusCell.appendChild(badge);
            row.appendChild(statusCell);

            const actionCell = cell("");
            const button = document.createElement("button");

            button.type = "button";
            button.className = "users-btn";
            button.textContent = user.identity_status === "Pending" ? "Review" : "Detail";
            button.addEventListener("click", () => openModal(user));

            actionCell.appendChild(button);
            row.appendChild(actionCell);

            tbody.appendChild(row);
        }

        $("users-empty").hidden = users.length !== 0;
    }

    // ============================================================
    // SUBMIT IDENTITY DECISION (APPROVE/REJECT)
    // ============================================================
    /**
     * Kirim keputusan verifikasi identitas ke server
     * @param {"approve"|"reject"} decision
     */
    async function submitIdentityDecision(decision) {
        if (
            identitySubmitting ||
            !activeUser ||
            activeUser.identity_status !== "Pending" ||
            !identityVersion
        ) {
            return;
        }

        const confirmed =
            $("identity-confirmed").checked;

        const reason =
            $("identity-reject-reason").value.trim();

        if (decision === "approve" && !confirmed) {
            return;
        }

        if (
            decision === "reject" &&
            (reason.length < 5 || reason.length > 255)
        ) {
            return;
        }

        const payload = {
            user_id: activeUser.user_id,
            decision,
            document_version: identityVersion,
            identity_confirmed: confirmed
        };

        if (decision === "reject") {
            payload.reason = reason;
        }

        identitySubmitting = true;

        showIdentityError();
        updateIdentityButtons();

        const button = decision === "approve"
            ? $("approve-identity")
            : $("confirm-identity-reject");

        const originalText = button.textContent;

        button.textContent = "Memproses...";

        let success = false;

        try {
            const response = await fetch(
                "/api/admin/users/identity-decision.php",
                {
                    method: "POST",
                    credentials: "same-origin",
                    cache: "no-store",
                    headers: {
                        "Content-Type": "application/json"
                    },
                    body: JSON.stringify(payload)
                }
            );

            if (
                response.status === 401 ||
                response.status === 403
            ) {
                location.replace("/admin/login.php");
                return;
            }

            const result = await response.json();

            if (!response.ok || result.success !== true) {

                if (response.status === 409) {
                    // Conflict: dokumen sudah berubah (version mismatch)
                    identityVersion = "";

                    $("identity-review-actions").hidden = true;

                    await loadUsers();
                }

                throw new Error(
                    result.message ||
                    "Gagal memperbarui status identitas."
                );
            }

            success = true;

        } catch (error) {
            showIdentityError(error.message);

        } finally {
            identitySubmitting = false;

            button.textContent = originalText;

            updateIdentityButtons();
        }

        if (success) {
            closeModal();

            page = 1;

            await loadUsers();

            message.textContent = decision === "approve"
                ? "Identitas customer berhasil diverifikasi."
                : "Identitas customer berhasil ditolak.";
        }
    }

    // ============================================================
    // LOAD USERS LIST
    // ============================================================
    /**
     * Fetch daftar customer dari API & render ke tabel
     */
    async function loadUsers() {
        const version = ++requestVersion;

        $("refresh-users").disabled = true;
        message.textContent = "Memuat customer...";

        try {
            const params = new URLSearchParams({
                page: String(page),
                per_page: String(PAGE_SIZE),
                search: search.value.trim(),
                identity_status: $("identity-filter").value
            });

            const response = await fetch(
                `/api/admin/users/list.php?${params}`,
                {
                    credentials: "same-origin",
                    cache: "no-store"
                }
            );

            if (response.status === 401 || response.status === 403) {
                location.replace("/admin/login.php");
                return;
            }

            const result = await response.json();

            if (!response.ok || result.success !== true) {
                throw new Error(
                    result.message || "Gagal mengambil data customer"
                );
            }

            // Abaikan respons request lama (anti-race condition)
            if (version !== requestVersion) return;

            page = Number(result.meta.page);
            totalPages = Number(result.meta.total_pages);

            const users = Array.isArray(result.data)
                ? result.data
                : [];

            renderRows(users);

            $("users-count").textContent =
                `${result.meta.total} customer ditemukan`;

            $("users-page").textContent =
                `Halaman ${page} dari ${totalPages}`;

            $("users-prev").disabled = page <= 1;
            $("users-next").disabled = page >= totalPages;

            message.textContent =
                `Menampilkan ${users.length} customer`;

        } catch (error) {
            if (version !== requestVersion) return;

            tbody.replaceChildren();
            $("users-empty").hidden = true;
            message.textContent = error.message;
            $("users-count").textContent = "Gagal memuat data";

        } finally {
            if (version === requestVersion) {
                $("refresh-users").disabled = false;
            }
        }
    }

    // ============================================================
    // EVENT LISTENERS
    // ============================================================

    // Debounce pencarian agar tidak mengirim request
    // pada setiap karakter yang diketik.
    search.addEventListener("input", () => {
        clearTimeout(searchTimer);
        page = 1;
        searchTimer = setTimeout(loadUsers, 350);
    });

    // Refresh manual
    $("refresh-users").addEventListener("click", loadUsers);

    // Pagination previous
    $("users-prev").addEventListener("click", () => {
        if (page <= 1) return;
        page--;
        loadUsers();
    });

    // Pagination next
    $("users-next").addEventListener("click", () => {
        if (page >= totalPages) return;
        page++;
        loadUsers();
    });

    // Close modal buttons
    $("close-user-modal").addEventListener("click", closeModal);
    $("close-user-bottom").addEventListener("click", closeModal);

    // Click overlay to close modal
    modal.addEventListener("click", event => {
        if (event.target === modal) closeModal();
    });

    // Escape key to close modal
    document.addEventListener("keydown", event => {
        if (event.key === "Escape" && !modal.hidden) {
            closeModal();
        }
    });

    // Checkbox konfirmasi review
    $("identity-confirmed").addEventListener(
        "change",
        updateIdentityButtons
    );

    // Input alasan reject
    $("identity-reject-reason").addEventListener(
        "input",
        updateIdentityButtons
    );

    // Button approve
    $("approve-identity").addEventListener(
        "click",
        () => submitIdentityDecision("approve")
    );

    // Button reject (buka form reject)
    $("reject-identity").addEventListener(
        "click",
        () => {
            if (identitySubmitting) return;

            $("identity-reject-form").hidden = false;

            $("identity-reject-reason").focus();

            updateIdentityButtons();
        }
    );

    // Button cancel reject
    $("cancel-identity-reject").addEventListener(
        "click",
        () => {
            if (identitySubmitting) return;

            $("identity-reject-form").hidden = true;
            $("identity-reject-reason").value = "";

            updateIdentityButtons();
        }
    );

    // Button confirm reject
    $("confirm-identity-reject").addEventListener(
        "click",
        () => submitIdentityDecision("reject")
    );

    // Filter status identitas
    $("identity-filter").addEventListener(
        "change",
        () => {
            clearTimeout(searchTimer);

            page = 1;

            loadUsers();
        }
    );

    // Header bersama NovaPS (admin dropdown & logout)
    const adminButton = $("adminBtn");

    adminButton?.addEventListener("click", () => {
        const wrapper = adminButton.parentElement;
        const isOpen = wrapper.hasAttribute("data-open");

        wrapper.toggleAttribute("data-open", !isOpen);
        adminButton.setAttribute(
            "aria-expanded",
            String(!isOpen)
        );
    });

    $("adminLogout")?.addEventListener("click", async () => {
        try {
            const response = await fetch("/api/admin/logout.php", {
                method: "POST",
                credentials: "same-origin",
                cache: "no-store"
            });

            if (!response.ok) {
                throw new Error("Logout gagal");
            }

            location.replace("/admin/login.php");
        } catch (error) {
            await Popup.error(error.message, "Logout Gagal");
        }
    });

    // ============================================================
    // INITIAL LOAD
    // ============================================================
    loadUsers();
})();