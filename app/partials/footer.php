<?php
/**
 * Footer Partial untuk NovaPS
 *
 * Komponen footer yang digunakan di seluruh halaman customer-facing.
 * Menampilkan informasi brand, quick links, dan kontak WhatsApp support.
 *
 * Variabel yang diharapkan (dari bootstrap.php / helper functions):
 * - admin_whatsapp_number(): Nomor WhatsApp admin dari konfigurasi
 * - admin_whatsapp_url(): Generate URL WhatsApp dengan pesan pre-filled
 * - BASE_PATH: Path absolut root project
 */

// 1. Siapkan data kontak support sebelum render HTML
// Memanggil helper functions yang didefinisikan di app/includes/helpers.php
$supportNumber = admin_whatsapp_number();
$supportUrl = admin_whatsapp_url(
    'Halo admin NovaPS, saya ingin bertanya mengenai rental PlayStation.'
);
?>

<!-- Footer -->
<!--
    Kelas Tailwind:
    - bg-slate-950: Warna background gelap hampir hitam
    - pb-7 pt-9.5: Padding bottom/top
    - text-sm text-slate-400: Ukuran teks kecil, warna abu-abu
-->
<footer class="bg-slate-950 pb-7 pt-9.5 text-sm text-slate-400">
    <!-- Container utama dengan max-width dan center alignment -->
    <div
            class="mx-auto flex w-full max-w-262 flex-wrap justify-between gap-10 px-6"
    >
        <!-- Kolom 1: Brand Info -->
        <div class="max-w-87.5 leading-tight">
            <h4 class="mb-2 font-semibold text-white">NovaPS</h4>
            <p>
                PlayStation rental shop that offers PS3 and PS4 consoles and has a
                large selection of games you can play with friends.
            </p>
        </div>

        <!-- Kolom 2: Quick Links -->
        <div>
            <h4 class="mb-2 font-semibold text-white">Quick Link</h4>
            <ul class="grid gap-1">
                <li>
                    <a href="/index.php" class="transition-colors hover:text-white"
                    >Home</a
                    >
                </li>
                <li>
                    <a
                            href="/pages/time-remaining.php"
                            class="transition-colors hover:text-white"
                    >Time Remaining</a
                    >
                </li>
                <li>
                    <a
                            href="/pages/order-status.php"
                            class="transition-colors hover:text-white"
                    >Order Status</a
                    >
                </li>
            </ul>
        </div>

        <!-- Kolom 3: Contact Us -->
        <div class="leading-tight">
            <h4 class="mb-2 font-semibold text-white">
                Contact Us
            </h4>

            <!--
                Render WhatsApp link jika URL support tersedia.
                admin_whatsapp_url() return null jika nomor tidak dikonfigurasi di .env
            -->
            <?php if ($supportUrl !== null): ?>

                <a
                    href="<?= htmlspecialchars(
                        $supportUrl,
                        ENT_QUOTES,
                        'UTF-8'
                    ) ?>"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="transition-colors hover:text-white hover:underline"
                >
                    WA: +<?= htmlspecialchars(
                        $supportNumber,
                        ENT_QUOTES,
                        'UTF-8'
                    ) ?>
                </a>

            <?php else: ?>

                <!-- Fallback jika WhatsApp tidak dikonfigurasi -->
                <p>WhatsApp support is currently unavailable.</p>

            <?php endif; ?>

            <!-- Jam operasional -->
            <p>Time: 10:00 a.m. - 10:00 p.m.</p>

        </div>
    </div>

    <!-- Copyright notice -->
    <p class="mx-auto mt-7.5 w-full max-w-262 px-6">
        © 2026 PS Rental. All rights reserved.
    </p>
</footer>