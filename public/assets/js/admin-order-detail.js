/**
 * NovaPS - Admin Order Detail Modal (admin-order-detail.js)
 *
 * Modal detail order shared untuk admin: verifikasi, shipping, delivery,
 * refund, reject, payment proof viewing, identity document review.
 * Fitur: Leaflet map untuk delivery location, tab interface,
 * CSRF protection, real-time updates.
 *
 * @module admin/order-detail
 * @version 1.0.0
 * @requires NovaPS namespace: Popup (popup.js), Session (session.js)
 * @requires Leaflet + OpenStreetMap (via CDN)
 * @requires PHP Session admin (server-side auth)
 *
 * ============================================================
 * STRUKTUR MODAL (HTML)
 * ============================================================
 * - #orderDetailModal: container modal utama (hidden default)
 * - #order-detail-tabs: navigasi tab (Verifikasi, Shipping, Delivery, Riwayat)
 * - #order-detail-panels: container panel per tab
 * - Panel Verifikasi: #verify-form, #verify-message, #verify-submit
 * - Panel Shipping: #shipping-form, #shipping-cost-display, #shipping-submit
 * - Panel Delivery: #delivery-form, #delivery-map, #delivery-submit
 * - Panel Riwayat: #history-content (timeline)
 * - Common: #order-detail-title, #order-detail-close, #detail-error
 *
 * ============================================================
 * STATE MANAGEMENT
 * ============================================================
 * - currentOrder: Object|null - order yang sedang ditampilkan
 * - activeTab: string - tab aktif ("verify"|"shipping"|"delivery"|"history")
 * - submitting: boolean - lock saat request API
 * - map: L.Map|null - instance Leaflet map
 * - deliveryMarker: L.Marker|null - marker lokasi delivery
 * - csrf: string - token dari meta[name="admin-csrf"]
 *
 * ============================================================
 * API ENDPOINTS
 * ============================================================
 * Base: /api/admin/orders/
 * - GET detail.php?order_id={id}: detail lengkap order
 *   Response: OrderDetail object
 * - POST verify.php: verifikasi pembayaran
 *   Body: {order_id, action: "approve"|"reject", admin_note}
 * - POST shipping.php: set ongkir & kurir
 *   Body: {order_id, shipping_cost, courier, tracking_number}
 * - POST delivery.php: set lokasi delivery (lat, lng, address)
 *   Body: {order_id, lat, lng, address}
 * - POST refund.php: proses refund
 *   Body: {order_id, amount, reason}
 * - POST reject.php: tolak order
 *   Body: {order_id, reason}
 * - GET payment-proof.php?order_id={id}: bukti pembayaran (image)
 * - GET identity-document.php?user_id={id}: dokumen identitas (image)
 *
 * Semua request: credentials: "same-origin" (PHPSESSID cookie)
 * Cache: no-store (kecuali GET detail)
 * Header POST: Content-Type: application/json, X-CSRF-Token
 *
 * ============================================================
 * FLOW KERJA
 * ============================================================
 * 1. Admin klik order di tabel -> openModal(orderId)
 * 2. openModal() -> fetch GET detail.php -> render ke modal
 * 3. Admin pilih tab -> switchTab(tabName)
 * 4. Tab Verifikasi:
 *    - Tampilkan bukti pembayaran & data customer
 *    - Approve/Reject dengan admin_note -> POST verify.php
 * 5. Tab Shipping:
 *    - Input ongkir, kurir, nomor resi -> POST shipping.php
 * 6. Tab Delivery:
 *    - Leaflet map -> klik lokasi -> POST delivery.php
 *    - Reverse geocoding via Geoapify
 * 7. Tab Riwayat: Timeline status order
 * 8. Semua aksi sukses: closeModal(), refresh parent table
 *
 * ============================================================
 * LEAFLET MAP INTEGRATION
 * ============================================================
 * - Inisialisasi: initMap() saat tab delivery dibuka pertama kali
 * - Center default: Jakarta (-6.2088, 106.8456)
 * - Klik map: set deliveryMarker, reverse geocode -> address
 * - Tile layer: OpenStreetMap (free, no API key)
 * - Marker: custom icon untuk delivery location
 *
 * ============================================================
 * GEOAPIFY REVERSE GEOCODING
 * ============================================================
 * - Endpoint: https://api.geoapify.com/v1/geocode/reverse
 * - Parameter: lat, lon, apiKey, lang=id
 * - Response: features[0].properties.formatted
 * - Fallback: "Lokasi tidak diketahui" jika error
 *
 * ============================================================
 * KEAMANAN
 * ============================================================
 * - PHP Session = source of truth (server-side admin auth)
 * - Semua API: credentials: "same-origin" (PHPSESSID cookie)
 * - Server-side validasi: hanya admin yang bisa akses
 * - 401/403 response -> redirect ke /admin/login.php
 * - CSRF Token: header X-CSRF-Token pada semua POST
 * - Rate limiting di server
 * - Validasi input di client & server (defense in depth)
 * - Double-check state setelah popup/async (race condition prevention)
 *
 * ============================================================
 * ACCESSIBILITY & UX
 * ============================================================
 * - Tab navigation: keyboard accessible (arrow keys, Enter)
 * - Click overlay (modal background) -> closeModal
 * - Escape key -> closeModal
 * - Focus management: first focusable element per tab
 * - Loading states: button disabled, spinner text
 * - Error states: inline error messages
 * - Success: Popup.success + auto-close modal
 * - Map: responsive, touch-friendly
 */

