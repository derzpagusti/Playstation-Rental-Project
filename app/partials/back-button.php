<?php
/**
 * @file back-button.php
 * @description Dokumentasi inline untuk file back-button.php
 * 
 * Catatan: Kode asli dipertahankan 100%, hanya ditambahkan dokumentasi komentar inline.
 * @author NovaPS Team
 * @version 1.0.0
 */

$backUrl = $backUrl ?? '/index.php';
$backText = $backText ?? 'Back to Home';
?>

<a
    href="<?= htmlspecialchars($backUrl, ENT_QUOTES, 'UTF-8') ?>"
    class="novaps-back-button"
>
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
        <path d="m12 19-7-7 7-7"/>
        <path d="M5 12h14"/>
    </svg>

    <span>
        <?= htmlspecialchars($backText, ENT_QUOTES, 'UTF-8') ?>
    </span>
</a>