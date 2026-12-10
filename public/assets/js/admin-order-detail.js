/*
 * NovaPS - Shared Admin Order Detail
 * Digunakan oleh Dashboard dan Manage Orders.
 */

window.NovaOrderDetail = (() => {
  "use strict";

  const API = "/api/admin";

  const el = id => document.getElementById(id);

  const rupiah = value =>
    new Intl.NumberFormat("id-ID", {
      style: "currency",
      currency: "IDR",
      maximumFractionDigits: 0
    }).format(Number(value) || 0);

  function formatSchedule(value) {
    if (!value) return "—";

    const date = new Date(value);

    if (Number.isNaN(date.getTime())) {
        return "—";
    }

    return new Intl.DateTimeFormat("id-ID", {
        timeZone: "Asia/Jakarta",
        dateStyle: "medium",
        timeStyle: "short"
    }).format(date) + " WIB";
}

  let onChanged = async () => {};

  function setOnChanged(callback) {
    onChanged = typeof callback === "function"
      ? callback
      : async () => {};
  }

  async function getJSON(path) {
    const response = await fetch(`${API}/${path}`, {
      credentials: "same-origin",
      cache: "no-store"
    });

    if (response.status === 401 || response.status === 403) {
      location.replace("/admin/login.php");
      throw new Error("Sesi admin tidak valid.");
    }

    const result = await response.json();

    if (!response.ok || result.success !== true) {
      throw new Error(
        result.message || "Gagal mengambil data."
      );
    }

    return result;
  }

  const modal = el("orderModal");
  const modalBody = el("orderBody");
  const modalActions = el("orderActions");

  function addDetailRow(parent, label, value) {
    const row = document.createElement("p");
    row.className = "mb-2 text-sm text-slate-700";

    const name = document.createElement("strong");
    name.textContent = `${label}: `;

    row.append(name, document.createTextNode(String(value ?? "—")));
    parent.appendChild(row);
  }

  function normalizeWhatsAppNumber(phone) {
    let number = String(phone ?? "").replace(/[\s()+-]/g, "");

    if (number.startsWith("0")) {
      number = "62" + number.slice(1);
    } else if (number.startsWith("8")) {
      number = "62" + number;
    }

    if (!/^628\d{7,12}$/.test(number)) {
      return null;
    }

    return number;
  }

  function addPhoneRow(parent, phone) {
      const row = document.createElement("p");
      row.className = "mb-2 text-sm text-slate-700";

      const label = document.createElement("strong");
      label.textContent = "Telepon: ";

      row.append(
          label,
          document.createTextNode(String(phone || "—"))
      );

      const whatsappNumber = normalizeWhatsAppNumber(phone);

      if (whatsappNumber) {
          const link = document.createElement("a");

          link.href = `https://wa.me/${whatsappNumber}`;
          link.target = "_blank";
          link.rel = "noopener noreferrer";

          link.className =
              "text-green-600 font-medium underline underline-offset-2";

          link.textContent = "Chat WhatsApp";
          link.title = "Hubungi customer melalui WhatsApp";

          row.append(
              document.createTextNode(" · "),
              link
          );
      }

      parent.appendChild(row);
  }

  function createDocumentViewer({
    title,
    url,
    available
  }) {
    const section = document.createElement("section");
    section.className =
      "mt-4 rounded-lg border border-slate-200 p-3";

    const heading = document.createElement("h3");
    heading.className = "mb-2 font-semibold";
    heading.textContent = title;

    const status = document.createElement("p");
    status.className = "text-sm text-slate-500";

    section.append(heading, status);

    const ready = new Promise(resolve => {
      if (!available) {
        status.textContent = "Dokumen belum tersedia.";
        resolve(false);
        return;
      }

      status.textContent = "Memuat dokumen...";

      const image = document.createElement("img");

      image.className =
        "mt-2 max-h-[320px] w-full rounded-lg " +
        "border object-contain";

      image.alt = title;
      image.referrerPolicy = "no-referrer";

      image.addEventListener("load", () => {
        status.textContent =
          "Dokumen berhasil dimuat. Silakan periksa isinya.";
        resolve(true);
      }, { once: true });

      image.addEventListener("error", () => {
        status.textContent =
          "Dokumen gagal dimuat. Verifikasi tidak dapat dilakukan.";
        image.remove();
        resolve(false);
      }, { once: true });

      section.appendChild(image);
      image.src = url;
    });

    return { section, ready };
  }

  let deliveryMap = null;

  function destroyDeliveryMap() {
    if (deliveryMap) {
      deliveryMap.remove();
      deliveryMap = null;
    }
  }

  function renderShippingAction(booking) {
      if (
          booking.fulfillment_status !== "Confirmed" ||
          booking.payment?.status !== "Paid"
      ) {
          return;
      }

      const panel = document.createElement("div");

      panel.className =
          "mt-4 rounded-lg border border-slate-200 bg-slate-50 p-4";

      const heading = document.createElement("h3");

      heading.className =
          "mb-2 font-semibold text-slate-800";

      heading.textContent = "Shipping Schedule";

      const message = document.createElement("p");

      message.className =
          "mb-3 text-sm text-slate-600";

      const button = document.createElement("button");

      button.type = "button";

      button.className =
          "btn btn-indigo px-4 py-2 text-sm font-semibold";

      button.textContent = "Ship Order";

      const canShip = Boolean(
          booking.verification?.can_ship
      );

      button.disabled = !canShip;

      if (!canShip) {

          if (
              booking.shipping_available_at &&
              Date.now() < new Date(
                  booking.shipping_available_at
              ).getTime()
          ) {
              message.textContent =
                  "Pesanan dapat dikirim mulai " +
                  formatSchedule(
                      booking.shipping_available_at
                  ) +
                  ". Buka kembali detail pesanan saat jadwal tiba.";

          } else {
              message.textContent =
                  "Pesanan belum memenuhi persyaratan pengiriman.";
          }

      } else if (booking.scheduled_at) {

          message.textContent =
              "Jadwal pengiriman: " +
              formatSchedule(booking.scheduled_at) +
              ". Pastikan seluruh perangkat siap dikirim.";

      } else {

          message.textContent =
              "Pembayaran telah diverifikasi. " +
              "Pesanan dapat segera dikirim.";
      }

      button.addEventListener("click", async () => {
          if (button.disabled) return;

          const confirmed = await Popup.confirm(
              `Pastikan seluruh perangkat booking ` +
              `${booking.booking_code} siap dikirim kepada customer.`,
              {
                  title: "Ship Order?",
                  confirmText: "Ship Order",
                  cancelText: "Cancel"
              }
          );

          if (
              !confirmed ||
              button.disabled ||
              !button.isConnected ||
              !modal.hasAttribute("data-open")
          ) {
              return;
          }

          button.disabled = true;
          button.textContent = "Shipping...";

          try {
              await postAdmin("bookings/ship.php", {
                  booking_id: booking.booking_id,
                  shipping_confirmed: true
              });

              closeModal();

              await onChanged();

          } catch (error) {
              await Popup.error(
                  error.message,
                  "Shipping Failed"
              );

              button.disabled = false;
              button.textContent = "Ship Order";
          }
      });

      panel.append(
          heading,
          message,
          button
      );

      modalActions.appendChild(panel);
  }

  function renderDeliveryMap(booking) {
    destroyDeliveryMap();

    const latitude = booking.delivery_latitude;
    const longitude = booking.delivery_longitude;

    // Booking dengan alamat manual tidak memiliki pin.
    if (latitude === null || longitude === null) {
      addDetailRow(
        modalBody,
        "Titik lokasi",
        "Tidak ada pin peta. Gunakan alamat pengiriman."
      );
      return;
    }

    const lat = Number(latitude);
    const lng = Number(longitude);

    if (
      !Number.isFinite(lat) ||
      !Number.isFinite(lng) ||
      lat < -90 || lat > 90 ||
      lng < -180 || lng > 180
    ) {
      addDetailRow(
        modalBody,
        "Titik lokasi",
        "Koordinat tidak valid."
      );
      return;
    }

    const section = document.createElement("section");
    section.className = "mt-4";

    const heading = document.createElement("h3");
    heading.className = "mb-2 font-semibold";
    heading.textContent = "Titik Pengiriman Customer";

    const mapElement = document.createElement("div");
    mapElement.className = "admin-delivery-map";

    const coordinates = document.createElement("p");
    coordinates.className = "mt-2 text-xs text-slate-500";
    coordinates.textContent =
      `Latitude: ${lat.toFixed(7)}, Longitude: ${lng.toFixed(7)}`;

    const mapLink = document.createElement("a");
    mapLink.className =
      "mt-2 inline-block text-sm text-blue-600 underline";

    mapLink.href =
      `https://www.openstreetmap.org/` +
      `?mlat=${encodeURIComponent(lat)}` +
      `&mlon=${encodeURIComponent(lng)}` +
      `#map=17/${lat}/${lng}`;

    mapLink.target = "_blank";
    mapLink.rel = "noopener noreferrer";
    mapLink.textContent = "Buka lokasi di OpenStreetMap";

    section.append(heading, mapElement, coordinates, mapLink);
    modalBody.appendChild(section);

    if (typeof L === "undefined") {
      const message = document.createElement("p");
      message.textContent = "Peta gagal dimuat.";
      section.appendChild(message);
      return;
    }

    deliveryMap = L.map(mapElement, {
      scrollWheelZoom: false
    }).setView([lat, lng], 17);

    L.tileLayer(
      "https://tile.openstreetmap.org/{z}/{x}/{y}.png",
      {
        maxZoom: 19,
        attribution:
          '&copy; <a href="https://www.openstreetmap.org/copyright">' +
          'OpenStreetMap contributors</a>'
      }
    ).addTo(deliveryMap);

    L.marker([lat, lng])
      .addTo(deliveryMap)
      .bindPopup("Tujuan pengiriman NovaPS");

    // Modal harus terlihat sebelum Leaflet menghitung ukuran.
    requestAnimationFrame(() => {
      requestAnimationFrame(() => {
        deliveryMap?.invalidateSize();
      });
    });
  }

  async function postAdmin(path, payload) {
    const response = await fetch(`${API}/${path}`, {
      method: "POST",
      credentials: "same-origin",
      cache: "no-store",
      headers: {
        "Content-Type": "application/json"
      },
      body: JSON.stringify(payload)
    });

    if (response.status === 401 || response.status === 403) {
      location.replace("/admin/login.php");
      throw new Error("Sesi admin tidak valid");
    }

    const result = await response.json();

    if (!response.ok || result.success !== true) {
      throw new Error(result.message || "Tindakan admin gagal");
    }

    return result.data;
  }


function renderDeliveryAction(booking) {
    if (
        booking.fulfillment_status !== "Shipped" ||
        booking.payment?.status !== "Paid"
    ) {
        return;
    }

    if (!booking.verification?.can_deliver) {
        const message = document.createElement("p");

        message.className =
            "mt-3 rounded-lg bg-slate-50 p-3 text-sm text-slate-600";

        if (
            booking.scheduled_at &&
            Date.now() < new Date(booking.scheduled_at).getTime()
        ) {
            message.textContent =
                "Rental dapat diaktifkan mulai " +
                formatSchedule(booking.scheduled_at) +
                ". Buka kembali detail pesanan saat jadwal tiba.";
        } else {
            message.textContent =
                "Pesanan belum memenuhi persyaratan aktivasi rental.";
        }

        modalActions.appendChild(message);
        return;
    }

    const button = document.createElement("button");

    button.type = "button";

    button.className =
        "btn btn-indigo px-4 py-2 text-sm font-semibold";

    button.textContent = "Konfirmasi Perangkat Diterima";

    button.addEventListener("click", async () => {
        const confirmed = await Popup.confirm(
            `Pastikan perangkat booking ${booking.booking_code} ` +
            "sudah diterima customer. Lanjutkan?",
            {
                title: "Confirm Delivery",
                confirmText: "Confirm Delivery",
                cancelText: "Cancel"
            }
        );

        if (
            !confirmed ||
            button.disabled ||
            !button.isConnected ||
            !modal.hasAttribute("data-open")
        ) {
            return;
        }

        button.disabled = true;
        button.textContent = "Memproses...";

        try {
            await postAdmin("bookings/deliver.php", {
                booking_id: booking.booking_id,
                delivery_confirmed: true
            });

            closeModal();
            await onChanged();

        } catch (error) {
            await Popup.error(
                error.message,
                "Delivery Confirmation Failed"
            );

            button.disabled = false;
            button.textContent = "Konfirmasi Perangkat Diterima";
        }
    });

    modalActions.appendChild(button);
}

  async function openBooking(bookingId) {
    const result = await getJSON(
      `bookings/detail.php?booking_id=${encodeURIComponent(bookingId)}`
    );

    const booking = result.data;
    modalBody.replaceChildren();
    modalActions.replaceChildren();

    addDetailRow(modalBody, "Booking", booking.booking_code);

      addDetailRow(
      modalBody,
      "Booking Type",
      booking.scheduled_at
          ? "Pre-order"
          : "Rent Now"
      );

      addDetailRow(
          modalBody,
          "Scheduled Delivery",
          booking.scheduled_at
              ? formatSchedule(booking.scheduled_at)
              : "As soon as possible"
      );

    addDetailRow(
        modalBody,
        "Customer",
        booking.customer?.full_name
    );

    addPhoneRow(
        modalBody,
        booking.customer?.phone
    );

  const identityStatus =
      booking.customer?.identity_status || "Missing";

  const identityVerified =
      booking.verification?.identity_verified === true;

  const identityLabels = {
      Verified: "Verified",
      Pending: "Pending Verification",
      Rejected: "Rejected",
      Missing: "Not Uploaded"
  };

  addDetailRow(
      modalBody,
      "Identity Status",
      identityLabels[identityStatus] || "Unknown"
  );

  if (!identityVerified && booking.fulfillment_status === "Pending") {
      const notice = document.createElement("div");

      notice.className =
          "mb-3 rounded-lg border border-amber-200 " +
          "bg-amber-50 p-3 text-sm text-amber-800";

      const description = document.createElement("p");

      description.textContent =
          "Customer identity must be verified before " +
          "this order can be approved.";

      const link = document.createElement("a");

      link.href = "/admin/users.php";

      link.className =
          "mt-2 inline-block font-semibold underline";

      link.textContent = "Go to Manage Users";

      notice.append(description, link);

      modalBody.appendChild(notice);
  }

    addDetailRow(
        modalBody,
        "Alamat pengiriman",
        booking.address_snapshot
    );
    
    if (booking.additional_notes) {
      addDetailRow(
        modalBody,
        "Additional Notes",
        booking.additional_notes
      );
    }
  
    renderDeliveryMap(booking);

    if (booking.delivery_distance_meters != null) {
        addDetailRow(
            modalBody,
            "Estimasi Jarak",
            `${(
                Number(booking.delivery_distance_meters) / 1000
            ).toFixed(2)} km`
        );
    }

    if (booking.delivery_duration_seconds != null) {
        const travelMinutes = Math.ceil(
            Number(booking.delivery_duration_seconds) / 60
        );

        addDetailRow(
            modalBody,
            "Estimasi Perjalanan",
            `~${travelMinutes} menit`
        );
    }

    addDetailRow(
      modalBody,
      "Pembayaran",
      `${booking.payment?.method} / ${booking.payment?.status}`
    );
    addDetailRow(
      modalBody,
      "Pengiriman",
      booking.fulfillment_status
    );

    if (booking.shipped_at) {
    addDetailRow(
        modalBody,
        "Dispatched At",
        formatSchedule(booking.shipped_at)
      );
    }

    if (booking.completed_at) {
        addDetailRow(
            modalBody,
            "Delivered At",
            formatSchedule(booking.completed_at)
        );
    }
    
    addDetailRow(
        modalBody,
        "Subtotal Rental",
        rupiah(booking.rental_subtotal)
    );

    addDetailRow(
        modalBody,
        "Ongkos Kirim",
        rupiah(booking.shipping_cost)
    );

    addDetailRow(
        modalBody,
        "Total Pembayaran",
        rupiah(booking.total_cost)
    );

    if (booking.cancel_reason) {
      addDetailRow(
        modalBody,
        "Alasan Penolakan / Pembatalan",
        booking.cancel_reason
      );
    }

    const heading = document.createElement("h3");
    heading.className = "mt-4 mb-2 font-semibold";
    heading.textContent = "Perangkat";
    modalBody.appendChild(heading);

    for (const item of booking.items || []) {
      addDetailRow(
        modalBody,
        item.device_name,
        `${item.duration_days} hari - ` +
        `${item.rental_status} - ${rupiah(item.total_cost)}`
      );
    }

    // Bukti pembayaran, hanya wajib untuk QRIS.
    const isQRIS = booking.payment?.method === "QRIS";

    const paymentDocument = isQRIS
      ? createDocumentViewer({
          title: "Bukti Pembayaran QRIS",
          url:
            `${API}/bookings/payment-proof.php` +
            `?booking_id=${encodeURIComponent(booking.booking_id)}`,
          available: Boolean(booking.payment?.proof_uploaded)
        })
      : {
          section: document.createElement("div"),
          ready: Promise.resolve(true)
        };

    if (isQRIS) {
      modalBody.appendChild(paymentDocument.section);
    } else {
      addDetailRow(
        modalBody,
        "Pembayaran Cash",
        "Admin wajib memastikan pembayaran telah diterima."
      );
    }

    renderVerificationAction(
        booking,
        paymentDocument
    );

    renderShippingAction(booking);
    renderDeliveryAction(booking);
    renderRejectAction(booking);
    renderRefundAction(booking);

    // Pada tahap ini modal masih read-only.
    // Verifikasi dan deliver disambungkan setelah UI diuji.
    modal.setAttribute("data-open", "");
    modal.setAttribute("aria-hidden", "false");
  }


function renderRefundAction(booking) {
    if (!booking.verification?.can_manage_refund) {
        return;
    }

    const payment = booking.payment;
    const refundStatus = payment.refund_status;

    const labels = {
        UnderReview: "Under Review",
        NotRequired: "Not Required",
        Pending: "Pending Refund",
        Refunded: "Refunded"
    };

    const panel = document.createElement("section");

    panel.className =
        "mt-4 w-full space-y-3 rounded-lg " +
        "border border-slate-200 p-4";

    const heading = document.createElement("h3");
    heading.className = "font-semibold";
    heading.textContent = "Refund Management";

    panel.appendChild(heading);

    addDetailRow(
        panel,
        "Refund Status",
        labels[refundStatus] || "Unknown"
    );

    if (payment.refund_amount !== null) {
        addDetailRow(
            panel,
            "Refund Amount",
            rupiah(payment.refund_amount)
        );
    }

    if (payment.refund_received_at) {
        addDetailRow(
            panel,
            "Payment Received At",
            formatSchedule(payment.refund_received_at)
        );
    }

    if (payment.refunded_at) {
        addDetailRow(
            panel,
            "Refunded At",
            formatSchedule(payment.refunded_at)
        );
    }

    if (payment.refunded_by) {
        addDetailRow(
            panel,
            "Refunded By (User ID)",
            payment.refunded_by
        );
    }

    if (payment.refund_note) {
        addDetailRow(
            panel,
            "Refund Note",
            payment.refund_note
        );
    }

    modalActions.appendChild(panel);

    if (refundStatus === "Refunded") {
        return;
    }

    function makeField(labelText, input) {
        const label = document.createElement("label");
        label.className = "block space-y-1 text-sm";

        const title = document.createElement("span");
        title.textContent = labelText;

        label.append(title, input);
        panel.appendChild(label);
    }

    const amount = document.createElement("input");
    amount.type = "number";
    amount.min = "1";
    amount.max = "9999999999";
    amount.step = "1";
    amount.className = "field-input";
    amount.placeholder = "Actual received amount";

    const receivedAt = document.createElement("input");
    receivedAt.type = "datetime-local";
    receivedAt.className = "field-input";

    if (refundStatus === "UnderReview") {
        makeField("Actual Payment Received (IDR)", amount);

        makeField(
            "Payment Received At (WIB)",
            receivedAt
        );
    }

    const note = document.createElement("textarea");

    note.className =
        "w-full rounded-lg border border-slate-300 p-3 text-sm";

    note.rows = 3;
    note.maxLength = 255;
    note.placeholder =
        "Enter a refund update for the customer...";

    makeField("Note to Customer", note);

    const noteHint = document.createElement("p");

    noteHint.className =
        "text-xs text-slate-500";

    noteHint.textContent =
        "This note will be visible to the customer. " +
        "Do not include sensitive banking information.";

    panel.appendChild(noteHint);

    const buttons = document.createElement("div");

    buttons.className =
        "flex flex-wrap justify-end gap-2";

    const errorMessage = document.createElement("p");
    errorMessage.className = "text-sm text-red-600";
    errorMessage.setAttribute("role", "alert");

    let submitting = false;

    async function submit(action) {
        if (submitting) return;

        const trimmedNote = note.value.trim();

        if (
            trimmedNote.length < 5 ||
            trimmedNote.length > 255
        ) {
            errorMessage.textContent =
                "Catatan wajib diisi dengan 5–255 karakter.";
            return;
        }

        const payload = {
            booking_id: booking.booking_id,
            action,
            note: trimmedNote
        };

        if (action === "confirm_received") {

            if (
                !/^[1-9][0-9]{0,9}$/.test(amount.value) ||
                !receivedAt.value
            ) {
                errorMessage.textContent =
                    "Lengkapi nominal dan waktu penerimaan dana.";
                return;
            }

            payload.amount = amount.value;
            payload.received_at = receivedAt.value;
        }

        const prompts = {
            confirm_received:
                "Pastikan nominal dana sudah diperiksa melalui riwayat transaksi.",

            not_required:
                "Pastikan tidak ada pembayaran yang perlu dikembalikan.",

            reopen:
                "Buka kembali pemeriksaan pembayaran?",

            mark_refunded:
                `Konfirmasi dana ${rupiah(payment.refund_amount)} ` +
                "sudah benar-benar dikembalikan kepada customer?"
        };

        const confirmed = await Popup.confirm(
            prompts[action],
            {
                title: "Confirm Refund Action",
                confirmText: "Confirm",
                cancelText: "Cancel"
            }
        );

        if (
            !confirmed ||
            submitting ||
            !panel.isConnected ||
            !modal.hasAttribute("data-open")
        ) {
            return;
        }

        if (action === "mark_refunded") {
            payload.refund_confirmed = true;
        }

        submitting = true;
        errorMessage.textContent = "";

        panel.querySelectorAll("button, input, textarea")
            .forEach(element => {
                element.disabled = true;
            });

        try {
            await postAdmin(
                "bookings/refund.php",
                payload
            );

            if (panel.isConnected) {
                closeModal();
            }

            await onChanged();

        } catch (error) {
            errorMessage.textContent = error.message;

        } finally {
            submitting = false;

            panel.querySelectorAll("button, input, textarea")
                .forEach(element => {
                    element.disabled = false;
                });
        }
    }

    function addButton(label, action, secondary = false) {
        const button = document.createElement("button");

          button.type = "button";

          button.className = secondary
              ? "btn border border-slate-300 bg-white px-4 py-2 text-sm"
              : "btn btn-indigo px-4 py-2 text-sm";

          button.textContent = label;

          button.addEventListener(
              "click",
              () => submit(action)
          );

          buttons.appendChild(button);
      }

      if (refundStatus === "UnderReview") {

          addButton(
              "No Payment Received",
              "not_required",
              true
          );

          addButton(
              "Confirm Payment Received",
              "confirm_received"
          );

      } else if (refundStatus === "Pending") {

          addButton(
              "Mark as Refunded",
              "mark_refunded"
          );

      } else if (refundStatus === "NotRequired") {

          addButton(
              "Reopen Review",
              "reopen"
          );
      }

      panel.append(errorMessage, buttons);
  }

  function renderRejectAction(booking) {
    const rejectBox = document.getElementById("rejectBox");
    const rejectReason = document.getElementById("rejectReason");
    const rejectError = document.getElementById("rejectError");
    const confirmReject = document.getElementById("confirmReject");

    if (!rejectBox || !rejectReason || !rejectError || !confirmReject) {
      return;
    }

    rejectBox.hidden = true;
    rejectReason.value = "";
    rejectError.textContent = "";

    confirmReject.disabled = false;
    confirmReject.textContent = "Confirm Reject";
    confirmReject.onclick = null;

    if (!booking.verification?.can_reject) return;

    const rejectButton = document.createElement("button");

    rejectButton.type = "button";
    rejectButton.className = "btn bg-red-600 px-4 py-2 text-sm font-semibold text-white";
    rejectButton.textContent = "Reject";

    rejectButton.addEventListener("click", () => {
      rejectBox.hidden = false;
      rejectReason.focus();
    });

    confirmReject.onclick = async function rejectHandler() {
      const reason = rejectReason.value.trim();

      if (reason.length < 5 || reason.length > 200) {
        rejectError.textContent = "Alasan penolakan harus 5 sampai 200 karakter";
        return;
      }

      const confirmed = await Popup.confirm(
        `Tolak booking ${booking.booking_code}?\n\n` +
        `Alasan ${reason}\n\n` +
        "Tindakan ini akan membatalkan rental",
        {
          title: "Reject Booking?",
          confirmText: "Reject Booking",
          cancelText: "Cancel",
          danger: true
        }
      );

      if (!confirmed || confirmReject.disabled || !modal.hasAttribute("data-open") 
        || confirmReject.onclick !== rejectHandler || rejectReason.value.trim() !== reason) {
        return;
      }

      confirmReject.disabled = true;
      confirmReject.textContent = "Rejecting...";
      rejectError.textContent = "";

      try {
        await postAdmin("bookings/reject.php", {
          booking_id: booking.booking_id,
          reason
        });

        closeModal();
        await onChanged();

      } catch (error) {
        rejectError.textContent = error.message;
        confirmReject.disabled = false;
        confirmReject.textContent = "Confirm Reject";
      }
    };

    modalActions.appendChild(rejectButton);
  }


  function renderVerificationAction(booking, paymentDocument) {
      if (!booking.verification?.can_verify) return;

      const panel = document.createElement("div");

      panel.className =
          "mt-4 w-full rounded-lg border border-slate-200 p-3";

      const heading = document.createElement("h3");

      heading.className = "mb-3 font-semibold";
      heading.textContent = "Payment Verification";

      const identity = document.createElement("p");

      identity.className =
          "mb-3 rounded-md bg-green-50 px-3 py-2 " +
          "text-sm font-medium text-green-700";

      identity.textContent = "Identity Verified";

      const paymentLabel = document.createElement("label");

      paymentLabel.className =
          "mb-3 flex cursor-pointer items-start gap-2 text-sm";

      const paymentCheckbox = document.createElement("input");

      paymentCheckbox.type = "checkbox";
      paymentCheckbox.className = "mt-1";
      paymentCheckbox.disabled = true;

      const paymentText = document.createElement("span");

      paymentText.textContent =
          booking.payment.method === "QRIS"
              ? "Saya sudah memastikan pembayaran QRIS telah diterima dan nominalnya sesuai."
              : "Saya sudah menerima dan memeriksa pembayaran Cash.";

      paymentLabel.append(
          paymentCheckbox,
          paymentText
      );

      const status = document.createElement("p");

      status.className = "mb-3 text-xs text-slate-500";

      status.textContent =
          "Menunggu bukti pembayaran...";

      const button = document.createElement("button");

      button.type = "button";

      button.className =
          "btn btn-indigo px-4 py-2 text-sm font-semibold";

      button.textContent = "Verify Payment";
      button.disabled = true;

      let paymentReady = false;
      let submitting = false;

      function updateButton() {
          paymentCheckbox.disabled =
              !paymentReady || submitting;

          button.disabled =
              !paymentReady ||
              submitting ||
              !paymentCheckbox.checked;
      }

      paymentCheckbox.addEventListener(
          "change",
          updateButton
      );

      paymentDocument.ready
          .then(ready => {
              paymentReady = Boolean(ready);

              status.textContent = paymentReady
                  ? "Pastikan pembayaran telah diterima sebelum mengonfirmasi."
                  : "Bukti pembayaran tidak tersedia.";

              updateButton();
          })
          .catch(() => {
              paymentReady = false;

              status.textContent =
                  "Gagal memuat bukti pembayaran.";

              updateButton();
          });

      button.addEventListener("click", async () => {
          if (
              !paymentReady ||
              !paymentCheckbox.checked ||
              submitting
          ) {
              return;
          }

          const confirmed = await Popup.confirm(
              `Setujui pembayaran booking ${booking.booking_code}?`,
              {
                  title: "Verify Payment?",
                  confirmText: "Verify Payment",
                  cancelText: "Cancel"
              }
          );

          if (
              !confirmed ||
              !paymentReady ||
              !paymentCheckbox.checked ||
              submitting ||
              !button.isConnected ||
              !modal.hasAttribute("data-open")
          ) {
              return;
          }

          submitting = true;

          button.textContent = "Verifying...";

          updateButton();

          try {
              await postAdmin(
                  "bookings/verify.php",
                  {
                      booking_id: booking.booking_id,
                      payment_confirmed: true
                  }
              );

              closeModal();

              await onChanged();

          } catch (error) {
              status.textContent = error.message;

              submitting = false;

              button.textContent = "Verify Payment";

              updateButton();
          }
      });

      panel.append(
          heading,
          identity,
          paymentLabel,
          status,
          button
      );

      modalActions.appendChild(panel);
  }

  function closeModal() {
    destroyDeliveryMap();

    const rejectBox = document.getElementById("rejectBox");

    if (rejectBox) {
      rejectBox.hidden = true;
    }

    modal?.removeAttribute("data-open");
    modal?.setAttribute("aria-hidden", "true");
  }

  document.addEventListener("keydown", event => {
    if (
      event.key === "Escape" &&
      modal?.hasAttribute("data-open")
    ) {
      closeModal();
    }
  });

  modal?.querySelector("[data-close]")?.addEventListener("click", closeModal);

  modal?.addEventListener("click", event => {
    if (event.target === modal) {
        closeModal();
    }
  });

  return {
    open: openBooking,
    close: closeModal,
    setOnChanged
  };
})();
