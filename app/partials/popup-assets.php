<?php
/**
 * Popup Assets Partial untuk NovaPS
 *
 * Include file untuk memuat aset (CSS & JS) library SweetAlert2 dan custom popup.js.
 * Digunakan di halaman-halaman yang memerlukan dialog/alert interaktif (SweetAlert2).
 *
 * Fungsi asset() digunakan untuk generate URL dengan cache busting (version query string).
 * Didefinisikan di: app/includes/assets.php
 *
 * Struktur file yang dimuat:
 * - sweetalert2.min.css: Style SweetAlert2 (cdn/vendor lokal)
 * - popup.css: Custom style override/tambah untuk SweetAlert2 NovaPS
 * - sweetalert2.min.js: Library SweetAlert2 core
 * - popup.js: Wrapper/helper functions NovaPS untuk SweetAlert2 (confirm, toast, dll)
 */

?>

<!-- SweetAlert2 CSS (Vendor) -->
<!--
    sweetalert2.min.css: Style default SweetAlert2 (modal, buttons, animations)
    Disimpan di public/assets/vendor/sweetalert2/ untuk offline/self-hosted
-->
<link rel="stylesheet" href="<?= asset('/assets/vendor/sweetalert2/sweetalert2.min.css') ?>">

<!-- Custom Popup CSS (NovaPS) -->
<!--
    popup.css: Customisasi tema NovaPS untuk SweetAlert2
    - Warna brand (cyan/slate)
    - Animasi custom
    - Responsive adjustments
-->
<link rel="stylesheet" href="<?= asset('/assets/css/popup.css') ?>">

<!-- SweetAlert2 JS (Vendor) -->
<!--
    sweetalert2.min.js: Library SweetAlert2 core (ES module / UMD)
    Attribute defer: script dieksekusi setelah HTML parse selesai (sebelum DOMContentLoaded)
    Urutan load: vendor dulu, baru custom wrapper (popup.js)
-->
<script src="<?= asset('/assets/vendor/sweetalert2/sweetalert2.min.js') ?>" defer></script>

<!-- Custom Popup JS (NovaPS) -->
<!--
    popup.js: Helper functions NovaPS wrapper SweetAlert2
    Fungsi utama:
    - swalConfirm(): Dialog konfirmasi standar (delete, logout, dll)
    - swalToast(): Toast notification (success, error, info, warning)
    - swalLoading(): Loading spinner modal
    - swalError(): Error modal dengan detail
    - swalSuccess(): Success modal dengan auto-close
    Semua fungsi return Promise untuk chaining/async-await
-->
<script src="<?= asset('/assets/js/shared/popup.js') ?>" defer></script>