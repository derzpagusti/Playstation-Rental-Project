<?php
/**
 * @file order-form.php
 * @description Dokumentasi inline untuk file order-form.php
 * 
 * Catatan: Kode asli dipertahankan 100%, hanya ditambahkan dokumentasi komentar inline.
 * @author NovaPS Team
 * @version 1.0.0
 */
 
declare(strict_types=1);

require_once __DIR__ . '/../../app/includes/bootstrap.php';
require_once __DIR__ . '/../../app/functions/customers.php';
require_once __DIR__ . '/../../app/functions/devices.php';
require_once __DIR__ . '/../../app/functions/bookings.php';
require_once __DIR__ . '/../../app/functions/delivery.php';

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
    <link rel="stylesheet" href="<?= asset('/assets/css/tailwind.css') ?>" />
    <script src="/assets/js/shared/session.js" data-require-login="/pages/login.php"></script>

    <?php require __DIR__ . '/../../app/partials/popup-assets.php'; ?>
    
    <script src="<?= asset('/assets/js/shared/navbar.js') ?>" defer></script>
    <script src="/assets/js/shared/validation.js" defer></script>
    <script src="/assets/js/shared/image.js" defer></script>
    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" defer></script>
    <script src="<?= asset('/assets/js/delivery-map.js') ?>" defer></script>
    <script src="<?= asset('/assets/js/order-form.js') ?>" defer></script>
  </head>
  <body
    class="min-h-screen bg-slate-50 text-slate-800"
    data-logout-redirect="/index.php"
  >
    <?php require __DIR__ . '/../../app/partials/navbar.php'; ?>

    <main class="novaps-order-page mx-auto w-280 max-w-[calc(100%-2rem)] pt-5 pb-16">

      <?php require __DIR__ . '/../../app/partials/back-button.php'; ?>
      
      <h1
        class="my-6 text-center font-display text-[32px] font-bold text-black"
      >
        Order Form
      </h1>

      <form id="order-form" method="post" novalidate>
      <!-- Rental Details -->
      <section class="novaps-rental-section border border-slate-200 bg-white">

          <h2 class="font-display font-bold text-black">
              Rental Details
          </h2>

          <p class="mb-4.5 text-sm leading-[1.6] text-slate-500">
              Choose your PlayStation console, configure your rental,
              and add it to your order.
          </p>

        <?php
            $scheduleNow = new DateTimeImmutable(
                'now',
                new DateTimeZone('Asia/Jakarta')
            );

            $minimumScheduleDate = $scheduleNow
                ->format('Y-m-d');

            $maximumScheduleDate = $scheduleNow
                ->modify('+30 days')
                ->format('Y-m-d');
        ?>

        <!-- Rental Schedule -->
        <fieldset class="novaps-schedule-section">

            <legend class="novaps-rental-heading">
                Rent Now / Pre-order
            </legend>

            <div class="novaps-schedule-fields">

                <div class="novaps-schedule-header">

                    <div class="novaps-schedule-heading">

                        <svg
                            width="20"
                            height="20"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="1.8"
                            stroke-linecap="round"
                            stroke-linejoin="round"
                            aria-hidden="true"
                        >
                            <rect
                                x="3"
                                y="5"
                                width="18"
                                height="16"
                                rx="2"
                            />
                            <path d="M16 3v4M8 3v4M3 10h18"/>
                        </svg>

                        <strong>Rental Schedule</strong>

                    </div>

                    <span
                        id="schedule-mode"
                        class="novaps-schedule-mode"
                        data-mode="now"
                    >
                        Rent Now
                    </span>

                </div>

                <div class="novaps-schedule-grid">

                    <!-- Delivery Date -->
                    <div>

                        <label
                            for="scheduled-date"
                            class="novaps-config-label"
                        >
                            Delivery Date
                        </label>

                        <input
                            type="date"
                            id="scheduled-date"
                            class="novaps-schedule-input"
                            min="<?= $minimumScheduleDate ?>"
                            max="<?= $maximumScheduleDate ?>"
                            value="<?= $minimumScheduleDate ?>"
                            required
                        />

                    </div>

                    <!-- Delivery Time -->
                    <div
                        id="schedule-time-field"
                        hidden
                    >

                        <label
                            for="scheduled-time"
                            class="novaps-config-label"
                        >
                            Delivery Time (WIB)
                        </label>

                        <select
                            id="scheduled-time"
                            class="novaps-schedule-input"
                            disabled
                        >

                            <option value="">
                                Select time
                            </option>

                            <?php for (
                                $minutes = 600;
                                $minutes <= 1320;
                                $minutes += 30
                            ): ?>

                                <?php
                                    $time = sprintf(
                                        '%02d:%02d',
                                        intdiv($minutes, 60),
                                        $minutes % 60
                                    );
                                ?>

                                <option value="<?= $time ?>">
                                    <?= $time ?> WIB
                                </option>

                            <?php endfor; ?>

                        </select>

                    </div>

                </div>

                <p
                    id="schedule-hint"
                    class="novaps-schedule-hint"
                    aria-live="polite"
                >
                    Same-day rental. Your order will be delivered
                    as soon as possible.
                </p>

            </div>

        </fieldset>
        
        <div class="mb-4 grid grid-cols-[minmax(0,1.15fr)_minmax(0,1fr)] items-start gap-6 max-[850px]:grid-cols-1 max-[850px]:gap-4">

          <div class="flex min-w-0 flex-col gap-4 max-[640px]:gap-3">

          <!-- Console Selection -->
          <div class="novaps-rental-group">

              <h3 class="novaps-rental-heading">
                  Choose Your Console
              </h3>

              <div class="grid grid-cols-2 gap-3 max-[640px]:gap-2.5 max-[360px]:grid-cols-1">

                  <?php foreach (['ps3', 'ps4'] as $category): ?>

                      <button
                          type="button"
                          class="novaps-console-card"
                          data-console="<?= $category ?>"
                          aria-pressed="false"
                      >
                          <div class="flex w-full items-center justify-between">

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

              <div class="mb-3.5">

                  <div>
                      <h3 class="novaps-rental-heading mb-1">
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

              <div class="mb-2 grid grid-cols-2 gap-3 max-[640px]:gap-2.5 max-[360px]:grid-cols-1">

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
          <div class="novaps-rental-right min-w-0 rounded-xl border border-slate-200 bg-slate-50 p-4.5 max-[850px]:p-4">

          <!-- Shopping Cart -->
          <div class="novaps-rental-group">

              <div class="novaps-cart-header">

                  <h3 class="novaps-rental-heading m-0">
                      Your Order
                  </h3>

                  <span id="cart-count" class="rounded-md bg-indigo-50 px-2.5 py-1.25 text-xs font-medium text-indigo-700">
                      0 units
                  </span>

              </div>

              <div class="novaps-cart-schedule">
                <span>Delivery Schedule</span>
                <strong id="cart-schedule">Rent Now</strong>
              </div>

              <div
                  id="rental-cart"
                  class="grid gap-2"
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
                  <span class="text-xs font-normal text-slate-400">(Optional)</span>
              </label>

              <textarea
                  id="notes"
                  name="notes"
                  rows="3"
                  maxlength="300"
                  placeholder="Any additional requests?"
                  class="field-input h-auto min-h-18 resize-none py-2"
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
                Rental duration starts when the device is received.
                All times use WIB (UTC+7).
              </p>

          </div>

      </section>

      <!-- Customer Information -->
      <section class="novaps-customer-section mt-6 border border-slate-200 bg-white">

          <h2 class="font-display font-bold text-black">
              Customer Information
          </h2>

          <p class="mb-5 text-sm leading-[1.6] text-slate-500">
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

              $identityUploaded = !empty($profile['identity_doc_uploaded']);

              $identityType = (string) ($profile['identity_doc_type'] ?? '');

              $identityReady = $identityUploaded && $identityType !== '' && $profile['identity_status'] === 'Verified';

              if (!$identityUploaded || $identityType === '') {
                $identityState = 'required';
                $identityLabel = 'Not Uploaded';

                $identityMessage = 'Upload your identity document in My Profile before checkout.';

              } elseif($identityReady) {
                $identityState = 'verified';
                $identityLabel = 'Verified';

                $identityMessage = 'Your identity has been verified';

              } elseif ($profile['identity_status'] === 'Rejected') {
                $identityState = 'rejected';
                $identityLabel = 'Rejected';

                $identityMessage = 'Your identity was rejected. Please review the rejection reason and update your identity in My Profile.';

              } else {
                $identityState = 'pending';
                $identityLabel = 'Pending Verification';

                $identityMessage = 'Please wait for admin verification before placing an order.';
              }
          ?>

          <div class="grid grid-cols-[minmax(0,1fr)_minmax(0,1.15fr)] items-start gap-6 max-[850px]:grid-cols-1 max-[850px]:gap-4">

              <!-- Left Column -->
              <div class="flex min-w-0 flex-col gap-5 max-[640px]:gap-4">

                  <!-- Personal Information -->
                  <div class="novaps-customer-group">

                      <div class="mb-3 flex flex-wrap items-center justify-between gap-2.5">

                          <h3 class="novaps-customer-heading m-0">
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

                      <div class="rounded-xl border border-slate-200 bg-white p-4 max-[640px]:p-3.5">

                          <!-- Profile Header -->
                          <div class="flex items-center gap-3 border-b border-slate-200 pb-3.5">

                              <div
                                  class="grid size-12 shrink-0 place-items-center rounded-full bg-indigo-50 font-display text-[17px] font-bold text-indigo-600 max-[640px]:size-10.5 max-[640px]:text-[15px]"
                                  aria-hidden="true"
                              >
                                  <?= htmlspecialchars(
                                      $initials,
                                      ENT_QUOTES,
                                      'UTF-8'
                                  ) ?>
                              </div>

                              <div class="min-w-0 flex-1">

                                  <strong class="block wrap-anywhere text-base font-semibold text-slate-900 max-[640px]:text-sm">
                                      <?= htmlspecialchars(
                                          $customerName ?: '-',
                                          ENT_QUOTES,
                                          'UTF-8'
                                      ) ?>
                                  </strong>

                                  <span class="mt-0.75 block text-xs text-slate-500">NovaPS Customer</span>

                              </div>

                          </div>

                          <!-- Contact Information -->
                          <div class="grid gap-3 py-3.5">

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

                                  <?php if (!$identityReady): ?>

                                    <a
                                        href="/pages/account.php"
                                        class="mt-2 inline-flex text-xs font-semibold text-indigo-700 hover:underline"
                                    >
                                        <?= $identityState === 'pending'
                                            ? 'View Identity Status'
                                            : 'Update Identity Document' ?>
                                    </a>

                                  <?php endif; ?>

                              </div>

                          </div>

                      </div>

                  </div>

                  <!-- Delivery Address -->
                  <div class="novaps-customer-group">

                      <h3 class="novaps-customer-heading">
                          Delivery Address
                      </h3>

                      <div class="grid gap-3">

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
                                  role="status"
                                  aria-live="polite"
                              >
                                Select a location on the map to detect your
                                address, or enter it manually.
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
              <div class="min-w-0 rounded-xl border border-slate-200 bg-slate-50 p-4.5 max-[850px]:p-4 max-[640px]:p-3.5">

                  <div class="mb-3 flex flex-wrap items-center justify-between gap-2.5">

                      <h3 class="novaps-customer-heading m-0">
                          Delivery Location
                      </h3>

                      <span class="rounded-[5px] bg-red-100 px-2 py-1 text-[11px] font-semibold text-red-700">
                          Required
                      </span>

                  </div>

                  <p class="mb-3 text-xs leading-[1.6] text-slate-500">
                      Click the map, move the pin, or use your
                      current location to set the delivery destination.
                  </p>

                  <!-- Map -->
                  <div
                      id="delivery-map"
                      class="z-0 h-85 min-h-85 w-full
                            rounded-[10px] border border-slate-300
                            bg-slate-200
                            max-[850px]:h-75 max-[850px]:min-h-75
                            max-[640px]:h-65 max-[640px]:min-h-65"
                      aria-label="Delivery location map"
                  ></div>

                  <!-- Map Actions -->
                  <div class="mt-3 grid grid-cols-[minmax(0,1fr)_auto] gap-2 max-[360px]:grid-cols-1">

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

                  <!-- Delivery Estimate -->
                    <div class="mt-4 rounded-xl border border-slate-200 bg-white p-4">

                        <div class="mb-3 flex items-center justify-between gap-2">

                            <strong class="text-sm text-slate-900">
                                Delivery Estimate
                            </strong>

                            <span
                                id="delivery-quote-state"
                                class="text-xs text-slate-500"
                                role="status"
                                aria-live="polite"
                            >
                                Select a location
                            </span>

                        </div>

                        <div class="grid grid-cols-2 gap-3">

                            <div class="rounded-lg bg-slate-50 p-3">

                                <p class="text-xs text-slate-500">
                                    Estimated Distance
                                </p>

                                <strong
                                    id="delivery-distance"
                                    class="mt-1 block text-lg text-slate-900"
                                >
                                    —
                                </strong>

                            </div>

                            <div class="rounded-lg bg-slate-50 p-3">

                                <p class="text-xs text-slate-500">
                                    Estimated Travel
                                </p>

                                <strong
                                    id="delivery-duration"
                                    class="mt-1 block text-lg text-slate-900"
                                >
                                    —
                                </strong>

                            </div>

                        </div>

                        <div class="mt-3 flex items-center justify-between
                                    gap-3 border-t border-slate-200 pt-3">

                            <div>

                                <p class="text-sm font-medium text-slate-700">
                                    Shipping Estimate
                                </p>

                                <p
                                    id="delivery-rate"
                                    class="mt-1 text-xs text-slate-500"
                                >
                                    Select your destination
                                </p>

                            </div>

                            <strong
                                id="delivery-shipping-cost"
                                class="text-xl font-bold text-indigo-600"
                            >
                                —
                            </strong>

                        </div>

                        <p
                            id="delivery-estimate-hint"
                            class="mt-3 text-xs leading-relaxed text-slate-500"
                        >
                            Delivery distance is estimated using a correction factor.
                            Travel time is approximate and excludes traffic conditions.
                        </p>

                        <button
                            type="button"
                            id="retry-delivery-quote"
                            class="mt-3 rounded-lg border border-slate-300
                                px-3 py-2 text-xs font-medium text-slate-700
                                hover:bg-slate-50"
                            hidden
                        >
                            Retry Calculation
                        </button>

                    </div>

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

        <!-- Payment & Checkout -->
        <section class="novaps-checkout-section mt-6 border border-slate-200 bg-white">

            <h2 class="font-display font-bold text-black">
                Payment &amp; Checkout
            </h2>

            <p class="mb-5 text-sm leading-[1.6] text-slate-500">
                Choose your preferred payment method and review
                your order before checkout.
            </p>

            <div class="grid grid-cols-[minmax(0,1fr)_minmax(0,1.15fr)] items-start gap-6 max-[850px]:grid-cols-1 max-[850px]:gap-4">

                <!-- Left Column: Payment Method -->
                <div class="min-w-0">

                    <fieldset class="min-w-0 border-0 p-0">

                        <legend class="novaps-checkout-heading">
                            Payment Method
                        </legend>

                        <div class="grid gap-3">

                            <!-- QRIS -->
                            <label class="novaps-payment-card">

                                <input
                                    type="radio"
                                    name="payment_method"
                                    value="QRIS"
                                    checked
                                    required
                                />

                                <div class="flex items-center gap-3">

                                    <div class="novaps-payment-icon">

                                        <svg
                                            width="24"
                                            height="24"
                                            viewBox="0 0 24 24"
                                            fill="none"
                                            stroke="currentColor"
                                            stroke-width="1.7"
                                            stroke-linecap="round"
                                            stroke-linejoin="round"
                                            aria-hidden="true"
                                        >
                                            <rect x="3" y="3" width="6" height="6" rx="1"/>
                                            <rect x="15" y="3" width="6" height="6" rx="1"/>
                                            <rect x="3" y="15" width="6" height="6" rx="1"/>
                                            <path d="M15 15h3v3h3v3h-6v-6Z"/>
                                            <path d="M12 3v3M3 12h3M12 12h3M12 18v3M18 12h3"/>
                                        </svg>

                                    </div>

                                    <div class="novaps-payment-name">
                                        <strong>QRIS</strong>
                                        <span>Digital Payment</span>
                                    </div>

                                    <span
                                        class="novaps-payment-indicator"
                                        aria-hidden="true"
                                    ></span>

                                </div>

                                <p>
                                    Scan the QR code and upload your
                                    payment proof for verification.
                                </p>

                            </label>

                            <!-- Cash -->
                            <label class="novaps-payment-card">

                                <input
                                    type="radio"
                                    name="payment_method"
                                    value="Cash"
                                    required
                                />

                                <div class="flex items-center gap-3">

                                    <div class="novaps-payment-icon">

                                        <svg
                                            width="24"
                                            height="24"
                                            viewBox="0 0 24 24"
                                            fill="none"
                                            stroke="currentColor"
                                            stroke-width="1.7"
                                            stroke-linecap="round"
                                            stroke-linejoin="round"
                                            aria-hidden="true"
                                        >
                                            <rect x="2" y="5" width="20" height="14" rx="2"/>
                                            <circle cx="12" cy="12" r="3"/>
                                            <path d="M6 12h.01M18 12h.01"/>
                                        </svg>

                                    </div>

                                    <div class="novaps-payment-name">
                                        <strong>Cash</strong>
                                        <span>Cash Payment</span>
                                    </div>

                                    <span
                                        class="novaps-payment-indicator"
                                        aria-hidden="true"
                                    ></span>

                                </div>

                                <p>
                                    Pay directly to NovaPS staff.
                                    Your order requires payment confirmation.
                                </p>

                            </label>

                        </div>

                    </fieldset>

                    <!-- Dynamic Payment Instructions -->
                    <div class="novaps-payment-instructions">

                        <div class="novaps-payment-instructions-icon">

                            <svg
                                width="20"
                                height="20"
                                viewBox="0 0 24 24"
                                fill="none"
                                stroke="currentColor"
                                stroke-width="1.7"
                                aria-hidden="true"
                            >
                                <circle cx="12" cy="12" r="9"/>
                                <path d="M12 11v5M12 8h.01"/>
                            </svg>

                        </div>

                        <div>

                            <strong>Payment Instructions</strong>

                            <p id="payment-instructions" aria-live="polite">
                                You will be redirected to the QRIS payment
                                page after checkout. Upload your payment
                                proof before the payment deadline.
                            </p>

                        </div>

                    </div>

                </div>
                <!-- End Left Column -->


                <!-- Right Column: Order Summary -->
                <div
                    id="summary"
                    class="min-w-0 rounded-xl border border-slate-200 bg-slate-50 p-5 max-[640px]:p-3.5"
                >

                    <div class="flex items-center justify-between gap-2.5 border-b border-slate-200 pb-3.5">

                        <h3 class="novaps-checkout-heading m-0">
                            Order Summary
                        </h3>

                        <span id="summary-count" class="rounded-[5px] bg-indigo-100 px-2 py-1 text-[11px] font-semibold text-indigo-700">
                            0 units
                        </span>

                    </div>

                    <!-- Empty State -->
                    <div
                        id="summary-empty"
                        class="novaps-summary-empty"
                    >

                        <svg
                            width="30"
                            height="30"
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

                        <strong>No rental units selected</strong>

                        <p>
                            Add a PlayStation console to your order.
                        </p>

                    </div>

                    <!-- Rental Items -->
                    <div
                        id="summary-rows"
                        class="grid"
                    ></div>

                    <!-- Price Breakdown -->
                    <div class="grid gap-2.5 py-3.5">

                        <div class="novaps-summary-line">
                            <span>Delivery Schedule</span>

                            <strong id="summary-schedule">
                                Rent Now
                            </strong>
                        </div>

                        <div class="novaps-summary-line">
                            <span>Rental Subtotal</span>

                            <strong id="summary-subtotal">
                                Rp0
                            </strong>
                        </div>

                        <div class="novaps-summary-line">

                            <span>Shipping Cost</span>

                            <strong id="summary-shipping-cost">
                                —
                            </strong>

                        </div>

                        <div class="novaps-summary-line">

                            <span>Payment Method</span>

                            <strong id="summary-payment-method">
                                QRIS
                            </strong>

                        </div>

                    </div>

                    <!-- Total Rental Cost -->
                    <div class="novaps-summary-total">

                        <div>
                            <span>Total Payment</span>

                            <small id="summary-total-hint">
                                Rental and shipping costs.
                            </small>

                        </div>

                        <strong id="summary-total">
                            Rp0
                        </strong>

                    </div>

                    <!-- Checkout Requirements -->
                    <div class="my-4 grid gap-2">

                        <div
                            class="novaps-checkout-check"
                            id="check-rental"
                            data-ready="false"
                        >
                            <span
                                class="novaps-check-symbol"
                                aria-hidden="true"
                            ></span>

                            <span>
                                <span>Rental units selected</span>
                                <small class="novaps-check-state">
                                    Required
                                </small>
                            </span>
                        </div>

                        <div
                            class="novaps-checkout-check"
                            id="check-identity"
                            data-ready="false"
                        >
                            <span
                                class="novaps-check-symbol"
                                aria-hidden="true"
                            ></span>

                            <span>
                                <span>Identity verified</span>
                                <small class="novaps-check-state">
                                    Required
                                </small>
                            </span>
                        </div>

                        <div
                            class="novaps-checkout-check"
                            id="check-delivery"
                            data-ready="false"
                        >
                            <span
                                class="novaps-check-symbol"
                                aria-hidden="true"
                            ></span>

                            <span>
                                <span>Delivery information completed</span>
                                <small class="novaps-check-state">
                                    Required
                                </small>
                            </span>
                        </div>

                    </div>

                    <!-- Error Message -->
                    <p
                        id="form-error"
                        class="novaps-checkout-error"
                        role="alert"
                    ></p>

                    <!-- Checkout Button -->
                    <button
                        type="submit"
                        id="checkout"
                        class="novaps-checkout-button"
                        disabled
                    >
                        Proceed to Payment
                    </button>

                    <p
                        id="checkout-hint"
                        class="novaps-checkout-hint"
                        aria-live="polite"
                    ></p>

                </div>
                <!-- End Right Column -->

            </div>

        </section>
        
      </form>
    </main>
    <script type="application/json" id="initial-order-data">
        <?= json_encode(
            [
                'customer' => $profile,
                'prices' => $prices,
                'shipping_enabled' => shipping_enabled(),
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

