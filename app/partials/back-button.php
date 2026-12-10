<?php
/**
 * Back Button Partial untuk NovaPS
 *
 * Komponen tombol "Back" reusable yang digunakan di berbagai halaman
 * (detail order, form, account, admin pages, dll) untuk navigasi kembali.
 *
 * Variabel yang diharapkan (dari parent template, semua optional dengan default):
 * - $backUrl: string URL tujuan kembali (default: '/index.php')
 * - $backText: string teks tombol (default: 'Back to Home')
 *
 * Keamanan:
 * - $backUrl dan $backText di-escape dengan htmlspecialchars() sebelum output
 * - Mencegah XSS jika variabel berasal dari user input
 *
 * Styling:
 * - Class CSS: .novaps-back-button (definisi di global stylesheet)
 * - Flex layout dengan gap, icon SVG chevron left
 * - Hover/focus states untuk accessibility
 *
 * Penggunaan:
 *   // Default (Back to Home)
 *   include __DIR__ . '/partials/back-button.php';
 *
 *   // Custom URL & text
 *   $backUrl = '/pages/order-status.php';
 *   $backText = 'Back to Orders';
 *   include __DIR__ . '/partials/back-button.php';
 *
 *   // Di halaman admin
 *   $backUrl = '/admin/dashboard.php';
 *   $backText = 'Back to Dashboard';
 *   include __DIR__ . '/partials/back-button.php';
 */

// 1. Default parameter dengan null coalescing operator
// Jika parent tidak set variabel, gunakan default aman
$backUrl = $backUrl ?? '/index.php';
$backText = $backText ?? 'Back to Home';
?>

<!-- Back Button Component -->
<!--
    Link anchor (bukan button) untuk navigasi sejati (SEO, history, accessibility)
    Class: novaps-back-button (style di assets/css/components.css)
    - display: inline-flex, align-items: center, gap
    - padding, rounded, font-medium
    - hover: bg-slate-100 (light) / bg-slate-800 (dark)
    - focus-visible: ring untuk keyboard navigation
-->
<a
    href="<?= htmlspecialchars($backUrl, ENT_QUOTES, 'UTF-8') ?>"
    class="novaps-back-button"
>
    <!-- SVG Icon: Chevron Left (Back arrow) -->
    <!--
        viewBox 0 0 24 24: Standard icon size
        stroke="currentColor": Warna mengikuti teks (inherit)
        stroke-width="1.8": Ketebalan garis optimal untuk size 18x18
        aria-hidden="true": Sembunyikan dari screen reader (teks sudah ada di <span>)
    -->
    <svg
        width="18"
        height="18"
        viewBox="0 0 24 24"
        fill="none"
        stroke="currentColor"
        stroke-width="1.8"
        stroke-linecap="round"
        stroke-linejoin="round"
        aria-hidden="true"
    >
        <!-- Path 1: Panah ke kiri atas & bawah (chevron) -->
        <path d="m12 19-7-7 7-7"/>
        <!-- Path 2: Garis horizontal dari kiri ke kanan -->
        <path d="M5 12h14"/>
    </svg>

    <!-- Teks tombol (sudah escaped) -->
    <span>
        <?= htmlspecialchars($backText, ENT_QUOTES, 'UTF-8') ?>
    </span>
</a>