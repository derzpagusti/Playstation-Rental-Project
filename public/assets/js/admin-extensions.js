/**
 * NovaPS - Admin Extension Requests (admin-extensions.js)
 *
 * Modal untuk mengelola permintaan perpanjangan rental (extension) dari pelanggan.
 * Fitur: daftar permintaan pending, review detail + bukti pembayaran,
 * approve/reject dengan konfirmasi pembayaran, CSRF protection,
 * integrasi Popup untuk konfirmasi, refresh real-time.
 *
 * @module admin/extensions
 * @version 1.0.0
 * @requires NovaPS namespace: Popup (popup.js)
 * @requires PHP Session admin (server-side auth)
 *
 * ============================================================
 * STRUKTUR MODAL (HTML)
 * ============================================================
 * - #extension-modal: container modal (hidden default)
 * - #extension-message: pesan status loading/error
 * - #extension-count: badge jumlah permintaan
 * - #extension-list: container daftar permintaan
 * - .admin-extension-row: item daftar (nama + info + button review)
 * - #extension-review: panel detail (hidden default)
 * - #extension-detail: <dl> untuk detail permintaan
 * - #extension-proof: <img> bukti pembayaran (dari API)
 * - #extension-confirm-payment: checkbox konfirmasi pembayaran
 * - #extension-approve: button approve
 * - #extension-reject: button reject
 * - #extension-error: pesan error di panel review
 * - #extension-close: button tutup modal
 * - #review-extensions: button trigger buka modal (di navbar/admin UI)
 * - #refresh-rentals: button refresh time-remaining (trigger click setelah approve/reject)
 *
 * ============================================================
 * STATE MANAGEMENT
 * ============================================================
 * - requests: Array<Object> - daftar permintaan dari API
 * - selected: Object|null - permintaan yang sedang di-review
 * - busy: boolean - lock saat request API approve/reject
 * - csrf: string - token dari meta[name="admin-csrf"]
 *
 * ============================================================
 * API ENDPOINTS
 * ============================================================
 * Base: /api/admin/rentals/
 * - GET extensions.php: daftar permintaan pending
 *   Response: Array<ExtensionRequest>
 * - GET extension-proof.php?extension_id={id}: bukti pembayaran (image)
 * - POST extension-decision.php: approve/reject
 *   Body: {extension_id, action: "approve"|"reject", payment_confirmed: boolean}
 *   Header: X-CSRF-Token
 *
 * Semua request: credentials: "same-origin" (PHPSESSID cookie)
 * Cache: no-store
 *
 * ExtensionRequest object:
 * {
 *   extension_id: number,
 *   customer_name: string,
 *   booking_code: string,
 *   device_name: string,
 *   current_days: number,
 *   extra_days: number,
 *   total_days: number,
 *   additional_cost: number,
 *   proposed_end_time: string (ISO),
 *   payment_proof_exists: boolean
 * }
 *
 * ============================================================
 * FLOW KERJA
 * ============================================================
 * 1. Admin klik #review-extensions -> buka modal -> loadRequests()
 * 2. loadRequests(): fetch GET extensions.php -> render daftar
 * 3. Admin klik "Review" pada row -> review(request)
 *    - Tampilkan detail (detailLine)
 *    - Load bukti pembayaran (extension-proof.php)
 *    - Reset checkbox, disable approve
 * 4. Admin cek bukti -> centang checkbox -> enable approve
 * 5. Admin klik Approve/Reject -> decide(action)
 *    - Popup.confirm untuk konfirmasi
 *    - POST extension-decision.php dengan CSRF token
 *    - Sukses: loadRequests() ulang, trigger #refresh-rentals.click()
 *    - Error: tampilkan error di panel
 * 6. Tutup modal: closeModal() (hanya jika !busy)
 *
 * ============================================================
 * DETAIL RENDERING (review)
 * ============================================================
 * detailLine(label, value): buat <dt> + <dd> append ke #extension-detail
 * Field yang ditampilkan:
 * - Customer, Booking, Device
 * - Current Duration, Extra Duration, Total Duration
 * - Additional Cost (format Rupiah)
 * - New Return Date (locale id-ID, timezone Asia/Jakarta)
 *
 * Bukti pembayaran:
 * - Src: /api/admin/rentals/extension-proof.php?extension_id={id}
 * - onerror: hide image, tampilkan error
 *
 * ============================================================
 * KEAMANAN
 * ============================================================
 * - PHP Session = source of truth (server-side admin auth)
 * - Semua API: credentials: "same-origin" (PHPSESSID cookie)
 * - Server-side validasi: hanya admin yang bisa akses
 * - 401/403 response -> throw error (UI tampilkan pesan)
 * - CSRF Token: header X-CSRF-Token pada POST decision
 * - Rate limiting di server
 * - Validasi payment_confirmed wajib true untuk approve
 * - Double-check di decide(): cek selected masih sama, modal tidak hidden
 *
 * ============================================================
 * ACCESSIBILITY & UX
 * ============================================================
 * - Click overlay (modal background) -> closeModal
 * - Escape key -> closeModal
 * - ScrollIntoView ke panel review saat buka detail
 * - Smooth scroll behavior
 * - Disabled state pada button saat busy
 * - Loading state: "Loading..." message
 */

