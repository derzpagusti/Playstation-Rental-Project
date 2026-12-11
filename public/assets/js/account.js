/**
 * NovaPS - My Account Page (account.js)
 *
 * Halaman manajemen profil pelanggan & upload dokumen identitas.
 * Fitur: edit profil (nama, telepon, email, alamat),
 * upload/preview dokumen identitas (KTP/SIM/Paspor),
 * validasi file (JPG/PNG max 2MB), sinkronisasi dengan NovaPS.profile,
 * status verifikasi identitas (Missing/Pending/Verified/Rejected),
 * toast notification untuk feedback user.
 *
 * @module pages/account
 * @version 1.0.0
 * @requires NovaPS namespace (session.js - auth check via data-require-login di HTML)
 * @requires NovaPS.profile (session.js - in-memory profile sync)
 *
 * ============================================================
 * DATA AWAL (SSR - Server Side Rendering)
 * ============================================================
 * - Data profil di-render oleh PHP di HTML: #initial-profile (JSON)
 * - Jika #initial-profile tidak ada/valid: fetch ke /api/me/profile.php
 * - Structure profil:
 *   {
 *     user_id: number,
 *     full_name: string,
 *     phone: string,
 *     email: string,
 *     address: string,
 *     identity_doc_type: "ktp" | "sim" | "passport" | "",
 *     identity_doc_uploaded: boolean,
 *     identity_status: "Missing" | "Pending" | "Verified" | "Rejected",
 *     identity_reject_reason: string|null
 *   }
 *
 * ============================================================
 * DOM ELEMENTS
 * ============================================================
 * - #profile-form: form utama (submit = simpan profil)
 * - #edit-profile: button "Edit Profil" (mulai edit)
 * - #account-actions: container tombol simpan/batal (hidden saat !editing)
 * - #cancel-field: button "Batal" (kembali ke view mode)
 * - #edit-banner: banner info saat mode edit
 * - #toast: toast notification container
 * - #idcard: input file (type=file, accept="image/*")
 * - #identity_doc_type: select (KTP/SIM/Paspor)
 * - [data-upload]: container upload dengan preview <img>
 * - #identity-status: pesan status verifikasi
 * - #identity-badge: badge status (color-coded)
 * - #edit-identity: button "Upload/Replace ID Card"
 * - #profile-display-name: nama tampilan di header
 * - #profile-avatar: inisial nama (2 huruf pertama)
 * - Fields: #fullname, #phone, #email, #address (input readonly saat !editing)
 * - #identity-rejection: container alasan tolak (hidden default)
 * - #identity-rejection-reason: teks alasan tolak
 *
 * ============================================================
 * STATE MANAGEMENT
 * ============================================================
 * - profile: Object|null (data profil dari server)
 * - editing: boolean (mode edit aktif/tidak)
 * - previewUrl: string|null (ObjectURL untuk preview file)
 * - fields: Object (mapping field name -> DOM element)
 *
 * ============================================================
 * IDENTITY STATUS (renderIdentityStatus)
 * ============================================================
 * State machine berdasarkan profile.identity_status:
 * - Missing: "Belum Diunggah" (missing) - upload sebelum order
 * - Pending: "Menunggu Verifikasi" (pending) - bisa order setelah verified
 * - Verified: "Terverifikasi" (verified) - bisa order
 * - Rejected: "Ditolak" (rejected) - tampilkan alasan, upload ulang
 *
 * Badge colors via CSS class: .is-missing, .is-pending, .is-verified, .is-rejected, .is-unsaved
 *
 * ============================================================
 * EDIT MODE (setEditing)
 * ============================================================
 * - editing=true: fields.readOnly=false, fileInput/typeInput enabled,
 *   editButton hidden, actions visible, banner visible,
 *   [data-field] toggle data-editing="true", focus ke field pertama
 * - editing=false: fields.readOnly=true, fileInput/typeInput disabled,
 *   editButton visible, actions hidden, banner hidden,
 *   [data-field] remove data-editing, render() ulang data dari profile
 * - target="identity": focus ke typeInput (saat klik "Replace ID Card")
 *
 * ============================================================
 * IMAGE PREVIEW & VALIDASI
 * ============================================================
 * - File input change handler:
 *   - Validasi tipe: image/jpeg, image/png
 *   - Validasi ukuran: 1 byte - 2 MB
 *   - ObjectURL: URL.createObjectURL(file) -> preview.onload -> set previewUrl, show preview
 *   - onerror: clearPreview, reset input, notify error
 *   - Badge: "Unsaved Changes" (unsaved) saat file baru dipilih
 *   - Status text: "Simpan perubahan untuk mengunggah dokumen baru. Identitas perlu diverifikasi ulang."
 *
 * ============================================================
 * PROFILE LOAD (loadProfile)
 * ============================================================
 * - GET /api/me/profile.php (credentials: same-origin, cache: no-store)
 * - 401/403 -> redirect /pages/login.php
 * - Response: {success: true, data: profileObject}
 * - Set profile = data, render(), setEditing(false)
 * - Error: toast notification + console.error
 *
 * ============================================================
 * PROFILE SAVE (form submit)
 * ============================================================
 * - Prevent default
 * - Validasi: nama, telepon, alamat wajib diisi
 * - Validasi telepon: regex /^08\d{8,13}$/ (setelah strip spasi/dash)
 * - Validasi email: HTML5 checkValidity() (jika diisi)
 * - Validasi: jika file dipilih, identity_doc_type wajib dipilih
 * - FormData: full_name, phone, email, address, identity_doc_type, identity_doc (file)
 * - POST /api/me/profile.php (multipart/form-data, credentials: same-origin)
 * - Response sukses: profile = result.data, setEditing(false), render(), toast "Profil berhasil diperbarui."
 * - Error: toast notification + console.error
 * - Finally: reset button states
 *
 * ============================================================
 * INITIALIZATION (initializeProfile)
 * ============================================================
 * - Cek #initial-profile element
 * - Ada & valid JSON + user_id: parse -> profile = data, render(), setEditing(false)
 * - Tidak ada/tidak valid: loadProfile() (fetch dari API)
 *
 * ============================================================
 * SYNCHRONISASI NOVAPS.PROFILE
 * ============================================================
 * - Setelah render(): NovaPS.profile.set({fullname, phone, email, address})
 * - Digunakan oleh halaman lain (order-form.js dll) untuk auto-fill
 *
 * ============================================================
 * KEAMANAN
 * ============================================================
 * - PHP Session = source of truth (server-side auth)
 * - Semua API: credentials: "same-origin" (PHPSESSID cookie)
 * - Server-side validasi: user hanya akses profil sendiri
 * - File upload validasi tipe & ukuran di client & server
 * - Rate limiting di server
 * - Validasi client-side HANYA untuk UX, server WAJIB validasi ulang
 */

