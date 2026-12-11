/**
 * NovaPS - Admin Late Fees Management (admin-late-fees.js)
 *
 * Halaman/admin component untuk mengelola denda keterlambatan (late fees) rental.
 * Fitur: daftar rental dengan late fee unpaid, modal konfirmasi pembayaran,
 * pilihan metode pembayaran (Cash/QRIS), CSRF protection, auto-refresh visibility.
 *
 * @module admin/late-fees
 * @version 1.0.0
 * @requires NovaPS namespace: Popup (popup.js)
 * @requires PHP Session admin (server-side auth)
 *
 * ============================================================
 * DOM ELEMENTS (wajib ada di HTML)
 * ============================================================
 * Tabel:
 * - #late-fee-body: <tbody> daftar rental dengan late fee
 * - #late-fee-message: pesan status loading/error/count
 * - #refresh-late-fees: button refresh manual
 *
 * Modal:
 * - #late-fee-modal: container modal konfirmasi (hidden default)
 * - #late-fee-detail: <dl> detail rental (customer, booking, device, late fee)
 * - #late-fee-qris: container QRIS info (hidden jika Cash)
 * - #late-fee-instructions: teks instruksi berdasarkan metode
 * - #late-fee-error: pesan error di modal
 * - #late-fee-submit: button konfirmasi pembayaran
 * - #late-fee-close: button tutup modal (x)
 * - #late-fee-cancel: button batal di modal
 * - input[name="late-fee-method"]: radio Cash / QRIS
 *
 * ============================================================
 * STATE MANAGEMENT
 * ============================================================
 * - selectedRental: Object|null - rental yang dipilih untuk bayar
 * - submitting: boolean - lock saat request API konfirmasi
 * - loading: boolean - lock saat loadLateFees()
 * - csrf: string - token dari meta[name="admin-csrf"]
 *
 * ============================================================
 * API ENDPOINTS
 * ============================================================
 * Base: /api/admin/rentals/
 * - GET unpaid-late-fees.php: daftar rental dengan late fee unpaid
 *   Response: Array<RentalLateFee>
 * - POST pay-late-fee.php: konfirmasi pembayaran late fee
 *   Body: {rental_id, payment_method: "Cash"|"QRIS"}
 *   Header: X-CSRF-Token
 *
 * Semua request: credentials: "same-origin" (PHPSESSID cookie)
 * Cache: no-store
 *
 * RentalLateFee object:
 * {
 *   rental_id: number,
 *   full_name: string,
 *   booking_code: string,
 *   device_name: string,
 *   late_fee: number
 * }
 *
 * ============================================================
 * FLOW KERJA
 * ============================================================
 * 1. Load halaman -> loadLateFees() -> fetch GET unpaid-late-fees.php
 * 2. Render tabel: nama, booking, device, late fee (Rupiah), button "Receive Payment"
 * 3. Admin klik "Receive Payment" -> openModal(rental)
 *    - Tampilkan detail rental
 *    - Default method: Cash
 *    - Update instructions view
 * 4. Admin pilih metode (Cash/QRIS) -> updateMethodView()
 *    - QRIS: tampilkan #late-fee-qris, instruksi cek transaction history
 *    - Cash: sembunyikan QRIS, instruksi konfirmasi uang tunai
 * 5. Admin klik "Confirm Payment" -> confirmPayment()
 *    - Popup.confirm dengan detail pembayaran
 *    - POST pay-late-fee.php dengan CSRF token
 *    - Sukses: close modal, loadLateFees() ulang, tampilkan pesan sukses
 *    - Error: tampilkan error di modal
 * 6. Tutup modal: closeModal() (hanya jika !submitting)
 *
 * ============================================================
 * AUTO-REFRESH & VISIBILITY
 * ============================================================
 * - visibilitychange event: loadLateFees() saat tab jadi visible & modal hidden
 * - Tidak ada setInterval (hanya manual & visibility)
 * - Deduping: loading & submitting flag prevent concurrent requests
 *
 * ============================================================
 * KEAMANAN
 * ============================================================
 * - PHP Session = source of truth (server-side admin auth)
 * - Semua API: credentials: "same-origin" (PHPSESSID cookie)
 * - Server-side validasi: hanya admin yang bisa akses
 * - 401/403 response -> throw error dengan pesan session expired
 * - CSRF Token: header X-CSRF-Token pada POST pay-late-fee.php
 * - Rate limiting di server
 * - Double-check di confirmPayment():
 *   - confirmed dari Popup
 *   - !submitting
 *   - !modal.hidden
 *   - selectedRental masih sama
 *   - getPaymentMethod() masih sama (hindari race condition)
 *
 * ============================================================
 * ACCESSIBILITY & UX
 * ============================================================
 * - Click overlay (modal background) -> closeModal
 * - Escape key -> closeModal
 * - Radio button change -> updateMethodView() real-time
 * - Loading state: button disabled, "Loading late fees..."
 * - Submitting state: button disabled, "Processing..."
 * - Format Rupiah konsisten via Intl.NumberFormat id-ID
 */

