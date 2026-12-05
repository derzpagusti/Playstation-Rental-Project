<?php 
declare(strict_types=1);

require_once __DIR__ . '/../../app/includes/bootstrap.php';
require_once __DIR__ . '/../../app/functions/customers.php';
require_once __DIR__ . '/../../app/functions/devices.php';
require_once __DIR__ . '/../../app/functions/bookings.php';

$auth = require_customer_page();

if (customer_has_overdue_rental($pdo, (int) $auth['user_id'])) {
  $_SESSION['order_blocked_flash'] = true;
  header('Location: /index.php', true, 303);
  exit;
}

header('Cache-Control: private, no-store');

$currentPage = 'order-form';
$showOrderButton = false;

try {
    expire_unpaid_bookings($pdo);

    $unpaidBooking = get_unpaid_booking($pdo, (int) $auth['user_id']);

    if ($unpaidBooking !== null) {
        $bookingCode = rawurlencode($unpaidBooking['booking_code']);

        $destination = $unpaidBooking['payment_method'] === 'Cash' ? '/pages/order-detail.php' : '/pages/payment.php';

        header('Location: ' . $destination . '?order=' . $bookingCode);
        exit;
    }

    $profile = get_customer_profile($pdo, (int) $auth['user_id']);

    if ($profile === null) {
        unset($_SESSION['auth']);
        header('Location: /pages/login.php');
        exit;
    }

    $devices = get_devices($pdo);

} catch (PDOException $e) {
    error_log('Order Form Error: ' . $e->getMessage());
    http_response_code(500);
    exit('Unable to load order form. Please try again later');
}

$prices = [
    'ps3' => null,
    'ps4' => null,
];

foreach ($devices as $device) {
    $category = strtolower($device['category']);
    $price = $device['price_per_day'];

    if (!array_key_exists($category, $prices)) {
        continue;
    }

    if ($prices[$category] === null || $price < $prices[$category]) {
        $prices[$category] = $price;
    }
}
?>