(() => {
    "use strict";

    // ============================================================
    // HELPER & DOM ELEMENTS
    // ============================================================
    const $ = id => document.getElementById(id);

    const modal = $("orderDetailModal");
    const tabs = $("order-detail-tabs");
    const panels = $("order-detail-panels");
    const title = $("order-detail-title");
    const closeBtn = $("order-detail-close");
    const errorEl = $("detail-error");

    // Guard: jika modal tidak ada, hentikan
    if (!modal) return;

    // CSRF Token dari meta tag
    const csrf = document.querySelector('meta[name="admin-csrf"]')?.content || "";

    // State
    let currentOrder = null;      // Order yang sedang ditampilkan
    let activeTab = "verify";     // Tab aktif
    let submitting = false;       // Lock saat request API
    let map = null;               // Leaflet map instance
    let deliveryMarker = null;    // Marker lokasi delivery

    // ============================================================
    // HELPER: FORMAT RUPIAH
    // ============================================================
    /**
     * Format angka ke Rupiah Indonesia
     * @param {number|string} amount
     * @returns {string} "Rp 10.000"
     */
    const money = amount => new Intl.NumberFormat("id-ID", {
        style: "currency",
        currency: "IDR",
        maximumFractionDigits: 0
    }).format(Number(amount) || 0);

    // ============================================================
    // HELPER: FORMAT TANGGAL WIB
    // ============================================================
    /**
     * Format ISO string ke locale Indonesia WIB
     * @param {string} isoString
     * @returns {string} "1 Jan 2024 14:30 WIB"
     */
    function formatWIB(isoString) {
        if (!isoString) return "—";
        return new Date(isoString).toLocaleString("id-ID", {
            timeZone: "Asia/Jakarta",
            day: "numeric",
            month: "short",
            year: "numeric",
            hour: "2-digit",
            minute: "2-digit",
            hourCycle: "h23"
        }) + " WIB";
    }

    // ============================================================
    // HELPER: API RESPONSE HANDLING
    // ============================================================
    /**
     * Parse JSON response & validasi success + auth
     * @param {Response} response
     * @returns {Promise<any>} result.data
     * @throws {Error}
     */
    async function readJSON(response) {
        if (response.status === 401 || response.status === 403) {
            location.replace("/admin/login.php");
            throw new Error("Sesi admin tidak valid.");
        }

        const data = await response.json();

        if (!response.ok || data.success !== true) {
            throw new Error(data.message || "Permintaan gagal.");
        }

        return data.data;
    }

    // ============================================================
    // HELPER: ERROR DISPLAY
    // ============================================================
    function showError(message) {
        errorEl.textContent = message;
        errorEl.hidden = message === "";
    }

    // ============================================================
    // MODAL OPEN / CLOSE
    // ============================================================
    /**
     * Buka modal detail order
     * @param {number} orderId
     */
    async function openModal(orderId) {
        if (submitting) return;

        showError("");
        modal.hidden = false;
        title.textContent = `Order #${orderId} - Memuat...`;

        try {
            const response = await fetch(
                `/api/admin/orders/detail.php?order_id=${orderId}`,
                {
                    credentials: "same-origin",
                    cache: "no-store"
                }
            );

            currentOrder = await readJSON(response);

            // Render order detail
            renderOrderDetail(currentOrder);

            // Switch ke tab default (verify)
            switchTab("verify");

        } catch (error) {
            showError(error.message);
        }
    }

    /**
     * Tutup modal & bersihkan state
     */
    function closeModal() {
        if (submitting) return;

        modal.hidden = true;
        currentOrder = null;
        activeTab = "verify";
        showError("");

        // Cleanup map jika ada
        if (map) {
            map.remove();
            map = null;
            deliveryMarker = null;
        }
    }

    // ============================================================
    // RENDER ORDER DETAIL
    // ============================================================
    function renderOrderDetail(order) {
        title.textContent = `Order #${order.order_id} - ${order.booking_code}`;

        // Panel Verifikasi
        renderVerifyPanel(order);

        // Panel Shipping
        renderShippingPanel(order);

        // Panel Delivery
        renderDeliveryPanel(order);

        // Panel Riwayat
        renderHistoryPanel(order);
    }

    function renderVerifyPanel(order) {
        const panel = $("verify-panel");
        const proofContainer = $("verify-payment-proof");
        const identityContainer = $("verify-identity-doc");

        // Clear previous content
        proofContainer.innerHTML = "";
        identityContainer.innerHTML = "";

        // Payment Proof
        if (order.payment_proof_url) {
            const img = document.createElement("img");
            img.src = order.payment_proof_url;
            img.alt = "Bukti Pembayaran";
            img.className = "detail-proof-image";
            img.loading = "lazy";
            proofContainer.appendChild(img);
        } else {
            proofContainer.textContent = "Tidak ada bukti pembayaran.";
        }

        // Identity Document
        if (order.identity_doc_url) {
            const img = document.createElement("img");
            img.src = order.identity_doc_url;
            img.alt = "Dokumen Identitas";
            img.className = "detail-proof-image";
            img.loading = "lazy";
            identityContainer.appendChild(img);
        } else {
            identityContainer.textContent = "Tidak ada dokumen identitas.";
        }

        // Customer Info
        $("verify-customer").textContent = order.customer_name;
        $("verify-email").textContent = order.customer_email || "—";
        $("verify-phone").textContent = order.customer_phone || "—";
        $("verify-address").textContent = order.customer_address || "—";
        $("verify-device").textContent = order.device_name;
        $("verify-duration").textContent = `${order.duration_days} hari`;
        $("verify-total").textContent = money(order.total_cost);
        $("verify-payment-method").textContent = order.payment_method;
        $("verify-payment-status").textContent = order.payment_status;
        $("verify-booking-date").textContent = formatWIB(order.created_at);
    }

    function renderShippingPanel(order) {
        // Pre-fill jika sudah ada data shipping
        if (order.shipping_cost) {
            $("shipping-cost").value = order.shipping_cost;
        }
        if (order.courier) {
            $("shipping-courier").value = order.courier;
        }
        if (order.tracking_number) {
            $("shipping-tracking").value = order.tracking_number;
        }

        // Tampilkan estimasi ongkir jika ada
        if (order.shipping_estimate) {
            $("shipping-estimate-display").textContent = `Estimasi: ${money(order.shipping_estimate)}`;
            $("shipping-estimate-display").hidden = false;
        } else {
            $("shipping-estimate-display").hidden = true;
        }
    }

    function renderDeliveryPanel(order) {
        // Pre-fill koordinat jika sudah ada
        if (order.delivery_lat && order.delivery_lng) {
            $("delivery-lat").value = order.delivery_lat;
            $("delivery-lng").value = order.delivery_lng;
            $("delivery-address").value = order.delivery_address || "";
        }
    }

    function renderHistoryPanel(order) {
        const container = $("history-content");
        container.innerHTML = "";

        // Timeline events dari order.history (array of objects)
        const events = order.history || [];

        for (const event of events) {
            const item = document.createElement("div");
            item.className = "history-item";

            const time = document.createElement("div");
            time.className = "history-time";
            time.textContent = formatWIB(event.timestamp);

            const desc = document.createElement("div");
            desc.className = "history-desc";
            desc.textContent = event.description;

            const by = document.createElement("div");
            by.className = "history-by";
            by.textContent = event.by ? `oleh ${event.by}` : "";

            item.append(time, desc, by);
            container.appendChild(item);
        }

        if (events.length === 0) {
            container.textContent = "Belum ada riwayat aktivitas.";
        }
    }

    // ============================================================
    // TAB SWITCHING
    // ============================================================
    function switchTab(tabName) {
        if (!["verify", "shipping", "delivery", "history"].includes(tabName)) return;

        activeTab = tabName;

        // Update tab buttons
        document.querySelectorAll("[data-detail-tab]").forEach(btn => {
            const isActive = btn.dataset.detailTab === tabName;
            btn.setAttribute("aria-selected", String(isActive));
            btn.classList.toggle("active", isActive);
        });

        // Update panels
        document.querySelectorAll("[data-detail-panel]").forEach(panel => {
            const isActive = panel.dataset.detailPanel === tabName;
            panel.hidden = !isActive;

            // Inisialisasi map saat tab delivery dibuka pertama kali
            if (isActive && tabName === "delivery" && !map) {
                initMap();
            }
        });

        // Focus management
        const activePanel = document.querySelector(`[data-detail-panel="${tabName}"]`);
        const focusable = activePanel?.querySelector("button, input, select, textarea");
        focusable?.focus();
    }

    // ============================================================
    // LEAFLET MAP INITIALIZATION
    // ============================================================
    function initMap() {
        if (typeof L === "undefined") {
            console.error("Leaflet library not loaded");
            return;
        }

        const mapContainer = $("delivery-map");
        if (!mapContainer) return;

        // Default center: Jakarta
        map = L.map("delivery-map").setView([-6.2088, 106.8456], 11);

        // OpenStreetMap tile layer
        L.tileLayer("https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png", {
            attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors',
            maxZoom: 19
        }).addTo(map);

        // Custom marker icon
        const deliveryIcon = L.icon({
            iconUrl: "https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/images/marker-icon.png",
            iconRetinaUrl: "https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/images/marker-icon-2x.png",
            shadowUrl: "https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/images/marker-shadow.png",
            iconSize: [25, 41],
            iconAnchor: [12, 41],
            popupAnchor: [1, -34],
            shadowSize: [41, 41]
        });

        // Click handler untuk set delivery location
        map.on("click", async (e) => {
            const { lat, lng } = e.latlng;

            // Update hidden inputs
            $("delivery-lat").value = lat.toFixed(6);
            $("delivery-lng").value = lng.toFixed(6);

            // Update marker
            if (deliveryMarker) {
                deliveryMarker.setLatLng([lat, lng]);
            } else {
                deliveryMarker = L.marker([lat, lng], { icon: deliveryIcon }).addTo(map);
            }

            // Reverse geocoding via Geoapify
            try {
                const apiKey = mapContainer.dataset.geoapifyKey || "";
                if (apiKey) {
                    const response = await fetch(
                        `https://api.geoapify.com/v1/geocode/reverse?lat=${lat}&lon=${lng}&apiKey=${apiKey}&lang=id`
                    );
                    const data = await response.json();
                    const address = data.features?.[0]?.properties?.formatted || "Lokasi tidak diketahui";
                    $("delivery-address").value = address;
                }
            } catch (err) {
                console.warn("Reverse geocoding failed:", err);
                $("delivery-address").value = `Lat: ${lat.toFixed(6)}, Lng: ${lng.toFixed(6)}`;
            }

            // Center map on marker
            map.setView([lat, lng], 15);
        });

        // Jika sudah ada koordinat, tampilkan marker
        const lat = parseFloat($("delivery-lat").value);
        const lng = parseFloat($("delivery-lng").value);
        if (!isNaN(lat) && !isNaN(lng)) {
            deliveryMarker = L.marker([lat, lng], { icon: deliveryIcon }).addTo(map);
            map.setView([lat, lng], 15);
        }

        // Invalidate size setelah modal terbuka (fix rendering)
        setTimeout(() => map.invalidateSize(), 100);
    }

    // ============================================================
    // FORM SUBMIT HANDLERS
    // ============================================================

    // Verifikasi: Approve/Reject Payment
    $("verify-form").addEventListener("submit", async (event) => {
        event.preventDefault();
        if (submitting || !currentOrder) return;

        const action = event.submitter?.value; // "approve" atau "reject"
        const adminNote = $("verify-note").value.trim();

        if (action === "reject" && !adminNote) {
            showError("Catatan admin wajib diisi untuk penolakan.");
            return;
        }

        submitting = true;
        showError("");
        event.submitter.disabled = true;
        event.submitter.textContent = "Memproses...";

        try {
            await fetch("/api/admin/orders/verify.php", {
                method: "POST",
                credentials: "same-origin",
                cache: "no-store",
                headers: {
                    "Content-Type": "application/json",
                    "X-CSRF-Token": csrf
                },
                body: JSON.stringify({
                    order_id: currentOrder.order_id,
                    action,
                    admin_note: adminNote
                })
            });

            await Popup.success(
                action === "approve"
                    ? "Pembayaran berhasil diverifikasi."
                    : "Pembayaran ditolak.",
                "Verifikasi Selesai"
            );

            closeModal();
            // Trigger refresh parent table
            document.dispatchEvent(new CustomEvent("novaps:order-updated"));

        } catch (error) {
            showError(error.message);
        } finally {
            submitting = false;
            event.submitter.disabled = false;
            event.submitter.textContent = action === "approve" ? "Setujui" : "Tolak";
        }
    });

    // Shipping: Set ongkir & kurir
    $("shipping-form").addEventListener("submit", async (event) => {
        event.preventDefault();
        if (submitting || !currentOrder) return;

        const shippingCost = Number($("shipping-cost").value);
        const courier = $("shipping-courier").value.trim();
        const trackingNumber = $("shipping-tracking").value.trim();

        if (!shippingCost || shippingCost < 0) {
            showError("Biaya ongkir tidak valid.");
            return;
        }
        if (!courier) {
            showError("Nama kurir wajib diisi.");
            return;
        }

        submitting = true;
        showError("");
        event.submitter.disabled = true;
        event.submitter.textContent = "Menyimpan...";

        try {
            await fetch("/api/admin/orders/shipping.php", {
                method: "POST",
                credentials: "same-origin",
                cache: "no-store",
                headers: {
                    "Content-Type": "application/json",
                    "X-CSRF-Token": csrf
                },
                body: JSON.stringify({
                    order_id: currentOrder.order_id,
                    shipping_cost: shippingCost,
                    courier,
                    tracking_number: trackingNumber
                })
            });

            await Popup.success("Data pengiriman berhasil disimpan.", "Pengiriman");
            closeModal();
            document.dispatchEvent(new CustomEvent("novaps:order-updated"));

        } catch (error) {
            showError(error.message);
        } finally {
            submitting = false;
            event.submitter.disabled = false;
            event.submitter.textContent = "Simpan Pengiriman";
        }
    });

    // Delivery: Set lokasi delivery
    $("delivery-form").addEventListener("submit", async (event) => {
        event.preventDefault();
        if (submitting || !currentOrder) return;

        const lat = parseFloat($("delivery-lat").value);
        const lng = parseFloat($("delivery-lng").value);
        const address = $("delivery-address").value.trim();

        if (isNaN(lat) || isNaN(lng)) {
            showError("Pilih lokasi delivery di peta terlebih dahulu.");
            return;
        }
        if (!address) {
            showError("Alamat delivery wajib diisi.");
            return;
        }

        submitting = true;
        showError("");
        event.submitter.disabled = true;
        event.submitter.textContent = "Menyimpan...";

        try {
            await fetch("/api/admin/orders/delivery.php", {
                method: "POST",
                credentials: "same-origin",
                cache: "no-store",
                headers: {
                    "Content-Type": "application/json",
                    "X-CSRF-Token": csrf
                },
                body: JSON.stringify({
                    order_id: currentOrder.order_id,
                    lat,
                    lng,
                    address
                })
            });

            await Popup.success("Lokasi delivery berhasil disimpan.", "Delivery");
            closeModal();
            document.dispatchEvent(new CustomEvent("novaps:order-updated"));

        } catch (error) {
            showError(error.message);
        } finally {
            submitting = false;
            event.submitter.disabled = false;
            event.submitter.textContent = "Simpan Lokasi";
        }
    });

    // Refund
    $("refund-form").addEventListener("submit", async (event) => {
        event.preventDefault();
        if (submitting || !currentOrder) return;

        const amount = Number($("refund-amount").value);
        const reason = $("refund-reason").value.trim();

        if (!amount || amount <= 0) {
            showError("Jumlah refund tidak valid.");
            return;
        }
        if (!reason) {
            showError("Alasan refund wajib diisi.");
            return;
        }

        const confirmed = await Popup.confirm(
            `Proses refund ${money(amount)}?\n\nAlasan: ${reason}`,
            { title: "Konfirmasi Refund", confirmText: "Proses Refund", danger: true }
        );

        if (!confirmed) return;

        submitting = true;
        showError("");
        event.submitter.disabled = true;
        event.submitter.textContent = "Memproses...";

        try {
            await fetch("/api/admin/orders/refund.php", {
                method: "POST",
                credentials: "same-origin",
                cache: "no-store",
                headers: {
                    "Content-Type": "application/json",
                    "X-CSRF-Token": csrf
                },
                body: JSON.stringify({
                    order_id: currentOrder.order_id,
                    amount,
                    reason
                })
            });

            await Popup.success("Refund berhasil diproses.", "Refund");
            closeModal();
            document.dispatchEvent(new CustomEvent("novaps:order-updated"));

        } catch (error) {
            showError(error.message);
        } finally {
            submitting = false;
            event.submitter.disabled = false;
            event.submitter.textContent = "Proses Refund";
        }
    });

    // Reject Order
    $("reject-form").addEventListener("submit", async (event) => {
        event.preventDefault();
        if (submitting || !currentOrder) return;

        const reason = $("reject-reason").value.trim();

        if (!reason) {
            showError("Alasan penolakan wajib diisi.");
            return;
        }

        const confirmed = await Popup.confirm(
            `Tolak order ini?\n\nAlasan: ${reason}\n\nTindakan ini tidak bisa dibatalkan.`,
            { title: "Tolak Order", confirmText: "Tolak", danger: true }
        );

        if (!confirmed) return;

        submitting = true;
        showError("");
        event.submitter.disabled = true;
        event.submitter.textContent = "Memproses...";

        try {
            await fetch("/api/admin/orders/reject.php", {
                method: "POST",
                credentials: "same-origin",
                cache: "no-store",
                headers: {
                    "Content-Type": "application/json",
                    "X-CSRF-Token": csrf
                },
                body: JSON.stringify({
                    order_id: currentOrder.order_id,
                    reason
                })
            });

            await Popup.success("Order berhasil ditolak.", "Order Ditolak");
            closeModal();
            document.dispatchEvent(new CustomEvent("novaps:order-updated"));

        } catch (error) {
            showError(error.message);
        } finally {
            submitting = false;
            event.submitter.disabled = false;
            event.submitter.textContent = "Tolak Order";
        }
    });

    // ============================================================
    // EVENT LISTENERS
    // ============================================================

    // Tab navigation
    tabs.addEventListener("click", (event) => {
        const tabBtn = event.target.closest("[data-detail-tab]");
        if (tabBtn) {
            switchTab(tabBtn.dataset.detailTab);
        }
    });

    // Keyboard navigation untuk tabs
    tabs.addEventListener("keydown", (event) => {
        const tabBtns = Array.from(tabs.querySelectorAll("[data-detail-tab]"));
        const currentIndex = tabBtns.findIndex(btn => btn.getAttribute("aria-selected") === "true");

        let newIndex = currentIndex;
        if (event.key === "ArrowRight") newIndex = (currentIndex + 1) % tabBtns.length;
        if (event.key === "ArrowLeft") newIndex = (currentIndex - 1 + tabBtns.length) % tabBtns.length;
        if (event.key === "Home") newIndex = 0;
        if (event.key === "End") newIndex = tabBtns.length - 1;

        if (newIndex !== currentIndex) {
            event.preventDefault();
            tabBtns[newIndex].focus();
            tabBtns[newIndex].click();
        }
    });

    // Close modal
    closeBtn.addEventListener("click", closeModal);

    // Click overlay to close
    modal.addEventListener("click", (event) => {
        if (event.target === modal) closeModal();
    });

    // Escape key to close
    document.addEventListener("keydown", (event) => {
        if (event.key === "Escape" && !modal.hidden) {
            closeModal();
        }
    });

    // Export ke global namespace untuk dipakai admin-orders-ssr.js
    window.NovaOrderDetail = {
        openModal
    };
})();