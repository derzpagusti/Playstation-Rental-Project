<?php
/**
 * Navbar Partial untuk NovaPS (Customer-facing)
 *
 * Komponen navigasi utama yang digunakan di semua halaman customer-facing.
 * Menampilkan:
 * - Logo NovaPS dengan animasi hover
 * - Navigasi berbeda untuk user login vs guest
 * - Warning banner untuk overdue rental / unpaid late fee
 * - Modal dialog untuk memblokir order jika ada overdue/unpaid
 *
 * Variabel yang diharapkan (dari parent template / bootstrap.php):
 * - $currentPage: string identifier halaman aktif (default: 'home')
 * - $showOrderButton: bool apakah tampilkan tombol "Order Now" (default: true)
 * - $pdo: PDO instance database (untuk cek order block reason)
 * - $_SESSION['auth']: Data user session ['user_id', 'role', ...]
 *
 * Dependensi fungsi helper (dari app/includes/helpers.php & app/functions/bookings.php):
 * - customer_order_block_reason(): Cek apakah user diblokir order
 * - asset(): Generate URL asset dengan cache busting
 */

// 1. Default parameter halaman
$currentPage = $currentPage ?? 'home';
$showOrderButton = $showOrderButton ?? true;

// 2. Cek status login customer
// Pastikan role === 'customer' DAN user_id valid (> 0)
$isCustomerLoggedIn = ($_SESSION['auth']['role'] ?? null) === 'customer'
    && (int) ($_SESSION['auth']['user_id'] ?? 0) > 0;

// 3. Inisialisasi variabel untuk order block check
$orderBlockReason = null;
$hasOverdueRental = false;
$orderBlockedMessage = '';

// 4. Jika customer login, cek apakah diblokir order (overdue/unpaid late fee)
if ($isCustomerLoggedIn) {
    // Fungsi customer_order_block_reason() didefinisikan di app/functions/bookings.php
    // Return: 'overdue' | 'unpaid_late_fee' | null
    $orderBlockReason = customer_order_block_reason(
        $pdo,
        (int) $_SESSION['auth']['user_id']
    );
}

// 5. Flag apakah ada rental overdue/unpaid
$hasOverdueRental = $orderBlockReason !== null;

// 6. Generate pesan warning berdasarkan alasan block
$orderBlockedMessage = match ($orderBlockReason) {
    'overdue' =>
        'You have an overdue rental. Please return your ' .
        'PlayStation to NovaPS and settle any late fee ' .
        'before placing a new order.',

    'unpaid_late_fee' =>
        'Your PlayStation has been returned, but your ' .
        'late fee remains unpaid. Please settle the fee ' .
        'at NovaPS before placing a new order.',

    default => ''
};

// 7. Flash message flag (dari session, auto-unset setelah dibaca)
// Digunakan untuk trigger modal on page load setelah redirect
$orderBlockedFlash = ($_SESSION['order_blocked_flash'] ?? false) == true;
unset($_SESSION['order_blocked_flash']); // Consume flash, hanya tampil sekali

?>

<!-- Navbar Header -->
<!--
    Kelas Tailwind:
    - h-17: Tinggi fixed 68px (17 * 4px)
    - bg-slate-900: Background gelap