<!doctype html>
<html lang="en">
  <head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title>Order Form - NovaPS</title>
    <link rel="icon" type="image/svg+xml" href="/assets/img/favicon.svg">
    <link rel="preconnect" href="https://fonts.googleapis.com" />
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&family=Poppins:wght@600;700&display=swap" rel="stylesheet"/>
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
    <link rel="stylesheet" href="<?= asset('/assets/css/order-form.css') ?>" />
    <link rel="stylesheet" href="<?= asset('/assets/css/back-button.css') ?>">
    <script src="/assets/js/shared/session.js" data-require-login="/pages/login.php"></script>

    <?php require __DIR__ . '/../../app/partials/popup-assets.php'; ?>
    
    <script src="<?= asset('/assets/js/shared/navbar.js') ?>" defer></script>
    <script src="/assets/js/shared/validation.js" defer></script>
    <script src="/assets/js/shared/image.js" defer></script>
    <script src="/assets/js/shared/orders.js" defer></script>
    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" defer></script>
    <script src="<?= asset('/assets/js/delivery-map.js') ?>" defer></script>
    <script src="<?= asset('/assets/js/order-form.js') ?>" defer></script>
  </head>
  <body
    class="min-h-screen bg-slate-50 text-slate-800"
    data-logout-redirect="/index.php"
  >
    <?php require __DIR__ . '/../../app/partials/navbar.php'; ?>

    <main class="novaps-order-page mx-auto pt-5 pb-16">

      <?php require __DIR__ . '/../../app/partials/back-button.php'; ?>
      
      <h1
        class="my-6 text-center font-display text-[32px] font-bold text-black"
      >
        Order Form
      </h1>

      <form id="order-form" method="post" novalidate>
      <!-- Rental Details -->
      <section class="novaps-rental-section rounded-lg border border-slate-200 bg-white p-6">

          <h2 class="font-display font-bold text-black">
              Rental Details
          </h2>

          <p class="novaps-rental-description">
              Choose your PlayStation console, configure your rental,
              and add it to your order.
          </p>
        
        <div class="novaps-rental-layout">

          <div class="novaps-rental-left">

          <!-- Console Selection -->
          <div class="novaps-rental-group">

              <h3 class="novaps-rental-heading">
                  Choose Your Console
              </h3>

              <div class="novaps-console-grid">

                  <?php foreach (['ps3', 'ps4'] as $category): ?>

                      <button
                          type="button"
                          class="novaps-console-card"
                          data-console="<?= $category ?>"
                          aria-pressed="false"
                      >
                          <div class="novaps-console-top">

                              <div class="novaps-console-icon">
                                  <svg
                                      width="32"
                                      height="32"
                                      viewBox="0 0 24 24"
                                      fill="none"
                                      stroke="currentColor"
                                      stroke-width="1.6"
                                      stroke-linecap="round"
                                      stroke-linejoin="round"
                                      aria-hidden="true"
                                  >
                                      <path d="M6 8h12a4 4 0 0 1 4 4v3a3 3 0 0 1-5 2l-2-2H9l-2 2a3 3 0 0 1-5-2v-3a4 4 0 0 1 4-4Z"/>
                                      <path d="M6 11v4M4 13h4"/>
                                      <path d="M16 12h.01M19 14h.01"/>
                                  </svg>
                              </div>

                              <span
                                  class="novaps-console-indicator"
                                  aria-hidden="true"
                              ></span>

                          </div>

                          <strong class="novaps-console-name">
                              PlayStation <?= $category === 'ps3' ? '3' : '4' ?>
                          </strong>

                          <div class="novaps-console-pricing">

                              <small>Starting from</small>

                              <div>
                                  <strong data-price="<?= $category ?>">
                                      <?= $prices[$category] !== null
                                          ? 'Rp' . number_format(
                                              $prices[$category],
                                              0,
                                              ',',
                                              '.'
                                          )
                                          : '—' ?>
                                  </strong>

                                  <span>/day</span>
                              </div>

                          </div>

                          <span
                              class="novaps-console-stock"
                              data-stock="<?= $category ?>"
                          >
                              Checking availability...
                          </span>

                      </button>

                  <?php endforeach; ?>

              </div>

          </div>

          <!-- Rental Configuration -->
          <div class="novaps-rental-config">

              <div class="novaps-config-header">

                  <div>
                      <h3 class="novaps-rental-heading">
                          Configure Rental
                      </h3>

                      <p
                          id="selected-console"
                          class="novaps-rental-muted"
                      >
                          Select a console to continue
                      </p>
                  </div>

              </div>

              <div class="novaps-config-grid">

                  <!-- Quantity -->
                  <div>

                      <label
                          for="rental-quantity"
                          class="novaps-config-label"
                      >
                          Quantity
                      </label>

                      <div class="novaps-quantity-control">

                          <button
                              type="button"
                              id="quantity-minus"
                              aria-label="Decrease quantity"
                              disabled
                          >
                              −
                          </button>

                          <input
                              id="rental-quantity"
                              type="text"
                              value="1"
                              readonly
                          />

                          <button
                              type="button"
                              id="quantity-plus"
                              aria-label="Increase quantity"
                              disabled
                          >
                              +
                          </button>

                      </div>

                  </div>

                  <!-- Duration -->
                  <div>

                      <label
                          for="rental-duration"
                          class="novaps-config-label"
                      >
                          Rental Duration
                      </label>

                      <select
                          id="rental-duration"
                          class="novaps-duration-select"
                      >
                          <?php for ($day = 1; $day <= 7; $day++): ?>

                              <option value="<?= $day ?>">
                                  <?= $day ?> <?= $day === 1 ? 'day' : 'days' ?>
                              </option>

                          <?php endfor; ?>
                      </select>

                  </div>

              </div>

              <p
                  id="rental-config-hint"
                  class="novaps-rental-muted"
                  aria-live="polite"
              >
                  Choose an available console.
              </p>

              <div class="novaps-config-subtotal">

                  <span>Subtotal</span>

                  <strong id="rental-subtotal">
                      Rp0
                  </strong>

              </div>

              <button
                  type="button"
                  id="add-to-order"
                  class="novaps-add-order"
                  disabled
              >
                  <span aria-hidden="true">+</span>
                  Add to Order
              </button>

          </div>

        </div>
        <!-- End Rental Left -->                 
          <div class="novaps-rental-right">

          <!-- Shopping Cart -->
          <div class="novaps-rental-group">

              <div class="novaps-cart-header">

                  <h3 class="novaps-rental-heading">
                      Your Order
                  </h3>

                  <span id="cart-count">
                      0/2 units
                  </span>

              </div>

              <div
                  id="rental-cart"
                  class="novaps-rental-cart"
              ></div>

              <div
                  id="cart-empty"
                  class="novaps-cart-empty"
              >
                  <svg
                      width="36"
                      height="36"
                      viewBox="0 0 24 24"
                      fill="none"
                      stroke="currentColor"
                      stroke-width="1.5"
                      stroke-linecap="round"
                      stroke-linejoin="round"
                      aria-hidden="true"
                  >
                      <path d="M6 7h12l2 14H4L6 7Z"/>
                      <path d="M9 9V5a3 3 0 0 1 6 0v4"/>
                  </svg>

                  <strong>Your order is empty</strong>

                  <p>
                      Select a console above and add it to your order.
                  </p>

              </div>

              <div
                  class="novaps-cart-total"
                  id="cart-total-wrap"
                  hidden
              >
                  <span>Rental Subtotal</span>

                  <strong id="cart-total">
                      Rp0
                  </strong>
              </div>

          </div>

          <!-- Additional Notes -->
          <div class="novaps-rental-group">

              <label
                  for="notes"
                  class="novaps-config-label"
              >
                  Additional Notes
                  <span class="novaps-optional">(Optional)</span>
              </label>

              <textarea
                  id="notes"
                  name="notes"
                  rows="3"
                  maxlength="300"
                  placeholder="Any additional requests?"
                  class="field-input h-auto resize-none py-2"
              ></textarea>

            </div>
          </div>
        </div>

          <div class="novaps-rental-info">

              <svg
                  width="18"
                  height="18"
                  viewBox="0 0 24 24"
                  fill="none"
                  stroke="currentColor"
                  stroke-width="1.8"
                  aria-hidden="true"
              >
                  <circle cx="12" cy="12" r="9"/>
                  <path d="M12 8v4l3 2"/>
              </svg>

              <p>
                  Rental time is calculated during checkout.
                  All times use WIB (UTC+7).
              </p>

          </div>

      </section>

      <!-- Customer Information -->
      <section class="novaps-customer-section mt-6 rounded-lg border border-slate-200 bg-white p-6">

          <h2 class="font-display font-bold text-black">
              Customer Information
          </h2>

          <p class="novaps-customer-description">
              Review your personal information and confirm
              your delivery destination.
          </p>

          <?php
              $customerName = trim((string) ($profile['full_name'] ?? ''));

              $nameParts = preg_split(
                  '/\s+/u',
                  $customerName,
                  -1,
                  PREG_SPLIT_NO_EMPTY
              ) ?: [];

              $initials = '';

              foreach (array_slice($nameParts, 0, 2) as $part) {
                  $initials .= mb_strtoupper(
                      mb_substr($part, 0, 1, 'UTF-8'),
                      'UTF-8'
                  );
              }

              $initials = $initials !== '' ? $initials : 'U';

              $identityUploaded = !empty(
                  $profile['identity_doc_uploaded']
              );

              $identityVerified = !empty(
                  $profile['identity_doc_verified']
              );

              $identityType = (string) (
                  $profile['identity_doc_type'] ?? ''
              );

              $identityReady =
                  $identityUploaded && $identityType !== '';

              if (!$identityReady) {
                  $identityState = 'required';
                  $identityLabel = 'Required';
                  $identityMessage =
                      'Complete your identity document in My Profile before checkout.';

              } elseif ($identityVerified) {
                  $identityState = 'verified';
                  $identityLabel = 'Verified';
                  $identityMessage =
                      'Your identity document has been verified.';

              } else {
                  $identityState = 'pending';
                  $identityLabel = 'Pending Verification';
                  $identityMessage =
                      'Your document will be reviewed by an administrator.';
              }
          ?>

          <div class="novaps-customer-layout">

              <!-- Left Column -->
              <div class="novaps-customer-left">

                  <!-- Personal Information -->
                  <div class="novaps-customer-group">

                      <div class="novaps-customer-group-header">

                          <h3 class="novaps-customer-heading">
                              Personal Information
                          </h3>

                          <a
                              href="/pages/account.php"
                              class="novaps-edit-profile"
                          >
                              <svg
                                  width="14"
                                  height="14"
                                  viewBox="0 0 24 24"
                                  fill="none"
                                  stroke="currentColor"
                                  stroke-width="1.8"
                                  stroke-linecap="round"
                                  stroke-linejoin="round"
                                  aria-hidden="true"
                              >
                                  <path d="m16 3 5 5L8 21H3v-5Z"/>
                                  <path d="m13 6 5 5"/>
                              </svg>

                              Edit Profile
                          </a>

                      </div>

                      <div class="novaps-profile-summary">

                          <!-- Profile Header -->
                          <div class="novaps-profile-header">

                              <div
                                  class="novaps-profile-avatar"
                                  aria-hidden="true"
                              >
                                  <?= htmlspecialchars(
                                      $initials,
                                      ENT_QUOTES,
                                      'UTF-8'
                                  ) ?>
                              </div>

                              <div class="novaps-profile-name">

                                  <strong>
                                      <?= htmlspecialchars(
                                          $customerName ?: '-',
                                          ENT_QUOTES,
                                          'UTF-8'
                                      ) ?>
                                  </strong>

                                  <span>NovaPS Customer</span>

                              </div>

                          </div>

                          <!-- Contact Information -->
                          <div class="novaps-profile-contact">

                              <!-- Phone -->
                              <div class="novaps-profile-contact-item">

                                  <svg
                                      width="18"
                                      height="18"
                                      viewBox="0 0 24 24"
                                      fill="none"
                                      stroke="currentColor"
                                      stroke-width="1.7"
                                      stroke-linecap="round"
                                      stroke-linejoin="round"
                                      aria-hidden="true"
                                  >
                                      <path d="M22 16.92v3a2 2 0 0 1-2.18 2
                                          19.79 19.79 0 0 1-8.63-3.07
                                          19.5 19.5 0 0 1-6-6
                                          19.79 19.79 0 0 1-3.07-8.67
                                          A2 2 0 0 1 4.11 2h3
                                          a2 2 0 0 1 2 1.72
                                          12.84 12.84 0 0 0 .7 2.81
                                          2 2 0 0 1-.45 2.11L8.09 9.91
                                          a16 16 0 0 0 6 6l1.27-1.27
                                          a2 2 0 0 1 2.11-.45
                                          12.84 12.84 0 0 0 2.81.7
                                          A2 2 0 0 1 22 16.92Z"/>
                                  </svg>

                                  <div>
                                      <span>Phone Number (WA)</span>

                                      <strong>
                                          <?= htmlspecialchars(
                                              $profile['phone'] ?: '-',
                                              ENT_QUOTES,
                                              'UTF-8'
                                          ) ?>
                                      </strong>
                                  </div>

                              </div>

                              <!-- Email -->
                              <div class="novaps-profile-contact-item">

                                  <svg
                                      width="18"
                                      height="18"
                                      viewBox="0 0 24 24"
                                      fill="none"
                                      stroke="currentColor"
                                      stroke-width="1.7"
                                      stroke-linecap="round"
                                      stroke-linejoin="round"
                                      aria-hidden="true"
                                  >
                                      <rect
                                          x="2"
                                          y="4"
                                          width="20"
                                          height="16"
                                          rx="2"
                                      />
                                      <path d="m2 6 10 7L22 6"/>
                                  </svg>

                                  <div>
                                      <span>Email Address</span>

                                      <strong>
                                          <?= htmlspecialchars(
                                              $profile['email'] ?: '-',
                                              ENT_QUOTES,
                                              'UTF-8'
                                          ) ?>
                                      </strong>
                                  </div>

                              </div>

                          </div>

                          <!-- Identity Status -->
                          <div
                              class="novaps-identity-summary"
                              data-state="<?= $identityState ?>"
                          >

                              <div class="novaps-identity-icon">

                                  <svg
                                      width="21"
                                      height="21"
                                      viewBox="0 0 24 24"
                                      fill="none"
                                      stroke="currentColor"
                                      stroke-width="1.8"
                                      stroke-linecap="round"
                                      stroke-linejoin="round"
                                      aria-hidden="true"
                                  >
                                      <path d="M12 22S4 18 4 11V5l8-3 8 3v6c0 7-8 11-8 11Z"/>

                                      <?php if ($identityState === 'verified'): ?>

                                          <path d="m9 12 2 2 4-4"/>

                                      <?php elseif ($identityState === 'pending'): ?>

                                          <path d="M12 8v4l2 2"/>

                                      <?php else: ?>

                                          <path d="M12 8v4M12 16h.01"/>

                                      <?php endif; ?>

                                  </svg>

                              </div>

                              <div class="novaps-identity-content">

                                  <strong>Identity Document</strong>

                                  <div class="novaps-identity-meta">

                                      <?php if ($identityType !== ''): ?>

                                          <span>
                                              <?= htmlspecialchars(
                                                  $identityType,
                                                  ENT_QUOTES,
                                                  'UTF-8'
                                              ) ?>
                                          </span>

                                      <?php endif; ?>

                                      <span class="novaps-identity-badge">
                                          <?= htmlspecialchars(
                                              $identityLabel,
                                              ENT_QUOTES,
                                              'UTF-8'
                                          ) ?>
                                      </span>

                                  </div>

                                  <p>
                                      <?= htmlspecialchars(
                                          $identityMessage,
                                          ENT_QUOTES,
                                          'UTF-8'
                                      ) ?>
                                  </p>

                              </div>

                          </div>

                      </div>

                  </div>

                  <!-- Delivery Address -->
                  <div class="novaps-customer-group">

                      <h3 class="novaps-customer-heading">
                          Delivery Address
                      </h3>

                      <div class="novaps-delivery-fields">

                          <!-- Address -->
                          <div data-field>

                              <label
                                  for="address"
                                  id="delivery-address-label"
                                  class="novaps-customer-label"
                              >
                                  Address
                              </label>

                              <textarea
                                  id="address"
                                  name="address"
                                  autocomplete="street-address"
                                  maxlength="1000"
                                  rows="2"
                                  placeholder="Enter your delivery address"
                                  class="novaps-customer-input"
                              ><?= htmlspecialchars(
                                  $profile['address'] ?? '',
                                  ENT_QUOTES,
                                  'UTF-8'
                              ) ?></textarea>

                              <p
                                  id="delivery-address-hint"
                                  class="novaps-customer-hint"
                              >
                                  Enter the complete delivery address.
                              </p>

                          </div>

                          <!-- Landmark -->
                          <div data-field>

                              <label
                                  for="landmark"
                                  id="landmark-label"
                                  class="novaps-customer-label"
                              >
                                  Landmark
                                  <span>(Optional)</span>
                              </label>

                              <input
                                  type="text"
                                  id="landmark"
                                  name="landmark"
                                  maxlength="300"
                                  class="novaps-customer-input"
                                  placeholder="e.g. Black gate, near the entrance"
                              />

                              <p
                                  id="landmark-hint"
                                  class="novaps-customer-hint"
                              >
                                  Help our staff find your location more easily.
                              </p>

                          </div>

                      </div>

                  </div>

              </div>
              <!-- End Left Column -->


              <!-- Right Column -->
              <div class="novaps-customer-right">

                  <div class="novaps-customer-group-header">

                      <h3 class="novaps-customer-heading">
                          Delivery Location
                      </h3>

                      <span class="novaps-location-required">
                          Required
                      </span>

                  </div>

                  <p class="novaps-map-description">
                      Click the map, move the pin, or use your
                      current location to set the delivery destination.
                  </p>

                  <!-- Map -->
                  <div
                      id="delivery-map"
                      aria-label="Delivery location map"
                  ></div>

                  <!-- Map Actions -->
                  <div class="novaps-map-actions">

                      <button
                          type="button"
                          id="use-current-location"
                          class="novaps-map-locate"
                      >
                          <svg
                              width="18"
                              height="18"
                              viewBox="0 0 24 24"
                              fill="none"
                              stroke="currentColor"
                              stroke-width="1.7"
                              stroke-linecap="round"
                              stroke-linejoin="round"
                              aria-hidden="true"
                          >
                              <circle cx="12" cy="12" r="7"/>
                              <circle cx="12" cy="12" r="2"/>
                              <path d="M12 2v3M12 19v3M2 12h3M19 12h3"/>
                          </svg>

                          Use My Location
                      </button>

                      <button
                          type="button"
                          id="clear-delivery-pin"
                          class="novaps-map-clear"
                      >
                          <svg
                              width="16"
                              height="16"
                              viewBox="0 0 24 24"
                              fill="none"
                              stroke="currentColor"
                              stroke-width="1.7"
                              stroke-linecap="round"
                              stroke-linejoin="round"
                              aria-hidden="true"
                          >
                              <path d="M18 6 6 18M6 6l12 12"/>
                          </svg>

                          Clear Pin
                      </button>

                  </div>

                  <!-- Location Status -->
                  <div
                      id="delivery-status-card"
                      class="novaps-location-status"
                      data-state="required"
                  >

                      <div class="novaps-location-status-icon">

                          <svg
                              width="20"
                              height="20"
                              viewBox="0 0 24 24"
                              fill="none"
                              stroke="currentColor"
                              stroke-width="1.7"
                              stroke-linecap="round"
                              stroke-linejoin="round"
                              aria-hidden="true"
                          >
                              <path d="M20 10c0 5-8 11-8 11S4 15 4 10a8 8 0 1 1 16 0Z"/>
                              <circle cx="12" cy="10" r="2.5"/>
                          </svg>

                      </div>

                      <div class="novaps-location-status-content">

                          <strong id="delivery-status-title">
                              Location Required
                          </strong>

                          <p
                              id="delivery-location-status"
                              role="status"
                              aria-live="polite"
                          >
                              Please select your delivery location.
                          </p>

                          <p
                              id="delivery-coordinates"
                              hidden
                          ></p>

                      </div>

                  </div>

                  <!-- Hidden Coordinates -->
                  <input
                      type="hidden"
                      id="delivery-latitude"
                      name="delivery_latitude"
                  />

                  <input
                      type="hidden"
                      id="delivery-longitude"
                      name="delivery_longitude"
                  />

                  <!-- Delivery Information -->
                  <div class="novaps-delivery-info">

                      <svg
                          width="17"
                          height="17"
                          viewBox="0 0 24 24"
                          fill="none"
                          stroke="currentColor"
                          stroke-width="1.7"
                          aria-hidden="true"
                      >
                          <circle cx="12" cy="12" r="9"/>
                          <path d="M12 11v5M12 8h.01"/>
                      </svg>

                      <p>
                          Your selected location applies only to this order.
                          Your saved profile address will not be changed.
                      </p>

                  </div>

              </div>
              <!-- End Right Column -->

          </div>

      </section>

      <section class="mt-6 rounded-lg border border-slate-200 bg-white p-6">
        <h2 class="mb-3 font-display text-base font-bold text-black">
          Payment Method
        </h2>

        <fieldset>
          <legend class="mb-3 text-sm text-slate-500">
            Pilih metode pembayaran untuk pesanan ini.
          </legend>

          <div class="novaps-payment-options grid gap-3">
            <label class="flex cursor-pointer items-start gap-3 rounded-lg border border-slate-300 p-4 has-[:checked]:border-indigo-500 has-[:checked]:bg-indigo-50">
              <input
                type="radio"
                name="payment_method"
                value="QRIS"
                checked
                required
              />
              <span>
                <strong class="block">QRIS</strong>
                <span class="text-sm text-slate-500">
                  Bayar melalui QRIS dan unggah bukti pembayaran.
                </span>
              </span>
            </label>

            <label class="flex cursor-pointer items-start gap-3 rounded-lg border border-slate-300 p-4 has-[:checked]:border-indigo-500 has-[:checked]:bg-indigo-50">
              <input
                type="radio"
                name="payment_method"
                value="Cash"
                required
              />
              <span>
                <strong class="block">Cash</strong>
                <span class="text-sm text-slate-500">
                  Bayar tunai kepada staff. Pesanan menunggu
                  pembayaran dan verifikasi admin.
                </span>
              </span>
            </label>
          </div>
        </fieldset>
      </section>

        <section
          id="summary"
          hidden
          class="mt-6 rounded-lg border border-slate-200 bg-white p-6"
        >
          <h2 class="font-display text-base font-bold text-black mb-3">
            Order Summary
          </h2>
          <div id="summary-rows"></div>
        </section>

        <p
          id="form-error"
          role="alert"
          class="mt-4 rounded-md bg-red-50 px-3 py-2 text-sm text-red-700 empty:hidden"
        ></p>
        <div class="mt-6 flex items-center justify-between">
          <a
            href="/index.php"
            class="btn border-2 border-slate-800 bg-white px-[25px] py-2.5 text-base font-semibold text-slate-800 hover:bg-slate-800 hover:text-white"
            >Back to home</a
          >
          <button
            type="submit"
            id="checkout"
            disabled
            class="btn btn-indigo px-6 py-2.5 text-base font-semibold"
          >
            Checkout
          </button>
        </div>
        <p
          id="checkout-hint"
          aria-live="polite"
          class="mt-2 text-right text-xs text-slate-500"
        ></p>
      </form>
    </main>
    <script type="application/json" id="initial-order-data">
        <?= json_encode(
            [
                'customer' => $profile,
                'prices' => $prices,
            ],
            JSON_HEX_TAG |
            JSON_HEX_AMP |
            JSON_HEX_APOS |
            JSON_HEX_QUOT |
            JSON_INVALID_UTF8_SUBSTITUTE
        ) ?>
    </script>
  </body>
</html>

