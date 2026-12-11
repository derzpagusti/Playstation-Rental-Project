
/*
 * NovaPS - Order Form
 * Integrasi frontend lokal dengan backend PHP.
 */
(function () {
  const API_BASE = "/api";

  const form = document.getElementById("order-form");
  const checkout = document.getElementById("checkout");
  const hint = document.getElementById("checkout-hint");
  const formError = document.getElementById("form-error");
  const summary = document.getElementById("summary");
  const summaryRows = document.getElementById("summary-rows");
  const summaryEmpty = document.getElementById("summary-empty");
  const summaryCount = document.getElementById("summary-count");
  const summarySubtotal = document.getElementById("summary-subtotal");
  const summaryTotal = document.getElementById("summary-total");
  const summaryPaymentMethod = document.getElementById("summary-payment-method");
  const paymentInstructions = document.getElementById("payment-instructions");
  const deliveryAddress = document.getElementById("address");
  const deliveryLandmark = document.getElementById("landmark");
  const deliveryLatitude = document.getElementById("delivery-latitude");
  const deliveryLongitude = document.getElementById("delivery-longitude");

  if (!form) return;

  // Informasi customer hanya untuk tampilan.
  // Backend mengambil data customer dari session PHP.

  const initialData = JSON.parse(
    document.getElementById("initial-order-data").textContent
  );

  const customer = initialData.customer;

  const shippingEnabled =
    initialData.shipping_enabled === true;

  const summaryShippingCost =
      document.getElementById(
          "summary-shipping-cost"
      );

  const summaryTotalHint =
      document.getElementById(
          "summary-total-hint"
      );

  let deliveryQuote = null;

  function showMessage(message) {
    formError.textContent = message;
    formError.style.whiteSpace = "pre-line";
  }

  async function getAPI(path) {
    const response = await fetch(`${API_BASE}/${path}`, {
      credentials: "same-origin",
      cache: "no-store"
    });

    const result = await response.json();

    if (!response.ok || result.success !== true) {
      throw new Error(result.message || "Gagal mengambil data.");
    }

    return result.data;
  }

  async function postAPI(path, body) {
    const response = await fetch(`${API_BASE}/${path}`, {
      method: "POST",
      credentials: "same-origin",
      headers: {
        "Content-Type": "application/json"
      },
      body: JSON.stringify(body)
    });

    const result = await response.json();

    if (!response.ok || result.success !== true) {
        const error = new Error(
            result.message || "Checkout gagal."
        );

        error.code = result.code || null;

        error.data = result.data || null;

        throw error;
    }

    return result.data;
  }

  /* =========================================
     Rental Shopping Cart
     ========================================= */

  // Mengikuti validasi backend create.php.
  const MAX_DAYS = 7;

  const $ = id => document.getElementById(id);

  const consoleCards = Array.from(
    form.querySelectorAll("[data-console]")
  );

  const selectedConsoleEl = $("selected-console");
  const quantityInput = $("rental-quantity");
  const quantityMinus = $("quantity-minus");
  const quantityPlus = $("quantity-plus");

  const durationInput = $("rental-duration");
  const configHint = $("rental-config-hint");
  const subtotalEl = $("rental-subtotal");
  const addButton = $("add-to-order");

  const cartEl = $("rental-cart");
  const cartEmpty = $("cart-empty");
  const cartCount = $("cart-count");
  const cartTotal = $("cart-total");
  const cartTotalWrap = $("cart-total-wrap");

  const scheduledDate = $("scheduled-date");
  const scheduledTime = $("scheduled-time");

  const scheduleTimeField = $("schedule-time-field");
  const scheduleMode = $("schedule-mode");
  const scheduleHint = $("schedule-hint");

  const cartSchedule = $("cart-schedule");
  const summarySchedule = $("summary-schedule");
    
  const cart = [];

  let cartScheduleDate = null;
  let cartScheduledAt = null;

  let selectedConsole = "";
  let quantity = 1;
  let submitting = false;

  let loadingAvailability = false;
  let availabilityRequest = 0;
  let availabilityFailed = false;

  const inventory = {
    ps3: [],
    ps4: []
  };


  /* =========================================
     Formatting
     ========================================= */

  function money(value) {
    return new Intl.NumberFormat("id-ID", {
      style: "currency",
      currency: "IDR",
      maximumFractionDigits: 0
    }).format(Number(value) || 0);
  }

  function consoleName(category) {
    return category === "ps3"
      ? "PlayStation 3"
      : "PlayStation 4";
  }

  function getCurrentWIB() {
    const parts = new Intl.DateTimeFormat("en-GB", {
      timeZone: "Asia/Jakarta",
      year: "numeric",
      month: "2-digit",
      day: "2-digit",
      hour: "2-digit",
      minute: "2-digit",
      second: "2-digit",
      hourCycle: "h23"
    }).formatToParts(new Date());

    const values = Object.fromEntries(
      parts.map(part => [part.type, part.value])
    );

    return (
      `${values.year}-${values.month}-${values.day}` +
      `T${values.hour}:${values.minute}:${values.second}`
    );
  }



/* =========================================
   Rental Schedule
   ========================================= */

function getTodayWIB() {
    return getCurrentWIB().slice(0, 10);
}

function isDateValid() {
    const date = scheduledDate.value;
    const today = getTodayWIB();

    return (
        Boolean(date) &&
        scheduledDate.validity.valid &&
        date >= today &&
        date >= scheduledDate.min &&
        date <= scheduledDate.max
    );
}

function isPreOrder() {
    return (
        isDateValid() &&
        scheduledDate.value > getTodayWIB()
    );
}

function getScheduledAt() {
    if (!isPreOrder()) return null;

    const date = scheduledDate.value;
    const time = scheduledTime.value;

    const validTime =
        Boolean(time) &&
        Array.from(scheduledTime.options).some(
            option => option.value === time
        );

    if (!validTime) {
        return null;
    }

    return `${date}T${time}:00`;
}

function isScheduleReady() {
    if (cart.length > 0 && (cartScheduleDate !== scheduledDate.value || cartScheduledAt !== getScheduledAt())) {
      return false;
    }

    if (!isDateValid()) {
        return false;
    }

    return !isPreOrder() ||
        getScheduledAt() !== null;
}

function getRentalStartTime() {
    if (!isScheduleReady()) {
        return null;
    }

    return isPreOrder()
        ? getScheduledAt()
        : getCurrentWIB();
}


/* =========================================
   Schedule Formatting
   ========================================= */

function formatRentalSchedule() {
    if (!isDateValid()) {
        return "Select a valid delivery date";
    }

    if (!isPreOrder()) {
        return "Rent Now — ASAP";
    }

    const schedule = getScheduledAt();

    if (!schedule) {
        return "Select delivery time";
    }

    const date = new Date(`${schedule}+07:00`);

    return new Intl.DateTimeFormat("en-GB", {
        timeZone: "Asia/Jakarta",
        day: "numeric",
        month: "short",
        year: "numeric",
        hour: "2-digit",
        minute: "2-digit",
        hourCycle: "h23"
    }).format(date) + " WIB";
}

/* =========================================
   Schedule Rendering
   ========================================= */

function renderRentalSchedule() {
    const dateValid = isDateValid();
    const preOrder = isPreOrder();

    const locked =
        submitting || cart.length > 0;

    scheduledDate.disabled = locked;

    // Delivery time is only needed
    // for future-date reservations.
    scheduleTimeField.hidden = !preOrder;

    scheduledTime.disabled =
        !preOrder || locked;

    scheduledTime.required = preOrder;

    if (!dateValid) {

        scheduleMode.textContent =
            "Select Date";

        scheduleMode.dataset.mode =
            "invalid";

    } else if (preOrder) {

        scheduleMode.textContent =
            "Pre-order";

        scheduleMode.dataset.mode =
            "scheduled";

    } else {

        scheduleMode.textContent =
            "Rent Now";

        scheduleMode.dataset.mode =
            "now";
    }

    // Inform the customer about the current schedule.
    if (!dateValid) {
        scheduleHint.textContent =
            "Select a valid delivery date. " +
            "Reload the page if the date has expired.";

    } else if (cart.length > 0 && !isScheduleReady()) {
      scheduleHint.textContent =
          "Your rental schedule has changed or expired. " +
          "Remove all rental units and select a new schedule.";
          
    }else if (cart.length > 0) {
        scheduleHint.textContent =
            "Remove all rental units to change your schedule.";

    } else if (preOrder && !getScheduledAt()) {
        scheduleHint.textContent =
            "Select your preferred delivery time.";

    } else if (preOrder) {
        scheduleHint.textContent =
            "Availability is checked for your selected schedule. " +
            "QRIS payment is required.";

    } else {
        scheduleHint.textContent =
            "Same-day rental. Your order will be delivered " +
            "as soon as possible.";
    }

    const label = formatRentalSchedule();

    cartSchedule.textContent = label;
    summarySchedule.textContent = label;
}


/* =========================================
   Schedule Change
   ========================================= */

function handleScheduleChange() {
    if (submitting || cart.length > 0) {
        return;
    }

    quantity = 1;

    if (isPreOrder()) {

        // Pre-orders only support QRIS.
        const qrisInput = form.querySelector(
            'input[name="payment_method"][value="QRIS"]'
        );

        if (qrisInput) {
            qrisInput.checked = true;
        }

    } else {

        // Clear an unused scheduled delivery time.
        scheduledTime.value = "";
    }

    showMessage("");

    updateAvailability();
}


  function getDuration() {
    return Number(durationInput.value);
  }

  function getTotal() {
    return cart.reduce(
      (sum, item) => sum + item.price * item.days,
      0
    );
  }

  /* =========================================
     Available Inventory
     ========================================= */

  async function fetchAvailable(category, days, startTime) {
    const params = new URLSearchParams({
      start_time: startTime,
      duration_days: String(days),
      category: category.toUpperCase()
    });

    const devices = await getAPI(
      `devices/available.php?${params.toString()}`
    );

    return devices
      .map(device => ({
        device_id: Number(device.device_id),
        price: Number(device.price_per_day),
        category
      }))
      .filter(device =>
        Number.isInteger(device.device_id) &&
        device.device_id > 0 &&
        Number.isFinite(device.price) &&
        device.price > 0
      )
      .sort((a, b) =>
        a.price - b.price ||
        a.device_id - b.device_id
      );
  }

  function availableUnits(category) {
    const usedIds = new Set(
      cart.map(item => item.device_id)
    );

    return inventory[category].filter(
      device => !usedIds.has(device.device_id)
    );
  }

  function maximumQuantity() {
      if (!selectedConsole) return 0;

      return availableUnits(selectedConsole).length;
  }

  function selectedDevices() {
    if (!selectedConsole) return [];

    return availableUnits(selectedConsole)
      .slice(0, quantity);
  }


  /* =========================================
     Console Cards
     ========================================= */

  function renderConsoleCards() {
    consoleCards.forEach(card => {
      const category = card.dataset.console;

      const priceEl = card.querySelector("[data-price]");
      const stockEl = card.querySelector("[data-stock]");

      const available = availableUnits(category);
      const count = available.length;

      card.setAttribute(
        "aria-pressed",
        String(category === selectedConsole)
      );

      card.disabled = submitting;

      if (priceEl) {
        priceEl.textContent = count > 0
          ? money(available[0].price)
          : "—";
      }

      if (!stockEl) return;

      if (!isScheduleReady()) {
        stockEl.textContent = "Select schedule";
        stockEl.dataset.state = "loading";

      } else if (loadingAvailability) {
        stockEl.textContent = "Checking...";

      } else if (count === 0) {
        stockEl.textContent = "Out of stock";
        stockEl.dataset.state = "empty";

      } else {
        stockEl.textContent = `${count} available`;

        stockEl.dataset.state = count <= 5
          ? "low"
          : "available";
      }
    });
  }

  consoleCards.forEach(card => {
    card.addEventListener("click", () => {
      if (submitting) return;

      selectedConsole = card.dataset.console;
      quantity = 1;

      refresh();
    });
  });


  /* =========================================
     Rental Configuration
     ========================================= */

  function renderConfiguration() {
    const maxQuantity = maximumQuantity();
    const days = getDuration();

    if (
        !loadingAvailability &&
        !availabilityFailed &&
        isScheduleReady() &&
        maxQuantity > 0
    ) {
        quantity = Math.min(
            Math.max(1, quantity),
            maxQuantity
        );
    }

    quantityInput.value = String(quantity);

    selectedConsoleEl.textContent = selectedConsole
      ? consoleName(selectedConsole)
      : "Select a console to continue";

    const ready =
      Boolean(selectedConsole) &&
      isScheduleReady() &&
      !loadingAvailability &&
      !availabilityFailed &&
      !submitting &&
      maxQuantity > 0;

    quantityMinus.disabled = !ready || quantity <= 1;

    quantityPlus.disabled =
      !ready || quantity >= maxQuantity;

    durationInput.disabled = submitting;

    const devices = selectedDevices();

    const validDuration =
      Number.isInteger(days) &&
      days >= 1 &&
      days <= MAX_DAYS;

    const canAdd =
      ready &&
      validDuration &&
      devices.length === quantity;

    const subtotal = canAdd
      ? devices.reduce(
          (sum, device) => sum + device.price * days,
          0
        )
      : 0;

    subtotalEl.textContent = money(subtotal);

    addButton.disabled = !canAdd;

    if (!isScheduleReady()) {
      configHint.textContent = "Select your delivery date and time first.";

    } else if (loadingAvailability) {
      configHint.textContent =
        "Checking available units...";

    } else if (availabilityFailed) {
      configHint.textContent =
        "Unable to check stock. Please try again.";

    } else if (maxQuantity === 0) {
      configHint.textContent =
        "No units are available for this rental duration.";

    } else {
      configHint.textContent =
        `${maxQuantity} ${maxQuantity === 1 ? "unit" : "units"} available to add`;
    }
  }

  quantityMinus.addEventListener("click", () => {
    if (submitting || quantityMinus.disabled) return;

    quantity = Math.max(1, quantity - 1);

    renderConfiguration();
  });

  quantityPlus.addEventListener("click", () => {
    if (submitting || quantityPlus.disabled) return;

    quantity = Math.min(
      quantity + 1,
      maximumQuantity()
    );

    renderConfiguration();
  });

  durationInput.addEventListener("change", () => {
    if (submitting) return;

    updateAvailability();
  });

  scheduledDate.addEventListener("change", handleScheduleChange);

  scheduledTime.addEventListener("change", handleScheduleChange);


  /* =========================================
     Add to Cart
     ========================================= */
  addButton.addEventListener("click", () => {
      if (
          submitting ||
          addButton.disabled ||
          loadingAvailability ||
          !isScheduleReady() ||
          availabilityFailed
      ) {
          return;
      }

      const days = getDuration();
      const devices = selectedDevices();

      if (
          !Number.isInteger(days) ||
          days < 1 ||
          days > MAX_DAYS ||
          quantity < 1 ||
          devices.length !== quantity
      ) {
          return;
      }

      // Save the schedule when adding the first unit.
      if (cart.length === 0) {
          cartScheduleDate = scheduledDate.value;
          cartScheduledAt = getScheduledAt();
      }

      for (const device of devices) {
          cart.push({
              device_id: device.device_id,
              unit: selectedConsole,
              days,
              price: device.price
          });
      }

      quantity = 1;

      showMessage("");

      renderCart();
      refresh();
  });


    function groupCartItems() {
      const groups = new Map();

      for (const item of cart) {
          const key = JSON.stringify([
              item.unit,
              item.days,
              item.price
          ]);

          if (!groups.has(key)) {
              groups.set(key, {
                  unit: item.unit,
                  days: item.days,
                  price: item.price,
                  quantity: 0,
                  deviceIds: [],
                  total: 0
              });
          }

          const group = groups.get(key);

          group.quantity++;
          group.deviceIds.push(item.device_id);
          group.total += item.price * item.days;
      }

      return Array.from(groups.values());
  }

  /* =========================================
     Render Cart
     ========================================= */
  function createCartItem(item) {
      const row = document.createElement("div");
      row.className = "novaps-cart-item";

      const icon = document.createElement("div");
      icon.className = "novaps-cart-icon";
      icon.textContent = item.unit.toUpperCase();

      const details = document.createElement("div");
      details.className = "novaps-cart-details";

      const header = document.createElement("div");
      header.className =
          "flex items-start justify-between gap-3";

      const name = document.createElement("strong");
      name.textContent = consoleName(item.unit);

      const quantityBadge = document.createElement("span");
      quantityBadge.className =
          "inline-flex items-center rounded-full " +
          "bg-indigo-50 px-2.5 py-1 text-xs " +
          "font-semibold text-indigo-700 whitespace-nowrap";

      quantityBadge.textContent =
          `${item.quantity} ${item.quantity === 1 ? "unit" : "units"}`;

      header.append(name, quantityBadge);

      const duration = document.createElement("p");
      duration.textContent =
          `${item.days} ${item.days === 1 ? "day" : "days"}`;

      const dailyPrice = document.createElement("p");
      dailyPrice.textContent =
          `${money(item.price)}/unit/day`;

      details.append(
          header,
          duration,
          dailyPrice
      );

      const price = document.createElement("strong");

      price.className = "novaps-cart-price";
      price.textContent = money(item.total);

      const remove = document.createElement("button");

      remove.type = "button";
      remove.className = "novaps-cart-remove";
      remove.disabled = submitting;

      remove.setAttribute(
          "aria-label",
          `Remove all ${item.quantity} ${consoleName(item.unit)} units in this group`
      );

      remove.title = "Remove group";

      remove.innerHTML = `
          <svg
              width="17"
              height="17"
              viewBox="0 0 24 24"
              fill="none"
              stroke="currentColor"
              stroke-width="1.7"
              stroke-linecap="round"
              stroke-linejoin="round"
              aria-hidden="true"
          >
              <path d="M3 6h18M8 6V4h8v2"/>
              <path d="M6 6l1 14h10l1-14"/>
              <path d="M10 11v5M14 11v5"/>
          </svg>
      `;

      remove.addEventListener("click", () => {
          if (submitting) return;

          const deviceIds = new Set(item.deviceIds);

          for (let i = cart.length - 1; i >= 0; i--) {
              if (deviceIds.has(cart[i].device_id)) {
                  cart.splice(i, 1);
              }
          }

          quantity = 1;

          renderCart();
          refresh();
          updateAvailability();
      });

      row.append(
          icon,
          details,
          price,
          remove
      );

      return row;
  }


  function renderCart() {
      cartEl.replaceChildren();

      for (const item of groupCartItems()) {
          cartEl.appendChild(
              createCartItem(item)
          );
      }

      cartCount.textContent =
          `${cart.length} ${cart.length === 1
              ? "unit"
              : "units"}`;

      cartEmpty.hidden = cart.length > 0;
      cartTotalWrap.hidden = cart.length === 0;

      cartTotal.textContent = money(getTotal());
  }

  /* =========================================
    Compact Order Summary
    ========================================= */

  function getPaymentMethod() {
      return form.querySelector(
          'input[name="payment_method"]:checked'
      )?.value || "";
  }

  function createSummaryItem(item) {
      const row = document.createElement("div");
      row.className = "novaps-summary-item";

      const icon = document.createElement("div");
      icon.className = "novaps-summary-item-icon";
      icon.textContent = item.unit.toUpperCase();

      const details = document.createElement("div");
      details.className = "novaps-summary-item-details";

      const header = document.createElement("div");
      header.className =
          "flex items-start justify-between gap-3";

      const name = document.createElement("strong");
      name.textContent = consoleName(item.unit);

      const quantityBadge = document.createElement("span");
      quantityBadge.className =
          "inline-flex items-center rounded-full " +
          "bg-indigo-50 px-2.5 py-1 text-xs " +
          "font-semibold text-indigo-700 whitespace-nowrap";

      quantityBadge.textContent =
          `${item.quantity} ${item.quantity === 1 ? "unit" : "units"}`;

      header.append(name, quantityBadge);

      const description = document.createElement("p");
      description.textContent =
          `${item.days} ${item.days === 1 ? "day" : "days"} · ` +
          `${money(item.price)}/unit/day`;

      details.append(header, description);

      const price = document.createElement("strong");

      price.className = "novaps-summary-item-price";
      price.textContent = money(item.total);

      row.append(icon, details, price);

      return row;
  }

  function renderPaymentInstructions() {
      const method = getPaymentMethod();

      summaryPaymentMethod.textContent = method || "—";

      if (method === "QRIS") {

        paymentInstructions.textContent = isPreOrder()
            ? "Complete your QRIS payment to reserve your selected rental schedule."
            : "You will be redirected to the QRIS payment page after checkout. Upload your payment proof before the payment deadline.";

      } else if (method === "Cash") {

          paymentInstructions.textContent =
              "Complete your booking and pay directly to NovaPS staff. " +
              "Your order will be processed after payment confirmation.";

      } else {

          paymentInstructions.textContent =
              "Select a payment method to continue.";
      }

      // Keep the processing or redirecting label
      // while a booking is being submitted.
      if (!submitting) {

          checkout.textContent = method === "QRIS"
              ? "Proceed to Payment"
              : method === "Cash"
                  ? "Confirm Booking"
                  : "Checkout";
      }
  }

  function renderSummary() {
      // The summary remains visible, even when empty.
      summary.hidden = false;

      summaryRows.replaceChildren();

      summaryEmpty.hidden = cart.length > 0;

      summaryCount.textContent =
          `${cart.length} ${cart.length === 1 ? "unit" : "units"}`;

      for (const item of groupCartItems()) {
          summaryRows.appendChild(
              createSummaryItem(item)
          );
      }

      const rentalSubtotal = getTotal();

      summarySubtotal.textContent =
          money(rentalSubtotal);

      if (!shippingEnabled) {
          summaryShippingCost.textContent =
              "Not applied";

          summaryTotal.textContent =
              money(rentalSubtotal);

          summaryTotalHint.textContent =
              "Shipping estimates are not charged yet.";

      } else if (hasValidDeliveryQuote()) {
          const shippingCost =
              deliveryQuote.shipping_cost;

          summaryShippingCost.textContent =
              money(shippingCost);

          summaryTotal.textContent =
              money(
                  rentalSubtotal + shippingCost
              );

          summaryTotalHint.textContent =
              "Rental and shipping costs included.";

      } else {
          summaryShippingCost.textContent =
              "Pending";

          summaryTotal.textContent = "—";

          summaryTotalHint.textContent =
              "Select a delivery location to calculate the total.";
      }

      renderPaymentInstructions();
  }


  /* =========================================
     Checkout Validation
     ========================================= */

  function hasDeliveryPin() {
    const latitude = deliveryLatitude.value;
    const longitude = deliveryLongitude.value;

    if (latitude === "" || longitude === "") {
      return false;
    }

    const lat = Number(latitude);
    const lng = Number(longitude);

    return (
      Number.isFinite(lat) &&
      Number.isFinite(lng) &&
      lat >= -90 &&
      lat <= 90 &&
      lng >= -180 &&
      lng <= 180
    );
  }

  function hasValidDeliveryQuote() {
      if (
          !hasDeliveryPin() ||
          !deliveryQuote
      ) {
          return false;
      }

      return (
          Number.isInteger(
              deliveryQuote.shipping_cost
          ) &&

          deliveryQuote.shipping_cost >= 0 &&

          Number(
              deliveryQuote.delivery_latitude
          ) === Number(deliveryLatitude.value) &&

          Number(
              deliveryQuote.delivery_longitude
          ) === Number(deliveryLongitude.value)
      );
  }


  function isDeliveryReady() {
      if (!hasDeliveryPin()) {
          return false;
      }

      if (!shippingEnabled) {
          return true;
      }

      return (
          deliveryAddress.value.trim() !== "" &&
          hasValidDeliveryQuote()
      );
  }

  function updateDeliveryStatus() {
    const statusCard = document.getElementById("delivery-status-card");

    const statusTitle = document.getElementById("delivery-status-title");

    const clearPinButton = document.getElementById("clear-delivery-pin");

    if (!statusCard || !statusTitle) return;

    const hasPin = hasDeliveryPin();

    statusCard.dataset.state = hasPin ? "selected" : "required";

    statusTitle.textContent = hasPin ? "Location Selected" : "Location Required";

    if (clearPinButton) {
      clearPinButton.disabled = !hasPin;
    }
  }


function setCheckoutRequirement(id, ready) {
    const element = document.getElementById(id);

    if (!element) return;

    element.dataset.ready = String(Boolean(ready));

    const state = element.querySelector(
        ".novaps-check-state"
    );

    if (state) {
        state.textContent = ready
            ? "Completed"
            : "Required";
    }
}

  function isIdentityReady() {
    return (
      customer.identity_status === 'Verified' && customer.identity_doc_uploaded === true && Boolean(customer.identity_doc_type)
    );
  }

  function getIdentityRequirementMessage() {
    switch (customer.identity_status) {

        case "Pending":
            return "Please wait for admin identity verification before checkout.";

        case "Rejected":
            return "Your identity was rejected. Update your identity document in My Profile.";

        case "Verified":
            return "Complete your identity document in My Profile.";

        default:
            return "Upload your identity document in My Profile before checkout.";
    }
}

  function refreshCheckout() {
      const rentalReady = cart.length > 0;

      const identityReady = isIdentityReady();

      const deliveryReady = isDeliveryReady();

      const method = getPaymentMethod();

      const scheduleReady = isScheduleReady();

      const paymentReady =
          ["QRIS", "Cash"].includes(method) && (!isPreOrder() || method === "QRIS");

      setCheckoutRequirement(
          "check-rental",
          rentalReady
      );

      setCheckoutRequirement(
          "check-identity",
          identityReady
      );

      const identityCheckState = document.querySelector("#check-identity .novaps-check-state");

      if (identityCheckState) {
        identityCheckState.textContent = identityReady
          ? "Verified"
          : customer.identity_status === "Pending"
            ? "Pending Verification"
            : customer.identity_status === "Rejected"
              ? "Rejected"
              : "Required";
      }

      setCheckoutRequirement(
          "check-delivery",
          deliveryReady
      );

      const valid =
        !submitting &&
        scheduleReady &&
        rentalReady &&
        identityReady &&
        deliveryReady &&
        paymentReady;

      checkout.disabled = !valid;

      checkout.setAttribute(
          "aria-busy",
          String(submitting)
      );

      // Prevent payment method changes during submission.
      form.querySelectorAll(
          'input[name="payment_method"]'
      ).forEach(input => {
          input.disabled = submitting || (isPreOrder() && input.value === "Cash");
      });

      if (submitting) {

          hint.textContent =
              "Processing your booking. Please do not close this page.";

      } else if (!scheduleReady) {

          hint.textContent = "Select your delivery date and time.";

      } else if (!rentalReady) {

          hint.textContent =
              "Add at least one rental unit to your order.";

      } else if (!identityReady) {

          hint.textContent = getIdentityRequirementMessage();

      } else if (!deliveryReady) {

        if (!hasDeliveryPin()) {

          hint.textContent = "Select your delivery destination on the map.";

        } else if (deliveryAddress.value.trim() === "") {

          hint.textContent = "Complete your delivery address.";

        } else {

          hint.textContent = "Wait for the shipping estimate or retry the calculation.";

        }
      hint.textContent =
          "Select your delivery destination on the map.";

      } else if (!paymentReady) {

          hint.textContent =
              "Choose your preferred payment method.";

      } else {

          hint.textContent = isPreOrder()
              ? "Your reservation is ready for checkout."
              : "Your order is ready for immediate rental.";
      }
  }

  function refresh() {
    renderRentalSchedule();

    renderConsoleCards();
    renderConfiguration();
    renderSummary();

    updateDeliveryStatus();
    refreshCheckout();
  }

  deliveryAddress.addEventListener("input", refresh);
  deliveryLandmark.addEventListener("input", refresh);

  deliveryLatitude.addEventListener("change", refresh);
  deliveryLongitude.addEventListener("change", refresh);

  document.addEventListener(
      "novaps:delivery-quote",
      event => {
          deliveryQuote =
              event.detail?.quote ?? null;

          renderSummary();

          refreshCheckout();
      }
  );

  form.querySelectorAll('input[name="payment_method"]').forEach(input => {
    input.addEventListener("change", () => {
      if (submitting) return;

      renderPaymentInstructions();
      refreshCheckout();
    });
  });

  /* =========================================
     Availability Refresh
     ========================================= */

  async function updateAvailability() {
    if (submitting) return;

    const requestId = ++availabilityRequest;

    const days = getDuration();
    const startTime = getRentalStartTime();

    if (!isScheduleReady() || !startTime) {
      inventory.ps3 = [];
      inventory.ps4 = []; 

      loadingAvailability = false;
      availabilityFailed = false;

      refresh();

      return;
    }

    loadingAvailability = true;
    availabilityFailed = false;

    refresh();

    try {
      const [ps3, ps4] = await Promise.all([
        fetchAvailable("ps3", days, startTime),
        fetchAvailable("ps4", days, startTime)
      ]);

      if (requestId !== availabilityRequest) {
        return;
      }

      inventory.ps3 = ps3;
      inventory.ps4 = ps4;

    } catch (error) {
      if (requestId !== availabilityRequest) {
        return;
      }

      inventory.ps3 = [];
      inventory.ps4 = [];

      availabilityFailed = true;

      console.error(
        "Availability check failed:",
        error
      );

    } finally {
      if (requestId === availabilityRequest) {
        loadingAvailability = false;
        refresh();
      }
    }
  }


  /* =========================================
     Revalidate Cart Before Checkout
     ========================================= */

  async function resolveItems(startTime, snapshot) {
      const cache = new Map();
      const result = [];

      for (const item of snapshot) {
          const key = `${item.unit}:${item.days}`;

          if (!cache.has(key)) {
              cache.set(
                  key,

                  await fetchAvailable(
                      item.unit,
                      item.days,
                      startTime
                  )
              );
          }

          const devices = cache.get(key);

          const device = devices.find(
              candidate =>
                  candidate.device_id === item.device_id
          );

          if (!device) {
              throw new Error(
                  `${consoleName(item.unit)} tidak lagi tersedia. ` +
                  "Hapus unit tersebut dan tambahkan kembali."
              );
          }

          if (device.price !== item.price) {
              throw new Error(
                  `Harga ${consoleName(item.unit)} telah berubah. ` +
                  "Hapus unit tersebut dan tambahkan kembali."
              );
          }

          result.push({
              device_id: item.device_id,
              duration_days: item.days,
              expected_price_per_day: item.price
          });
      }
      return result;
  }


  /* =========================================
     Submit Booking
     ========================================= */

  form.addEventListener("submit", async event => {
    event.preventDefault();

    if (submitting) return;

    showMessage("");

    if (!isIdentityReady()) {
      showMessage(getIdentityRequirementMessage());
      return;
    }

    if (checkout.disabled) return;
    
    const snapshot = cart.map(item => ({ ...item }));

    const scheduledAt = getScheduledAt();

    const rentalStartTime = getRentalStartTime();

    const paymentMethod = form.querySelector(
      'input[name="payment_method"]:checked'
    )?.value;

    if (
      !isScheduleReady() ||
      !rentalStartTime ||
      !isDeliveryReady() ||
      !["QRIS", "Cash"].includes(paymentMethod) ||
      (isPreOrder() && paymentMethod !== "QRIS") ||
      snapshot.length === 0
    ) {
      showMessage("Lengkapi data pemesanan terlebih dahulu.");
      return;
    }

    const payload = {
      scheduled_at: scheduledAt,
      payment_method: paymentMethod,
      delivery_mode: "map",

      delivery_address:
        deliveryAddress.value.trim(),

      delivery_landmark:
        deliveryLandmark.value.trim(),

      delivery_latitude:
        Number(deliveryLatitude.value),

      delivery_longitude:
        Number(deliveryLongitude.value),

      expected_shipping_cost:
        shippingEnabled
            ? deliveryQuote.shipping_cost
            : 0,

      additional_notes:
        $("notes").value.trim()
    };

    submitting = true;

    // Batalkan hasil pengecekan stok lama.
    availabilityRequest++;
    loadingAvailability = false;

    checkout.textContent = "Creating booking...";

    renderCart();
    refresh();

    try {
      const items = await resolveItems(
        rentalStartTime,
        snapshot
      );

      const booking = await postAPI(
        "bookings/create.php",
        {
          ...payload,
          items
        }
      );

      const bookingCode = encodeURIComponent(
        booking.booking_code
      );

      checkout.textContent = "Redirecting...";

      if (paymentMethod === "QRIS") {
        window.location.replace(
          `/pages/payment.php?order=${bookingCode}`
        );
      } else {
        window.location.replace(
          `/pages/receipt.php?order=${bookingCode}`
        );
      }

    } catch (error) {
      console.error("Checkout error:", error);

        if (
            error.code === "SHIPPING_COST_CHANGED"
        ) {
            deliveryQuote = null;

            showMessage(
                "Shipping cost has changed. " +
                "Please select your delivery location again " +
                "and review the updated total."
            );

            const retryButton =
                document.getElementById(
                    "retry-delivery-quote"
                );

            if (retryButton) {
                retryButton.hidden = false;
            }

        } else {
            showMessage(error.message);
        }

        submitting = false;

      renderCart();
      refresh();
      updateAvailability();
    }
  });


  /* =========================================
     Initialization
     ========================================= */

  const wanted = new URLSearchParams(
    window.location.search
  ).get("unit");

  if (wanted === "ps3" || wanted === "ps4") {
    selectedConsole = wanted;
  }

  renderCart();
  refresh();

  updateAvailability();

  document.addEventListener(
    "visibilitychange",

    () => {
      if (!document.hidden && !submitting) {
        updateAvailability();
      }
    }
  );

  setInterval(() => {
    if (
      !document.hidden &&
      !submitting &&
      !loadingAvailability
    ) {
      updateAvailability();
    }
  }, 15000);

})();