-->
<header class="h-17 bg-slate-900">
    <!-- Wrapper container dengan flex justify-between untuk logo di kiri, nav di kanan -->
    <div class="wrap flex h-full items-center justify-between">
        <!-- Logo NovaPS -->
        <a
                href="/index.php"
                aria-label="NovaPS home"
                class="group flex items-center gap-2.5 font-display text-2xl font-bold text-white transition-transform duration-150 active:scale-95"
        >
            <!--
                Icon animasi PlayStation controller
                - group-hover:rotate-[-8deg] group-hover:scale-110: Animasi putar & scale saat hover logo
                - cubic-bezier(.3,1.6,.5,1): Easing "bouncy" untuk feel playful
            -->
            <span
                    class="grid size-7.5 place-items-center rounded-[7px] bg-cyan-400 transition-transform duration-300 ease-[cubic-bezier(.3,1.6,.5,1)] group-hover:rotate-[-8deg] group-hover:scale-110"
            >
                <!-- SVG Icon: PlayStation controller silhouette -->
                <svg
                        width="20"
                        height="20"
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke="#0f172a"
                        stroke-width="2"
                        stroke-linecap="round"
                        stroke-linejoin="round"
                >
                    <rect x="2" y="6" width="20" height="12" rx="3"/>     <!-- Body controller -->
                    <path d="M6 12h4M8 10v4"/>                             <!-- D-pad kiri -->
                    <circle cx="15.5" cy="11" r=".6"/>                     <!-- Tombol kanan atas -->
                    <circle cx="17.5" cy="13" r=".6"/>                     <!-- Tombol kanan bawah -->
                </svg>
            </span>
            <!-- Text logo dengan "PS" berwarna cyan -->
            Nova<span class="text-cyan-400">PS</span>
        </a>

        <!-- NAVIGATION: Guest (belum login) -->
        <?php if (!$isCustomerLoggedIn): ?>
        <nav
                class="flex items-center gap-3 sm:gap-6"
                aria-label="Account"
        >
            <!-- Tombol Sign Up (outline style) -->
            <a
                    href="/pages/signup.php"
                    class="btn btn-outline rounded px-4.5 py-2 text-[15px] font-semibold"
            >Sign Up</a
            >
            <!-- Tombol Login (cyan primary style) -->
            <a
                    href="/pages/login.php"
                    class="btn btn-cyan rounded px-4.5 py-2 text-[15px] font-semibold"
            >Login</a
            >
        </nav>

        <!-- NAVIGATION: Customer (sudah login) -->
        <?php else: ?>

        <nav
                class="flex items-center gap-1.5 sm:gap-4.5"
                aria-label="Account"
        >
            <!-- Menu Item 1: Time Remaining -->
            <div class="group/tip relative">
                <a
                        href="/pages/time-remaining.php"
                        class="icon-btn aria-[current=page]:bg-tip"
                        aria-label="Time Remaining"
                        aria-describedby="tip-time"
                >
                    <!-- SVG Icon: Clock -->
                    <svg
                            width="24"
                            height="24"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="1.6"
                            stroke-linecap="round"
                            stroke-linejoin="round"
                            aria-hidden="true"
                    >
                        <circle cx="12" cy="12" r="10"/>         <!-- Lingkaran jam -->
                        <path d="M12 6v6l4 2"/>                    <!-- Jarum jam (12:20) -->
                    </svg
                    >
                </a>
                <!-- Tooltip hover -->
                <span id="tip-time" role="tooltip" class="tooltip"
                ><span class="block text-sm font-medium">Time Remaining</span
                ><span class="block text-xs text-sky-200"
                >See how much rental time is left</span
                ></span
                >
            </div>

            <!-- Menu Item 2: Order Status -->
            <div class="group/tip relative">
                <a
                        href="/pages/order-status.php"
                        class="icon-btn aria-[current=page]:bg-tip"
                        aria-label="Order Status"
                        aria-describedby="tip-orders"
                >
                    <!-- SVG Icon: Document/List -->
                    <svg
                            width="24"
                            height="24"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="1.6"
                            stroke-linecap="round"
                            stroke-linejoin="round"
                            aria-hidden="true"
                    >
                        <rect x="5" y="3" width="14" height="18" rx="2"/>  <!-- Kertas -->
                        <path d="M9 3h6v3H9zM9 11h6M9 15h6"/>              <!-- Garis teks -->
                    </svg
                    >
                </a>
                <!-- Tooltip hover -->
                <span id="tip-orders" role="tooltip" class="tooltip"
                ><span class="block text-sm font-medium">Order Status</span
                ><span class="block text-xs text-sky-200"
                >View your order history &amp; status</span
                ></span
                >
            </div>

            <!-- Menu Item 3: Profile Dropdown (My Account) -->
            <div class="group group/tip relative">
                <!-- Trigger button dropdown -->
                <button
                        type="button"
                        id="profileBtn"
                        class="icon-btn w-14 border-white aria-[current=page]:bg-tip"
                        aria-haspopup="true"
                        aria-expanded="false"
                        aria-label="My Account"
                        aria-describedby="tip-account"
                        <?= $currentPage === 'account' ? 'aria-current="page"' : '' ?>
                >
                    <!-- SVG Icon: User profile -->
                    <svg
                            width="24"
                            height="24"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="1.6"
                            stroke-linecap="round"
                            stroke-linejoin="round"
                            aria-hidden="true"
                    >
                        <circle cx="12" cy="8" r="4"/>                      <!-- Kepala -->
                        <path d="M4 21c0-4.4 3.6-7 8-7s8 2.6 8 7"/>        <!-- Badan/bawah -->
                    </svg>
                </button>
                <!-- Tooltip hover -->
                <span
                        id="tip-account"
                        role="tooltip"
                        class="tooltip group-data-open:hidden"
                ><span class="block text-sm font-medium">My Account</span
                ><span class="block text-xs text-sky-200"
                >View your account details</span
                ></span
                >
                <!-- Dropdown menu (CSS-only show/hide via group-data-open) -->
                <div
                        class="invisible absolute right-0 top-12.5 z-10 min-w-35 -translate-y-1.5 rounded-lg bg-white p-1.5 opacity-0 shadow-xl transition-all duration-200 group-data-open:visible group-data-open:translate-y-0 group-data-open:opacity-100"
                >
                    <!-- Link My Account -->
                    <a
                            href="/pages/account.php"
                            class="block w-full rounded-md px-3 py-2 text-left text-[15px] font-medium text-slate-800 transition-colors hover:bg-slate-100"
                    >My Account</a
                    >
                    <!-- Tombol Logout (handle via JavaScript di halaman) -->
                    <button
                            type="button"
                            id="logoutBtn"
                            class="w-full cursor-pointer rounded-md px-3 py-2 text-left text-[15px] font-medium text-slate-800 transition-colors hover:bg-slate-100"
                    >
                        Logout
                    </button>
                </div>
            </div>

            <!-- Tombol Order Now (conditional via $showOrderButton) -->
            <?php if ($showOrderButton): ?>
            <a
                    href="/pages/order-form.php"
                    data-order
                    class="btn btn-cyan px-3 py-1.75 text-[15px] sm:px-4.5 sm:text-lg"
            >Order Now</a>
            <?php endif; ?>

        </nav>
        <?php endif; ?>
    </div>