(() => {
  "use strict";

  // ============================================================
  // HELPER & DOM ELEMENTS
  // ============================================================
  const $ = id => document.getElementById(id);

  const body = $("late-fee-body");
  const message = $("late-fee-message");
  const refreshButton = $("refresh-late-fees");
  const modal = $("late-fee-modal");
  const detail = $("late-fee-detail");
  const qris = $("late-fee-qris");
  const instructions = $("late-fee-instructions");
  const errorText = $("late-fee-error");
  const submitButton = $("late-fee-submit");

  // Guard: elemen wajib ada
  if (!body || !message || !refreshButton || !modal) return;

  // CSRF Token dari meta tag
  const csrf = document.querySelector(
    'meta[name="admin-csrf"]'
  )?.content || "";

  /**
   * Format angka ke Rupiah Indonesia
   * @param {number|string} amount
   * @returns {string} "Rp 10.000"
   */
  const money = amount => new Intl.NumberFormat("id-ID", {
    style: "currency",
    currency: "IDR",
    maximumFractionDigits: 0
  }).format(amount);

  // State
  let selectedRental = null;  // Rental yang dipilih untuk bayar
  let submitting = false;     // Lock saat request API
  let loading = false;        // Lock saat loadLateFees()

  // ============================================================
  // API RESPONSE HANDLING
  // ============================================================

  /**
   * Parse JSON response & validasi success
   * @param {Response} response - Fetch response
   * @returns {Promise<any>} result.data
   * @throws {Error} Jika response tidak ok atau success !== true
   */
  async function readResponse(response) {
    const result = await response.json();

    if (!response.ok || result.success !== true) {
      throw new Error(
        result.message || result.error?.message || "Request gagal"
      );
    }

    return result.data;
  }

  // ============================================================
  // TABLE HELPERS
  // ============================================================

  /**
   * Buat <td> dan append ke row
   * @param {HTMLTableRowElement} row
   * @param {any} value
   * @returns {HTMLTableCellElement}
   */
  function makeCell(row, value) {
    const cell = document.createElement("td");
    cell.textContent = String(value ?? "—");
    row.appendChild(cell);
    return cell;
  }

  /**
   * Tambah baris detail (dt + dd) ke #late-fee-detail
   * @param {string} label
   * @param {string} value
   */
  function addDetail(label, value) {
    const dt = document.createElement("dt");
    const dd = document.createElement("dd");

    dt.textContent = label;
    dd.textContent = value;
    detail.append(dt, dd);
  }

  // ============================================================
  // PAYMENT METHOD HANDLING
  // ============================================================

  /**
   * Ambil nilai radio payment method yang dipilih
   * @returns {"Cash"|"QRIS"} Default "Cash"
   */
  function getPaymentMethod() {
    return document.querySelector(
      'input[name="late-fee-method"]:checked'
    )?.value || "Cash";
  }

  /**
   * Update tampilan berdasarkan metode pembayaran
   * - QRIS: tampilkan qris container, instruksi cek history
   * - Cash: sembunyikan qris, instruksi konfirmasi tunai
   */
  function updateMethodView() {
    const method = getPaymentMethod();

    qris.hidden = method !== "QRIS";

    instructions.textContent = method === "QRIS"
      ? "Check the recipient's transaction history and confirm " +
        "the exact amount before marking this fee as paid."
      : "Confirm only after receiving the exact cash amount.";
  }

  // ============================================================
  // MODAL HANDLING
  // ============================================================

  /**
   * Buka modal konfirmasi pembayaran untuk rental
   * @param {Object} rental - RentalLateFee object
   */
  function openModal(rental) {
    selectedRental = rental;
    detail.replaceChildren();

    // Render detail rental
    addDetail("Customer", rental.full_name);
    addDetail("Booking", rental.booking_code);
    addDetail("Device", rental.device_name);
    addDetail("Late Fee", money(rental.late_fee));

    // Default ke Cash
    document.querySelector(
      'input[name="late-fee-method"][value="Cash"]'
    ).checked = true;

    errorText.textContent = "";
    submitButton.disabled = false;
    updateMethodView();

    modal.hidden = false;
  }

  /**
   * Tutup modal & bersihkan state
   */
  function closeModal() {
    if (submitting) return;

    modal.hidden = true;
    selectedRental = null;
    errorText.textContent = "";
  }

  // ============================================================
  // CONFIRM PAYMENT
  // ============================================================

  /**
   * Proses konfirmasi pembayaran late fee
   */
  async function confirmPayment() {
    if (!selectedRental || submitting) return;

    const rental = selectedRental;
    const method = getPaymentMethod();

    // Konfirmasi via Popup
    const confirmed = await Popup.confirm(
      `Confirm ${method} late fee payment?\n\n` +
      `Booking: ${rental.booking_code}\n` +
      `Device: ${rental.device_name}\n` +
      `Amount: ${money(rental.late_fee)}\n\n` +
      "Only continue if payment has been received and verified.",
      {
        title: "Confirm Late Fee Payment",
        confirmText: "Confirm Payment",
        cancelText: "Cancel"
      }
    );

    // Double-check state setelah popup (race condition prevention)
    if (
      !confirmed ||
      submitting ||
      modal.hidden ||
      selectedRental !== rental ||
      getPaymentMethod() !== method
    ) {
      return;
    }

    submitting = true;
    submitButton.disabled = true;
    submitButton.textContent = "Processing...";
    errorText.textContent = "";

    try {
      const response = await fetch(
        "/api/admin/rentals/pay-late-fee.php",
        {
          method: "POST",
          credentials: "same-origin",
          cache: "no-store",
          headers: {
            "Content-Type": "application/json",
            "X-CSRF-Token": csrf
          },
          body: JSON.stringify({
            rental_id: rental.rental_id,
            payment_method: method
          })
        }
      );

      // Handle auth error khusus
      if (response.status === 401 || response.status === 403) {
        throw new Error(
          "Session expired or access denied. Please log in again."
        );
      }

      await readResponse(response);

      // Sukses: tutup modal, reload data
      modal.hidden = true;
      selectedRental = null;

      submitting = false;
      await loadLateFees();

      message.textContent =
        `Late fee successfully paid via ${method}.`;

    } catch (error) {
      errorText.textContent = error.message;
    } finally {
      submitting = false;
      submitButton.disabled = false;
      submitButton.textContent = "Confirm Payment";
    }
  }

  // ============================================================
  // LOAD LATE FEES DATA
  // ============================================================

  /**
   * Fetch daftar late fee unpaid & render ke tabel
   */
  async function loadLateFees() {
    // Prevent concurrent loads
    if (loading || submitting) return;

    loading = true;
    refreshButton.disabled = true;
    body.replaceChildren();
    message.textContent = "Loading late fees...";

    try {
      const response = await fetch(
        "/api/admin/rentals/unpaid-late-fees.php",
        {
          credentials: "same-origin",
          cache: "no-store"
        }
      );

      const rentals = await readResponse(response);

      // Render tabel
      for (const rental of rentals) {
        const row = document.createElement("tr");

        makeCell(row, rental.full_name);
        makeCell(row, rental.booking_code);
        makeCell(row, rental.device_name);
        makeCell(row, money(rental.late_fee));

        const action = document.createElement("td");
        const button = document.createElement("button");

        button.type = "button";
        button.className = "time-btn";
        button.textContent = "Receive Payment";

        button.addEventListener("click", () => {
          openModal(rental);
        });

        action.appendChild(button);
        row.appendChild(action);
        body.appendChild(row);
      }

      // Update pesan status
      message.textContent = rentals.length
        ? `${rentals.length} unpaid late fee(s).`
        : "No unpaid late fees.";

    } catch (error) {
      message.textContent = error.message;
    } finally {
      loading = false;
      refreshButton.disabled = false;
    }
  }

  // ============================================================
  // EVENT LISTENERS
  // ============================================================

  // Radio payment method change
  document.querySelectorAll(
    'input[name="late-fee-method"]'
  ).forEach(radio => {
    radio.addEventListener("change", updateMethodView);
  });

  // Modal close buttons
  $("late-fee-close").addEventListener("click", closeModal);
  $("late-fee-cancel").addEventListener("click", closeModal);

  // Submit payment
  submitButton.addEventListener("click", confirmPayment);

  // Refresh manual
  refreshButton.addEventListener("click", loadLateFees);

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

  // Visibility change: refresh saat tab visible & modal hidden
  document.addEventListener("visibilitychange", () => {
    if (!document.hidden && modal.hidden) {
      loadLateFees();
    }
  });

  // ============================================================
  // INITIAL LOAD
  // ============================================================
  loadLateFees();
})();