(() => {
  "use strict";

  // ============================================================
  // HELPER & DOM ELEMENTS
  // ============================================================
  const $ = id => document.getElementById(id);
  const modal = $("extension-modal");

  // Guard: jika modal tidak ada, hentikan
  if (!modal) return;

  // State
  let requests = [];      // Daftar permintaan dari API
  let selected = null;    // Permintaan yang sedang di-review
  let busy = false;       // Lock saat request API

  // CSRF Token dari meta tag
  const csrf = document.querySelector(
    'meta[name="admin-csrf"]'
  )?.content || "";

  /**
   * Format angka ke Rupiah Indonesia
   * @param {number|string} value
   * @returns {string} "Rp 10.000"
   */
  const money = value =>
    new Intl.NumberFormat("id-ID", {
      style: "currency",
      currency: "IDR",
      maximumFractionDigits: 0
    }).format(Number(value) || 0);

  // ============================================================
  // API RESPONSE HANDLING
  // ============================================================

  /**
   * Parse JSON response & validasi success + auth
   * @param {Response} response - Fetch response
   * @returns {Promise<any>} result.data
   * @throws {Error} Jika 401/403 atau success !== true
   */
  async function readJSON(response) {
    if (response.status === 401 || response.status === 403) {
      throw new Error("Sesi atau izin admin tidak valid.");
    }

    const data = await response.json();

    if (!response.ok || data.success !== true) {
      throw new Error(data.message || "Permintaan gagal diproses.");
    }

    return data.data;
  }

  // ============================================================
  // DETAIL RENDERING HELPER
  // ============================================================

  /**
   * Tambah baris detail (dt + dd) ke #extension-detail
   * @param {string} label - Label (dt)
   * @param {string} value - Nilai (dd)
   */
  function detailLine(label, value) {
    const dt = document.createElement("dt");
    const dd = document.createElement("dd");

    dt.textContent = label;
    dd.textContent = String(value ?? "—");

    $("extension-detail").append(dt, dd);
  }

  // ============================================================
  // REVIEW PERMINTAAN (TAMPILKAN DETAIL)
  // ============================================================

  /**
   * Tampilkan panel review untuk permintaan tertentu
   * @param {Object} request - ExtensionRequest object
   */
  function review(request) {
    selected = request;

    // Bersihkan detail lama
    $("extension-detail").replaceChildren();
    $("extension-error").textContent = "";
    $("extension-confirm-payment").checked = false;

    // Render detail permintaan
    detailLine("Customer", request.customer_name);
    detailLine("Booking", request.booking_code);
    detailLine("Device", request.device_name);
    detailLine("Current Duration", `${request.current_days} days`);
    detailLine("Extra Duration", `${request.extra_days} days`);
    detailLine("Total Duration", `${request.total_days} days`);
    detailLine("Additional Cost", money(request.additional_cost));
    detailLine(
      "New Return Date",
      new Date(request.proposed_end_time).toLocaleString("id-ID", {
        timeZone: "Asia/Jakarta"
      })
    );

    // Load bukti pembayaran
    const proof = $("extension-proof");

    proof.onerror = () => {
      $("extension-error").textContent =
        "Bukti pembayaran tidak dapat ditampilkan.";
      proof.hidden = true;
    };

    proof.hidden = false;
    proof.src =
      `/api/admin/rentals/extension-proof.php?extension_id=${request.extension_id}`;

    // Tampilkan panel review
    $("extension-review").hidden = false;
    $("extension-approve").disabled = true; // Di-enable saat checkbox dicentang

    // Scroll ke panel review
    $("extension-review").scrollIntoView({
      behavior: "smooth",
      block: "nearest"
    });
  }

  // ============================================================
  // LOAD DAFTAR PERMINTAAN
  // ============================================================

  /**
   * Fetch daftar permintaan perpanjangan & render ke modal
   */
  async function loadRequests() {
    $("extension-message").textContent = "Loading...";
    $("extension-review").hidden = true;
    selected = null;

    const response = await fetch(
      "/api/admin/rentals/extensions.php",
      {
        credentials: "same-origin",
        cache: "no-store"
      }
    );

    requests = await readJSON(response);

    // Update badge count
    $("extension-count").textContent = String(requests.length);

    // Render daftar
    $("extension-list").replaceChildren();

    for (const request of requests) {
      const row = document.createElement("div");
      row.className = "admin-extension-row";

      const info = document.createElement("div");
      const name = document.createElement("strong");
      const description = document.createElement("p");

      name.textContent = request.customer_name;
      description.className = "time-note";
      description.textContent =
        `${request.device_name} · +${request.extra_days} days · ` +
        money(request.additional_cost);

      info.append(name, description);

      const button = document.createElement("button");
      button.type = "button";
      button.className = "time-btn";
      button.textContent = "Review";
      button.addEventListener("click", () => review(request));

      row.append(info, button);
      $("extension-list").appendChild(row);
    }

    // Update pesan status
    $("extension-message").textContent =
      requests.length
        ? `${requests.length} request(s) awaiting verification.`
        : "No pending extension requests.";
  }

  // ============================================================
  // MODAL CLOSE
  // ============================================================

  /**
   * Tutup modal & bersihkan state
   */
  function closeModal() {
    if (busy) return;

    modal.hidden = true;

    const proof = $("extension-proof");
    proof.hidden = true;
    proof.removeAttribute("src");

    $("extension-review").hidden = true;
    selected = null;
  }

  // ============================================================
  // APPROVE / REJECT DECISION
  // ============================================================

  /**
   * Proses approve/reject permintaan
   * @param {"approve"|"reject"} action
   */
  async function decide(action) {
    if (!selected || busy) return;

    const isApprove = action === "approve";

    // Validasi checkbox konfirmasi pembayaran untuk approve
    if (
      isApprove &&
      !$("extension-confirm-payment").checked
    ) {
      $("extension-error").textContent =
        "Konfirmasi pembayaran terlebih dahulu.";
      return;
    }

    // Konfirmasi via Popup
    const confirmed = await Popup.confirm(
      `${isApprove ? "Approve" : "Reject"} ` +
      `extension #${selected.extension_id}?`,
      {
        title: isApprove
          ? "Approve Extension?"
          : "Reject Extension?",
        confirmText: isApprove ? "Approve" : "Reject",
        cancelText: "Cancel",
        danger: !isApprove
      }
    );

    // Double-check state setelah popup
    if (
      !confirmed ||
      busy ||
      modal.hidden ||
      selected !== request
    ) {
      return;
    }

    // Validasi ulang checkbox (defense in depth)
    if (
      isApprove &&
      !$("extension-confirm-payment").checked
    ) {
      $("extension-error").textContent =
        "Konfirmasi pembayaran terlebih dahulu.";
      return;
    }

    busy = true;
    $("extension-error").textContent = "";
    $("extension-approve").disabled = true;
    $("extension-reject").disabled = true;

    try {
      const response = await fetch(
        "/api/admin/rentals/extension-decision.php",
        {
          method: "POST",
          credentials: "same-origin",
          headers: {
            "Content-Type": "application/json",
            "X-CSRF-Token": csrf
          },
          body: JSON.stringify({
            extension_id: selected.extension_id,
            action,
            payment_confirmed:
              action === "approve"
                ? $("extension-confirm-payment").checked
                : false
          })
        }
      );

      await readJSON(response);

      // Reload daftar permintaan
      await loadRequests();

      // Refresh Time Remaining page tanpa reload halaman
      $("refresh-rentals").click();

    } catch (error) {
      $("extension-error").textContent = error.message;
    } finally {
      busy = false;
      $("extension-approve").disabled = !selected;
      $("extension-reject").disabled = false;
    }
  }

  // ============================================================
  // EVENT LISTENERS
  // ============================================================

  // Buka modal: button review extensions
  $("review-extensions").addEventListener("click", async () => {
    modal.hidden = false;

    try {
      await loadRequests();
    } catch (error) {
      $("extension-message").textContent = error.message;
    }
  });

  // Tutup modal: button close
  $("extension-close").addEventListener("click", closeModal);

  // Checkbox konfirmasi pembayaran: enable/disable approve
  $("extension-confirm-payment").addEventListener("change", event => {
    $("extension-approve").disabled = !event.target.checked;
  });

  // Button approve/reject
  $("extension-approve").addEventListener("click", () => decide("approve"));
  $("extension-reject").addEventListener("click", () => decide("reject"));

  // Click overlay (modal background) untuk tutup
  modal.addEventListener("click", event => {
    if (event.target === modal) closeModal();
  });

  // Escape key tutup modal
  document.addEventListener("keydown", event => {
    if (event.key === "Escape" && !modal.hidden) {
      closeModal();
    }
  });

  // ============================================================
  // INITIAL LOAD
  // ============================================================

  // Ambil jumlah pengajuan saat halaman admin dibuka
  // (hanya untuk update badge count, modal tidak dibuka)
  loadRequests().catch(error => {
    $("extension-message").textContent = error.message;
  });
})();