</header>

<!-- OVERDUE WARNING BANNER (Inline banner di bawah navbar) -->
<!-- Tampil hanya jika $hasOverdueRental === true -->
<?php if ($hasOverdueRental): ?>
    <div
        id="overdue-warning"
        role="alert"                                    <!-- Live region untuk screen reader -->
        style="
            background:#b91c1c;                         <!-- Red-700 background -->
            color:#fff;
            padding:14px 20px;
        "
    >
        <div
            class="wrap"
            style="
                display:flex;
                align-items:flex-start;
                gap:12px;
            "
        >
            <!-- Icon warning -->
            <span aria-hidden="true">⚠</span>

            <div>
                <!-- Title dynamic berdasarkan reason -->
                <strong>
                    <?= $orderBlockReason === 'overdue' ? 'You have an overdue rental!' : 'You have an unpaid late fee!' ?>
                </strong>

                <!-- Pesan detail -->
                <p style="margin:4px 0 8px">
                        <?= htmlspecialchars($orderBlockedMessage, ENT_QUOTES, 'UTF-8') ?>
                </p>

                <!-- Link ke halaman time remaining -->
                <a
                    href="/pages/time-remaining.php"
                    style="
                        color:#fff;
                        font-weight:600;
                        text-decoration:underline;
                    "
                >
                    View Time Remaining
                </a>
            </div>
        </div>
    </div>
<?php endif; ?>


<!-- OVERDUE MODAL DIALOG -->
<!--
    Modal ini ditampilkan jika user mencoba akses /pages/order-form.php
    saat memiliki overdue/unpaid late fee.
    JavaScript di bawah handle: buka modal on click order, trap focus, ESC to close.
-->
<?php if ($isCustomerLoggedIn): ?>

<div
    id="overdue-order-modal"
    class="overdue-modal"
    role="dialog"
    aria-modal="true"
    aria-labelledby="overdue-modal-title"
    aria-describedby="overdue-modal-description"
    aria-hidden="true"