(function () {
    // ============================================================
    // KONSTANTA & DOM ELEMENTS
    // ============================================================
    const API_BASE = "/api";
    const PROFILE_URL = `${API_BASE}/me/profile.php`;

    const form = document.getElementById("profile-form");
    const editButton = document.getElementById("edit-profile");
    const actions = document.getElementById("account-actions");
    const cancelButton = document.getElementById("cancel-field");
    const saveButton = actions.querySelector('[type="submit"]');
    const banner = document.getElementById("edit-banner");
    const toast = document.getElementById("toast");

    const fileInput = document.getElementById("idcard");
    const typeInput = document.getElementById("identity_doc_type");
    const upload = form.querySelector("[data-upload]");
    const preview = upload.querySelector("img");
    const identityStatus = document.getElementById("identity-status");

    const identityBadge = document.getElementById("identity-badge");
    const identityEditButton = document.getElementById("edit-identity");

    const displayName = document.getElementById("profile-display-name");
    const avatar = document.getElementById("profile-avatar");

    const fields = {
        full_name: document.getElementById("fullname"),
        phone: document.getElementById("phone"),
        email: document.getElementById("email"),
        address: document.getElementById("address")
    };

    // State
    let profile = null;
    let editing = false;
    let previewUrl = null;

    // ============================================================
    // HELPER: TOAST NOTIFICATION
    // ============================================================
    /**
     * Tampilkan toast notification (auto-hide 3 detik)
     * @param {string} message - Pesan yang ditampilkan
     */
    function notify(message) {
        toast.textContent = message;
        toast.setAttribute("data-open", "");

        setTimeout(() => {
            toast.removeAttribute("data-open");
        }, 3000);
    }

    // ============================================================
    // HELPER: IMAGE PREVIEW
    // ============================================================
    /**
     * Revoke ObjectURL preview untuk mencegah memory leak
     */
    function revokePreview() {
        if (previewUrl) {
            URL.revokeObjectURL(previewUrl);
            previewUrl = null;
        }
    }

    /**
     * Tampilkan/sembunyikan preview gambar identitas
     * @param {string} src - Source URL (ObjectURL atau server URL), kosong = sembunyikan
     */
    function displayImage(src) {
        if (src) {
            preview.src = src;

            // Tampilkan preview secara eksplisit
            preview.classList.remove("hidden");
            preview.style.display = "block";
            preview.style.width = "100%";
            preview.style.height = "100%";
            preview.style.objectFit = "contain";

            upload.setAttribute("data-has-image", "");
            upload.style.minHeight = "160px";
        } else {
            preview.removeAttribute("src");

            preview.style.display = "none";
            preview.classList.add("hidden");

            upload.removeAttribute("data-has-image");
            upload.style.minHeight = "";
        }
    }

    /**
     * Set badge status identitas
     * @param {string} state - "missing" | "pending" | "verified" | "rejected" | "unsaved"
     * @param {string} label - Teks label badge
     */
    function setIdentityBadge(state, label) {
        identityBadge.className = `identity-badge is-${state}`;
        identityBadge.textContent = label;
    }

    // ============================================================
    // RENDER IDENTITY STATUS
    // ============================================================
    /**
     * Render status verifikasi identitas berdasarkan profile.identity_status
     * Update badge, message, rejection reason, edit button text
     */
    function renderIdentityStatus() {
        const states = {
            Missing: {
                state: "missing",
                label: "Belum Diunggah",
                message:
                    "Unggah dokumen identitas Anda sebelum memesan."
            },

            Pending: {
                state: "pending",
                label: "Menunggu Verifikasi",
                message:
                    "Identitas Anda menunggu verifikasi admin. " +
                    "Anda dapat memesan setelah identitas diverifikasi."
            },

            Verified: {
                state: "verified",
                label: "Terverifikasi",
                message:
                    "Identitas Anda telah diverifikasi. " +
                    "Anda sekarang dapat memesan."
            },

            Rejected: {
                state: "rejected",
                label: "Ditolak",
                message:
                    "Identitas Anda tidak dapat diverifikasi. " +
                    "Silakan perbaiki informasi atau unggah dokumen baru."
            }
        };

        const status =
            states[profile.identity_status] || states.Missing;

        setIdentityBadge(
            status.state,
            status.label
        );

        identityStatus.textContent = status.message;

        const rejected =
            profile.identity_status === "Rejected";

        const rejection =
            document.getElementById("identity-rejection");

        const rejectionReason =
            document.getElementById("identity-rejection-reason");

        rejection.hidden = !rejected;

        rejectionReason.textContent = rejected
            ? profile.identity_reject_reason || ""
            : "";

        identityEditButton.textContent =
            profile.identity_doc_uploaded
                ? "Ganti Kartu Identitas"
                : "Unggah Kartu Identitas";
    }

    // ============================================================
    // RENDER PROFILE DATA
    // ============================================================
    /**
     * Render semua data profil ke form & UI
     * Sinkronisasi ke NovaPS.profile untuk halaman lain
     */
    function render() {
        if (!profile) return;

        // Isi field formulir
        fields.full_name.value = profile.full_name || "";
        fields.phone.value = profile.phone || "";
        fields.email.value = profile.email || "";
        fields.address.value = profile.address || "";

        typeInput.value = profile.identity_doc_type || "";
        fileInput.value = "";

        revokePreview();

        // Tampilkan gambar identitas dari server (jika sudah diunggah)
        if (profile.identity_doc_uploaded) {
            displayImage(`${PROFILE_URL}?image=1&t=${Date.now()}`);
        } else {
            displayImage("");
        }

        renderIdentityStatus();

        const name = profile.full_name || "Pelanggan NovaPS";

        displayName.textContent = name;

        // Avatar: inisial 2 kata pertama nama
        avatar.textContent = name
            .trim()
            .split(/\s+/)
            .slice(0, 2)
            .map(part => Array.from(part)[0] || "")
            .join("")
            .toUpperCase() || "NP";

        // Sinkronkan profil ke NovaPS.profile (in-memory)
        // Digunakan oleh halaman lain untuk auto-fill
        const displayProfile = {
            fullname: profile.full_name,
            phone: profile.phone,
            email: profile.email || "",
            address: profile.address || ""
        };

        NovaPS.profile.set(displayProfile);
    }

    // ============================================================
    // EDIT MODE TOGGLE
    // ============================================================
    /**
     * Toggle mode edit profil
     * @param {boolean} value - True = mode edit, False = mode view
     * @param {string} target - "profile" | "identity" (fokus field berbeda)
     */
    function setEditing(value, target = "profile") {
        editing = value;

        // Field readonly/enabled
        Object.values(fields).forEach(input => {
            input.readOnly = !editing;
        });

        fileInput.disabled = !editing;
        typeInput.disabled = !editing;

        // Toggle visibilitas tombol & banner
        editButton.hidden = editing;
        identityEditButton.hidden = editing;

        actions.hidden = !editing;
        banner.hidden = !editing;

        banner.textContent = editing
            ? "Anda dapat mengedit profil dan dokumen identitas."
            : "";

        // Data attribute untuk styling CSS
        form.querySelectorAll("[data-field]").forEach(field => {
            field.toggleAttribute("data-editing", editing);
        });

        // Fokus ke field yang sesuai
        if (editing) {
            if (target === "identity") {
                typeInput.focus();
            } else {
                fields.full_name.focus();
            }
        }
    }

    // ============================================================
    // LOAD PROFILE DARI API
    // ============================================================
    /**
     * Muat profil dari server API
     * Digunakan saat SSR tidak tersedia atau error
     */
    async function loadProfile() {
        try {
            const response = await fetch(PROFILE_URL, {
                method: "GET",
                credentials: "same-origin",
                cache: "no-store"
            });

            // Session expired
            if (response.status === 401 || response.status === 403) {
                location.replace("/pages/login.php");
                return;
            }

            const result = await response.json();

            // Double-check status (beberapa API return 200 tapi success=false)
            if (response.status === 401 || response.status === 403) {
                location.replace("/pages/login.php");
                return;
            }

            if (!response.ok || result.success !== true) {
                throw new Error(result.message || "Gagal memuat profil.");
            }

            profile = result.data;
            render();
            setEditing(false);

        } catch (error) {
            notify(error.message);
            console.error("Kesalahan memuat profil:", error);
        }
    }

    // ============================================================
    // EVENT LISTENERS
    // ============================================================

    // Mulai edit profil
    editButton.addEventListener("click", () => {
        if (!profile) return;
        setEditing(true);
    });

    // Mulai edit identitas (Upload/Replace ID Card)
    identityEditButton.addEventListener("click", () => {
        if (!profile || saveButton.disabled) return;

        setEditing(true, "identity");
    });

    // Batal edit -> kembalikan data dari server
    cancelButton.addEventListener("click", () => {
        if (saveButton.disabled) return;

        setEditing(false);
        render();
    });

    // Error load preview gambar server
    preview.addEventListener("error", () => {
        if (previewUrl) return; // Jika pakai ObjectURL, biarkan

        // File lama mungkin tidak tersedia di server
        displayImage("");

        notify("Gambar identitas tidak tersedia. " + "Silakan unggah kartu identitas baru jika perlu.");
    });

    // File input change: validasi & preview
    fileInput.addEventListener("change", () => {
        const file = fileInput.files[0];

        revokePreview();

        /**
         * Kembalikan preview ke gambar server (atau kosong)
         */
        function restoreIdentityPreview() {
            displayImage(
                profile.identity_doc_uploaded
                    ? `${PROFILE_URL}?image=1&t=${Date.now()}`
                    : ""
            );

            renderIdentityStatus();
        }

        if (!file) {
            restoreIdentityPreview();
            return;
        }

        // Validasi tipe file (JPG/PNG only)
        if (!["image/jpeg", "image/png"].includes(file.type)) {
            notify("Hanya file JPG dan PNG yang diterima.");
            fileInput.value = "";

            restoreIdentityPreview();
            return;
        }

        // Validasi ukuran (max 2 MB)
        if (file.size === 0 || file.size > 2 * 1024 * 1024) {
            notify("Silakan pilih gambar valid maksimal 2 MB.");
            fileInput.value = "";

            restoreIdentityPreview();
            return;
        }

        // Buat ObjectURL untuk preview
        previewUrl = URL.createObjectURL(file);

        displayImage(previewUrl);

        // Badge: unsaved changes
        setIdentityBadge("unsaved", "Perubahan Belum Disimpan");

        // Sembunyikan rejection reason
        document.getElementById("identity-rejection").hidden = true;

        // Update status message
        identityStatus.textContent = "Simpan perubahan untuk mengunggah dokumen identitas baru. " + "Identitas Anda akan perlu diverifikasi ulang.";
    });

    // ============================================================
    // FORM SUBMIT (SIMPAN PROFIL)
    // ============================================================
    form.addEventListener("submit", async event => {
        event.preventDefault();

        if (!editing || !profile || saveButton.disabled) return;

        // Ambil & trim nilai
        const name = fields.full_name.value.trim();
        const phone = fields.phone.value.trim();
        const email = fields.email.value.trim();
        const address = fields.address.value.trim();

        // Validasi wajib isi
        if (!name || !phone || !address) {
            notify("Nama, telepon dan alamat wajib diisi.");
            return;
        }

        // Validasi format telepon Indonesia (08xxxxxxxxxx)
        if (!/^08\d{8,13}$/.test(phone.replace(/[\s-]/g, ""))) {
            notify("Silakan masukkan nomor telepon yang valid.");
            return;
        }

        // Validasi email (jika diisi)
        if (email && !fields.email.checkValidity()) {
            notify("Silakan masukkan alamat email yang valid.");
            return;
        }

        const file = fileInput.files[0];

        // Jika file dipilih, tipe dokumen wajib dipilih
        if (file && !typeInput.value) {
            notify("Pilih jenis dokumen identitas terlebih dahulu.");
            return;
        }

        // Siapkan FormData untuk multipart upload
        const data = new FormData();

        data.append("full_name", name);
        data.append("phone", phone);
        data.append("email", email);
        data.append("address", address);
        data.append("identity_doc_type", typeInput.value);

        if (file) {
            data.append("identity_doc", file);
        }

        // Loading state
        saveButton.disabled = true;
        cancelButton.disabled = true;
        saveButton.textContent = "Menyimpan...";

        try {
            const response = await fetch(PROFILE_URL, {
                method: "POST",
                credentials: "same-origin",
                body: data
            });

            const result = await response.json();

            if (!response.ok || result.success !== true) {
                throw new Error(result.message || "Gagal memperbarui profil.");
            }

            // Update profil lokal & render
            profile = result.data;

            setEditing(false);
            render();
            notify("Profil berhasil diperbarui.");

        } catch (error) {
            notify(error.message);
            console.error("Kesalahan menyimpan profil:", error);

        } finally {
            saveButton.disabled = false;
            cancelButton.disabled = false;
            saveButton.textContent = "Simpan Perubahan";
        }
    });

    // ============================================================
    // INITIALIZATION
    // ============================================================
    /**
     * Inisialisasi halaman: coba SSR data, fallback ke API
     */
    function initializeProfile() {
        const initialProfile = document.getElementById("initial-profile");

        if (!initialProfile) {
            loadProfile();
            return;
        }

        try {
            const data = JSON.parse(initialProfile.textContent);

            if (!data || !data.user_id) {
                throw new Error("Profil awal tidak valid");
            }

            profile = data;

            render();
            setEditing(false);

        } catch (error) {
            console.error("Kesalahan profil awal:", error);
            loadProfile();
        }
    }

    initializeProfile();
})();