>
    <div class="overdue-modal-card">
        <!-- Icon warning di modal -->
        <div class="overdue-modal-icon">
            <svg
                width="28"
                height="28"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="1.8"
                stroke-linecap="round"
                stroke-linejoin="round"
                aria-hidden="true"
            >
                <path d="M12 3 2 21h20L12 3Z"/>          <!-- Segitiga warning -->
                <path d="M12 9v5"/>                       <!-- Garis vertikal -->
                <path d="M12 17h.01"/>                    <!-- Titik di bawah -->
            </svg>
        </div>

        <!-- Title dynamic -->
        <h2 id="overdue-modal-title" class="overdue-modal-title">
            <?= $orderBlockReason === 'unpaid_late_fee' ? 'Unpaid Late Fee' : 'Rental Overdue' ?>
        </h2>

        <!-- Description -->
        <p id="overdue-modal-description" class="overdue-modal-description">
                <?= htmlspecialchars($orderBlockedMessage, ENT_QUOTES, 'UTF-8') ?>
        </p>

        <!-- Actions: Cancel + View Time Remaining -->
        <div class="overdue-modal-actions">
            <button
                type="button"
                id="overdue-modal-cancel"
                class="overdue-modal-cancel"
            >
                Cancel
            </button>

            <a
                href="/pages/time-remaining.php"
                class="overdue-modal-primary"
            >
                Time Remaining
            </a>
        </div>
    </div>
</div>

<!-- JAVASCRIPT: Modal Logic (IIFE - Immediately Invoked Function Expression) -->
<script>
(() => {
    "use strict";

    // 1. Flag dari PHP: apakah user diblokir & apakah perlu auto-show flash
    const blocked = <?= $hasOverdueRental ? 'true' : 'false' ?>;
    const showFlash = <?= $orderBlockedFlash ? 'true' : 'false' ?>;

    // 2. Elemen DOM
    const modal = document.getElementById("overdue-order-modal");
    const cancelButton = document.getElementById("overdue-modal-cancel");
    let previousFocus = null; // Simpan focus sebelum modal buka (accessibility)

    // 3. Fungsi buka modal
    function openModal() {
        if (!modal || modal.hasAttribute("data-open")) {
            return; // Sudah buka
        }

        previousFocus = document.activeElement; // Simpan focus saat ini

        modal.setAttribute("data-open", "");
        modal.setAttribute("aria-hidden", "false");

        // Lock scroll body
        document.body.style.overflow = "hidden";

        // Focus ke tombol Cancel (accessibility)
        cancelButton.focus();
    }

    // 4. Fungsi tutup modal
    function closeModal() {
        if (!modal) return;

        modal.removeAttribute("data-open");
        modal.setAttribute("aria-hidden", "true");

        // Unlock scroll body
        document.body.style.overflow = "";

        // Kembalikan focus ke elemen sebelumnya
        previousFocus?.focus();
    }

    // 5. Event listener: tombol Cancel
    cancelButton?.addEventListener("click", closeModal);

    // 6. Event listener: click di backdrop (outside modal)
    modal?.addEventListener("click", event => {
        if (event.target === modal) {
            closeModal();
        }
    });

    // 7. Keyboard navigation: ESC to close, Tab trap
    document.addEventListener("keydown", event => {
        if (!modal?.hasAttribute("data-open")) {
            return;
        }

        // ESC key
        if (event.key === "Escape") {
            event.preventDefault();
            closeModal();
        }

        // Tab key: trap focus di dalam modal
        if (event.key === "Tab") {
            const primary = modal.querySelector(".overdue-modal-primary");

            // Shift+Tab dari Cancel -> ke Primary
            if (
                event.shiftKey &&
                document.activeElement === cancelButton
            ) {
                event.preventDefault();
                primary.focus();
            }
            // Tab dari Primary -> ke Cancel
            else if (
                !event.shiftKey &&
                document.activeElement === primary
            ) {
                event.preventDefault();
                cancelButton.focus();
            }
        }
    });

    // 8. Intercept click ke Order Form jika blocked
    // Gunakan capture phase (true) untuk intercept sebelum event handler lain
    if (blocked) {
        document.addEventListener("click", event => {
            const link = event.target.closest("a[href]");
            if (!link) return;

            const url = new URL(link.href, location.href);

            // Cek apakah link menuju order-form.php di origin yang sama
            if (
                url.origin === location.origin &&
                url.pathname === "/pages/order-form.php"
            ) {
                event.preventDefault();
                event.stopImmediatePropagation();
                openModal();
            }
        }, true); // capture phase
    }

    // 9. Auto-show modal jika flash message (setelah redirect dari order attempt)
    if (showFlash) {
        if (document.readyState === "loading") {
            // DOM belum ready, tunggu DOMContentLoaded
            document.addEventListener(
                "DOMContentLoaded",
                openModal,
                { once: true }
            );
        } else {
            // DOM sudah ready, buka langsung
            openModal();
        }
    }
})();
</script>
<?php endif; ?>