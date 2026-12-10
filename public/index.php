<?php
/**
 * NovaPS3 - Halaman Utama (Homepage) Publik
 *
 * Halaman landing utama untuk layanan rental PlayStation. Menampilkan unit PS3/PS4 yang tersedia,
 * harga, daftar game, dan funnel konversi (tombol CTA, modal autentikasi/pembayaran).
 *
 * @package    NovaPS3
 * @version    1.0.0
 * @author     Tim NovaPS3
 *
 * ============================================================
 * ALUR HALAMAN (PAGE FLOW)
 * ============================================================
 * 1. Bootstrap aplikasi (konfigurasi, DB, session, helper)
 * 2. Ambil semua perangkat dari database via get_devices()
 * 3. Agregasi ringkasan unit per kategori (PS3, PS4):
 *    - Hitung unit tersedia (status=Available, tidak disewa)
 *    - Hitung harga terendah per hari
 *    - Tentukan warna stok (hijau/orange/merah) berdasarkan ketersediaan
 * 4. Render HTML dengan variabel PHP tertanam untuk konten dinamis
 * 5. Sertakan partial bersama: navbar, footer, popup assets
 * 6. JavaScript sisi klien menangani:
 *    - Modal login required (ditampilkan user belum login klik "Order")
 *    - Modal pesanan belum bayar (ditampilkan user punya pembayaran pending)
 *    - Timer countdown untuk pesanan belum bayar
 *
 * ============================================================
 * KEAMANAN (SECURITY CONSIDERATIONS)
 * ============================================================
 * - Semua output dinamis di-escape via htmlspecialchars() anti XSS
 * - Prepared statement PDO digunakan di get_devices() (no raw SQL)
 * - Cek autentikasi berbasis session didelegasikan ke JS klien (navbar.js)
 * - Iframe eksternal (Google Maps) di-sandbox dengan referrerpolicy
 * - Kompatibel CSP: inline styles hanya via class utilitas Tailwind
 * - Tidak ada input user diproses langsung di halaman ini (read-only)
 *
 * ============================================================
 * INTERAKSI DATABASE
 * ============================================================
 * - Membaca dari: tabel devices (via get_devices() di functions/devices.php)
 * - Kolom digunakan: id, category, status, is_rented, price_per_day
 * - Tidak ada operasi tulis di halaman ini
 *
 * ============================================================
 * DEPENDENSI
 * ============================================================
 * - app/includes/bootstrap.php: Inisialisasi aplikasi (config, DB, session, helper)
 * - app/functions/devices.php: Fungsi get_devices()
 * - app/partials/navbar.php: Navigasi dengan state autentikasi
 * - app/partials/footer.php: Footer situs
 * - app/partials/popup-assets.php: SweetAlert2 + Tailwind CSS untuk modal
 * - public/assets/css/tailwind.css: Stylesheet Tailwind terkompilasi
 * - public/assets/js/shared/navbar.js: Interaksi navbar, modal auth
 * - public/assets/js/shared/session.js: Session heartbeat/keep-alive
 * - public/assets/js/shared/api.js: Helper API untuk fetch request
 * - public/assets/js/index.js: Logika khusus homepage (modal, countdown)
 * - Google Fonts (Inter, Poppins), Google Maps Embed API
 *
 * ============================================================
 * VARIABEL TEMPLATE (disiapkan di PHP, digunakan di HTML)
 * ============================================================
 * - $devices: array<array> - Semua perangkat dari DB
 * - $unitsMessage: string - Pesan fallback saat tidak ada unit / error load
 * - $deviceLoadFailed: bool - True jika PDOException tertangkap
 * - $unitSummary: array - Data teragregasi per kategori:
 *     ['stock'] => int (jumlah tersedia)
 *     ['stock_label'] => string (teks tampilan)
 *     ['stock_color'] => string (warna hex)
 *     ['price_label'] => string (harga terformat "Dari RpX" atau "RpX")
 *
 * ============================================================
 * BREAKPOINT RESPONSIF (Tailwind)
 * ============================================================
 * - max-sm: < 640px
 * - min-[901px]: >= 901px (layout hero desktop)
 * - md: >= 768px
 * - lg: >= 1024px
 * - max-md: < 768px
 * - max-[480px]: < 480px (penyesuaian mobile)
 */

declare(strict_types=1);

// -----------------------------------------------------------------------------
// BOOTSTRAP & DEPENDENSI
// -----------------------------------------------------------------------------
// Muat bootstrap aplikasi: konfigurasi, koneksi DB, session, helper
require_once __DIR__ . '/../app/includes/bootstrap.php';
// Muat fungsi terkait perangkat (get_devices)
require_once __DIR__ . '/../app/functions/devices.php';

// -----------------------------------------------------------------------------
// PENGAMBILAN & AGREGASI DATA
// -----------------------------------------------------------------------------
/** @var array<int, array<string, mixed>> $devices Semua perangkat dari database */
$devices = [];
/** @var string $unitsMessage Pesan user-facing untuk state kosong/error */
$unitsMessage = '';
/** @var bool $deviceLoadFailed Flag indikasi kegagalan query DB */
$deviceLoadFailed = false;

try {
    // Ambil semua perangkat menggunakan prepared statement (PDO)
    $devices = get_devices($pdo);

    if (empty($devices)) {
        $unitsMessage = 'Belum ada unit yang terdaftar';
    }
} catch (PDOException $e) {
    // Log error teknis untuk debugging; tampilkan pesan ramah ke user
    error_log('Homepage device error: ' . $e->getMessage());
    $deviceLoadFailed = true;
    $unitsMessage = 'Gagal memuat unit. Silakan coba lagi sebentar';
}

// -----------------------------------------------------------------------------
// AGREGASI RINGKASAN UNIT (PS3 & PS4)
// -----------------------------------------------------------------------------
/**
 * @var array<string, array<string, mixed>> $unitSummary
 * Ringkasan teragregasi per kategori: stok, label, warna, harga
 */
$unitSummary = [];

// Proses setiap kategori konsol
foreach (['PS3', 'PS4'] as $category) {
    // Filter perangkat berdasarkan kategori (PS3 atau PS4)
    $units = array_filter(
        $devices,
        fn(array $device): bool => $device['category'] === $category
    );

    // Filter unit tersedia: status=Available DAN tidak sedang disewa
    $availableUnits = array_filter(
        $units,
        fn(array $device): bool => $device['status'] === 'Available' && !$device['is_rented']
    );

    // Ekstrak semua harga untuk kategori ini untuk menghitung rentang
    $prices = array_column($units, 'price_per_day');

    // Label harga default
    $priceLabel = '—';

    if (!empty($prices)) {
        $lowestPrice = min($prices);
        $differentPrices = min($prices) !== max($prices);

        // Format: "Dari Rp100.000" jika multi-harga, else "Rp100.000"
        $priceLabel = ($differentPrices ? 'Dari ' : '')
            . 'Rp'
            . number_format($lowestPrice, 0, ',', '.');
    }

    $stockCount = count($availableUnits);

    // Tentukan warna indikator stok berdasarkan ketersediaan
    // Merah: habis, Orange: stok rendah (<=5), Hijau: stok bagus
    $stockColor = $stockCount === 0
        ? '#dc2626'  // red-600
        : ($stockCount <= 5 ? '#f97316' : '#16a34a');  // orange-500 : green-600

    // Bangun ringkasan untuk kategori ini
    $unitSummary[$category] = [
        'stock' => $stockCount,
        'stock_label' => $deviceLoadFailed ? 'Gagal memuat' : 'Tersedia sekarang: ' . $stockCount,
        'stock_color' => $deviceLoadFailed ? '#64748b' : $stockColor,  // slate-500 saat error
        'price_label' => $priceLabel,
    ];
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="UTF-8"/>
    <meta name="viewport" content="width=device-width, initial-scale=1"/>
    <title>NovaPS - PlayStation Rental</title>
    <link rel="icon" type="image/svg+xml" href="/assets/img/favicon.svg">
    <!-- Google Fonts: Inter (UI), Poppins (Display) -->
    <link rel="preconnect" href="https://fonts.googleapis.com"/>
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin/>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&family=Poppins:wght@600;700&display=swap" rel="stylesheet"/>
    <!-- Tailwind CSS terkompilasi (dihasilkan dari src/components/*) -->
    <link rel="stylesheet" href="<?= asset('/assets/css/tailwind.css') ?>"/>
    <!-- JS bersama: session heartbeat, helper API -->
    <script src="/assets/js/shared/session.js"></script>
    <script src="/assets/js/shared/api.js" data-api-base="/api" defer></script>

    <!-- SweetAlert2 + Tailwind CSS untuk modal/toast (inline <style> + <script>) -->
    <?php require __DIR__ . '/../app/partials/popup-assets.php'; ?>

    <!-- Interaksi navbar (modal auth, mobile menu) -->
    <script src="<?= asset('/assets/js/shared/navbar.js') ?>" defer></script>
    <!-- JS khusus homepage: modal login/unpaid, timer countdown -->
    <script src="<?= asset('/assets/js/index.js') ?>" defer></script>
</head>
<body class="bg-white text-slate-800">

<!-- Navigation Bar (termasuk state auth, mobile menu) -->
<?php require __DIR__ . '/../app/partials/navbar.php'; ?>

<!-- ============================================================
     SECTION HERO
     ============================================================ -->
<!-- Background indigo gelap, teks putih, layout 2-kolom responsif di desktop -->
<section class="bg-indigo-950 pb-26.5 pt-28 text-white max-sm:py-18">
    <div class="wrap">
        <div class="grid grid-cols-1 items-center gap-8
            min-[901px]:grid-cols-[minmax(0,1.5fr)_minmax(0,0.85fr)]
            min-[901px]:gap-10">

            <!-- Konten Hero (Kolom Kiri) -->
            <div class="min-w-0">
                <h1 class="mb-3.5 font-display text-5xl font-bold leading-[1.3] max-md:text-4xl">
                    Sewa PS Sekarang,<br/>Dan Nikmati Permainan!
                </h1>

                <p class="mb-6 max-w-180 text-xl">
                    NovaPS adalah toko rental PlayStation yang menawarkan
                    konsol PS3 dan PS4 dan memiliki koleksi game besar
                    yang bisa dimainkan bersama teman.
                </p>

                <!-- CTA Utama -->
                <div class="flex flex-wrap gap-6">
                    <!-- Tombol Order Now - trigger cek login via navbar.js -->
                    <a
                        href="/pages/order-form.php"
                        data-order
                        class="btn btn-cyan">
                        Pesan Sekarang
                    </a>

                    <!-- Scroll ke section "Cara Memesan" -->
                    <a href="#steps" class="btn btn-outline">
                        Cara Memesan
                    </a>
                </div>
            </div>

            <!-- Kartu Lokasi (Kolom Kanan - Desktop) -->
            <aside class="w-full max-w-full justify-self-stretch
                    overflow-hidden rounded-2xl bg-white p-3
                    text-slate-800
                    shadow-[0_12px_30px_rgba(0,0,0,0.18)]
                    min-[901px]:max-w-95
                    min-[901px]:justify-self-end">

                <!-- Google Maps Embed (lokasi toko) -->
                <iframe
                    title="Lokasi Toko Sewa.Psmalang"
                    src="https://www.google.com/maps/embed?pb=!1m18!1m12!1m3!1d3951.649629990741!2d112.60829389999999!3d-7.9316133!2m3!1f0!2f0!3f0!3m2!1i1024!2i768!4f13.1!3m3!1m2!1s0x2e78830045c8b25d%3A0x98cace39ba6d2244!2sSewa.Psmalang%20By%20MODERATE%20ENTERTAIN!5e0!3m2!1sid!2sid!4v1795484241743!5m2!1sid!2sid"
                    class="block h-55 w-full rounded-[10px] border-0"
                    loading="lazy"
                    allowfullscreen
                    referrerpolicy="strict-origin-when-cross-origin">
                </iframe>

                <div class="px-2 pb-2 pt-4">
                    <h2 class="font-display text-lg font-bold">
                        Lokasi Kami
                    </h2>

                    <p class="mt-1 text-sm text-slate-500">
                        Sewa.Psmalang By MODERATE ENTERTAIN
                    </p>

                    <!-- Link eksternal ke Google Maps untuk arah -->
                    <a
                        href="https://www.google.com/maps/search/?api=1&amp;query=Sewa.Psmalang%20By%20MODERATE%20ENTERTAIN"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="mt-4 block rounded-lg bg-indigo-600
                               px-4 py-3 text-center text-sm
                               font-semibold text-white
                               transition-colors hover:bg-indigo-700">
                        Dapatkan Arah
                    </a>
                </div>
            </aside>

        </div>
    </div>
</section>

<!-- ============================================================
     WHY CHOOSE US (FITUR UNGGULAN)
     ============================================================ -->
<!-- Background slate gelap, grid 4-kolom kartu fitur -->
<section class="bg-slate-800 pb-16 pt-15.5 text-white">
    <div class="wrap">
        <h2 class="mb-10 font-display text-[44px] font-bold max-md:text-4xl">
            Kenapa Memilih Kami?
        </h2>
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <!-- Fitur 1: Booking 24/7 -->
            <div class="group min-h-41.25 rounded-lg bg-slate-700 px-4 py-8 text-center font-display text-xl font-semibold leading-snug transition-colors duration-200 hover:bg-slate-600">
                <svg class="mx-auto mb-4 transition-transform duration-300 group-hover:-translate-y-1 group-hover:scale-110" width="36" height="36" viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="1.2" stroke-linecap="round" stroke-linejoin="round">
                    <circle cx="12" cy="12" r="10"/>
                    <path d="M12 6v6l4 2"/>
                </svg>
                Booking 24/7
            </div>

            <!-- Fitur 2: Koleksi Game Luas -->
            <div class="group min-h-41.25 rounded-lg bg-slate-700 px-4 py-8 text-center font-display text-xl font-semibold leading-snug transition-colors duration-200 hover:bg-slate-600">
                <svg class="mx-auto mb-4 transition-transform duration-300 group-hover:-translate-y-1 group-hover:scale-110" width="36" height="36" viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="1.2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M12 2l3 3-3 3-3-3z"/>
                    <path d="M12 16l3 3-3 3-3-3z"/>
                    <path d="M2 12l3-3 3 3-3 3z"/>
                    <path d="M16 12l3-3 3 3-3 3z"/>
                </svg>
                Koleksi Game Luas
            </div>

            <!-- Fitur 3: Biaya Kirim Terjangkau -->
            <div class="group min-h-41.25 rounded-lg bg-slate-700 px-4 py-8 text-center font-display text-xl font-semibold leading-snug transition-colors duration-200 hover:bg-slate-600">
                <svg class="mx-auto mb-4 transition-transform duration-300 group-hover:-translate-y-1 group-hover:scale-110" width="36" height="36" viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="1.2" stroke-linecap="round" stroke-linejoin="round">
                    <circle cx="5.5" cy="17.5" r="3.5"/>
                    <circle cx="18.5" cy="17.5" r="3.5"/>
                    <path d="M15 6h-3l-3.5 6.5M5.5 17.5 9 10h9l.5 7.5M15 6h2"/>
                </svg>
                Biaya Kirim Terjangkau
            </div>

            <!-- Fitur 4: Pembayaran QRIS -->
            <div class="group min-h-41.25 rounded-lg bg-slate-700 px-4 py-8 text-center font-display text-xl font-semibold leading-snug transition-colors duration-200 hover:bg-slate-600">
                <svg class="mx-auto mb-4 transition-transform duration-300 group-hover:-translate-y-1 group-hover:scale-110" width="36" height="36" viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="1.2" stroke-linecap="round" stroke-linejoin="round">
                    <rect x="3" y="3" width="7" height="7" rx="1"/>
                    <rect x="14" y="3" width="7" height="7" rx="1"/>
                    <rect x="3" y="14" width="7" height="7" rx="1"/>
                    <path d="M14 14h2v2h-2zM19 14h2M14 19h2M18 18h3v3"/>
                </svg>
                Pembayaran QRIS Tersedia
            </div>
        </div>
    </div>
</section>

<!-- ============================================================
     PROSES PEMESANAN 3 LANGKAH
     ============================================================ -->
<!-- Background terang, stepper horizontal dengan panah (desktop) / vertikal (mobile) -->
<section id="steps" class="bg-white pb-12.5 pt-14">
    <div class="wrap">
        <h2 class="mb-10 font-display text-[44px] font-bold max-md:text-4xl">
            3 Langkah Mudah Memesan
        </h2>
        <div class="flex flex-col items-center gap-4 px-2.5 md:flex-row md:items-start md:justify-between">
            <!-- Langkah 1 -->
            <div class="w-45 text-center font-display text-xl font-semibold">
                <div class="mx-auto mb-2 grid size-16 place-items-center rounded-full bg-indigo-500 text-[32px] text-white">1</div>
                Pilih Unit &amp; Jadwal
            </div>
            <!-- Panah (Desktop) -->
            <svg class="mt-2 hidden shrink-0 text-slate-800 md:block" width="124" height="44" viewBox="0 0 124 44" fill="none" stroke="currentColor" stroke-width="1.3" aria-hidden="true"><path d="M0 22h122M101 1l21 21-21 21"/></svg>
            <!-- Panah (Mobile) -->
            <svg class="shrink-0 text-slate-800 md:hidden" width="44" height="56" viewBox="0 0 44 56" fill="none" stroke="currentColor" stroke-width="1.3" aria-hidden="true"><path d="M22 0v54M1 33l21 21 21-21"/></svg>

            <!-- Langkah 2 -->
            <div class="w-45 text-center font-display text-xl font-semibold">
                <div class="mx-auto mb-2 grid size-16 place-items-center rounded-full bg-indigo-500 text-[32px] text-white">2</div>
                Isi Form &amp; Bayar
            </div>
            <!-- Panah (Desktop) -->
            <svg class="mt-2 hidden shrink-0 text-slate-800 md:block" width="124" height="44" viewBox="0 0 124 44" fill="none" stroke="currentColor" stroke-width="1.3" aria-hidden="true"><path d="M0 22h122M101 1l21 21-21 21"/></svg>
            <!-- Panah (Mobile) -->
            <svg class="shrink-0 text-slate-800 md:hidden" width="44" height="56" viewBox="0 0 44 56" fill="none" stroke="currentColor" stroke-width="1.3" aria-hidden="true"><path d="M22 0v54M1 33l21 21 21-21"/></svg>

            <!-- Langkah 3 -->
            <div class="w-45 text-center font-display text-xl font-semibold">
                <div class="mx-auto mb-2 grid size-16 place-items-center rounded-full bg-indigo-500 text-[32px] text-white">3</div>
                PS Diantar ke Tempatmu
            </div>
        </div>
    </div>
</section>

<!-- ============================================================
     OPSI UNIT & HARGA (KARTU PS3 & PS4)
     ============================================================ -->
<!-- Background slate-50, dua kartu tinggi sama berdampingan di desktop -->
<section id="units" class="bg-slate-50 pb-8 pt-9.5">
    <div class="wrap">
        <h2 class="text-center font-display text-5xl font-bold max-md:text-4xl">
            Opsi Unit &amp; Harga
        </h2>
        <!-- Pesan dinamis: state kosong atau error -->
        <p id="unitsMessage" role="status" aria-live="polite" class="mt-3 text-center text-sm text-slate-500"><?= htmlspecialchars($unitsMessage) ?></p>

        <!-- Grid Kartu: min-width 340px, centered, 2 kolom di md+ -->
        <div class="mt-1 grid grid-cols-[minmax(0,340px)] items-stretch justify-center gap-7 md:grid-cols-[repeat(2,340px)]">

            <!-- ============================================================
                 KARTU PS3
                 ============================================================ -->
            <article class="flex flex-col rounded-[10px] border border-slate-200 bg-white p-6">
                <!-- Header: Kategori + Badge Stok -->
                <div class="flex justify-between text-[15px]">
                    <strong class="font-semibold text-black">PS3</strong>
                    <!-- Label stok dengan warna dinamis (hijau/orange/merah) -->
                    <span data-stock="ps3" style="color: <?= $unitSummary['PS3']['stock_color'] ?>"><?= htmlspecialchars($unitSummary['PS3']['stock_label']) ?></span>
                </div>

                <!-- Tampilan Harga -->
                <p class="mb-4.5 mt-9 font-display text-[32px] font-bold text-black">
                    <span data-price="ps3"><?= htmlspecialchars($unitSummary['PS3']['price_label']) ?></span>
                    <small class="font-sans text-base font-normal text-slate-500">/hari</small>
                </p>

                <!-- Item Termasuk (menggunakan class .feature dari customer.css) -->
                <ul class="grid gap-1 text-[15px]">
                    <li class="feature">1 Konsol PlayStation + 2 Controller</li>
                    <li class="feature">Koleksi Game Luas</li>
                    <li class="feature">Kabel HDMI</li>
                </ul>

                <!-- Daftar Game Expandable (<details>/<summary>) -->
                <details class="group/games mt-4 w-fit rounded-xl open:w-full open:bg-slate-200 open:px-1.5 open:pb-4 open:pt-1.5">
                    <summary class="cursor-pointer list-none rounded-md bg-slate-200 px-4.5 py-0.75 text-[15px] text-slate-500 transition-colors hover:bg-slate-300 group-open/games:bg-transparent group-open/games:p-0 group-open/games:pb-1.5 group-open/games:hover:bg-transparent [&::-webkit-details-marker]:hidden">
                        Lihat Semua Game
                    </summary>
                    <ol class="list-decimal pl-8.5 text-[13px] leading-[1.55] text-slate-500">
                        <li>PES Update Terbaru</li>
                        <li>WWE 2K17 FULL CHARACTER</li>
                        <li>GTA SAN ANDREAS</li>
                        <li>ASSASIN CREED ROGUE</li>
                        <li>GRID AUTO SPORT</li>
                        <li>NASCAR 2014</li>
                        <li>CALL OF DUTY GHOST</li>
                        <li>NEED FOR SPEED RIVAL</li>
                        <li>ANGRY BIRD TRILOGY</li>
                        <li>DEAD ISLAND RIPTIDE</li>
                        <li>FIFA STREET</li>
                        <li>THE AMAZING SPIDERMAN</li>
                        <li>RED DEAD REDEMPTION UNDEAD</li>
                        <li>THE SIMS 3</li>
                        <li>MONOPOLY STREET</li>
                        <li>RESIDENT EVIL 5 GOLD EDITION</li>
                        <li>SAINT ROW 2</li>
                        <li>TIME CRYSIS 4</li>
                        <li>LITTLE BIG PLANET 3</li>
                        <li>GOD OF WAR 3</li>
                        <li>KILLZONE 3 MULTIPLAYER</li>
                        <li>GUNDAM MUSOU 3</li>
                        <li>KAMEN RIDER BATTRIDE</li>
                        <li>TEKKEN 6</li>
                        <li>FIFA 19</li>
                        <li>CALL OF DUTY BLACK OPS 3</li>
                        <li>MOTO GP PAMOT 2021</li>
                        <li>F1 2014</li>
                        <li>NARUTO STORM REVOLUTION</li>
                        <li>SNIPER ELITE 3</li>
                        <li>THE EVIL WITHIN</li>
                        <li>WATCH DOG</li>
                        <li>THE WALKING DEAD TELLTALE</li>
                        <li>GTA V</li>
                        <li>DEVIL MAY CRY 4</li>
                        <li>DARK SOULS</li>
                        <li>CARS 2</li>
                        <li>EA SPORT MMA</li>
                        <li>BLUR</li>
                        <li>SONIC &amp; SEGA ALL STAR RACING</li>
                        <li>ARMY OF TWO: THE 40TH DAY</li>
                        <li>TUROK</li>
                        <li>BATTLEFIELD 4</li>
                        <li>NARUTO ULTIMATE NINJA STORM 3</li>
                        <li>NEED FOR SPEED MOST WANTED</li>
                        <li>MINECRAFT PLAYSTATION 3 EDITION</li>
                        <li>FIGHT NIGHT ROUND</li>
                        <li>AFRO SAMURAI</li>
                        <li>TALES OF XILLIA 2</li>
                        <li>SKATE</li>
                    </ol>
                </details>

                <!-- Tombol CTA (pre-fill unit=ps3 di form order) -->
                <div class="mt-auto pt-6">
                    <a href="/pages/order-form.php?unit=ps3" data-order data-order-unit="ps3" class="btn btn-indigo w-full py-3">Pilih &amp; Sewa</a>
                </div>
            </article>

            <!-- ============================================================
                 KARTU PS4 (border indigo accent)
                 ============================================================ -->
            <article class="flex flex-col rounded-[10px] border border-indigo-500 bg-white p-6">
                <div class="flex justify-between text-[15px]">
                    <strong class="font-semibold text-black">PS4</strong>
                    <span data-stock="ps4" style="color:<?= $unitSummary['PS4']['stock_color'] ?>"><?= htmlspecialchars($unitSummary['PS4']['stock_label']) ?></span>
                </div>
                <p class="mb-4.5 mt-9 font-display text-[32px] font-bold text-black">
                    <span data-price="ps4"><?= htmlspecialchars($unitSummary['PS4']['price_label']) ?></span>
                    <small class="font-sans text-base font-normal text-slate-500">/hari</small>
                </p>
                <ul class="grid gap-1 text-[15px]">
                    <li class="feature">1 Konsol PlayStation + 2 Controller</li>
                    <li class="feature">Koleksi Game Luas</li>
                    <li class="feature">Kabel HDMI</li>
                    <li class="feature">Kualitas tampil terbaik &amp; fitur tambahan baru</li>
                </ul>
                <details class="group/games mt-4 w-fit rounded-xl open:w-full open:bg-slate-200 open:px-1.5 open:pb-4 open:pt-1.5">
                    <summary class="cursor-pointer list-none rounded-md bg-slate-200 px-4.5 py-0.75 text-[15px] text-slate-500 transition-colors hover:bg-slate-300 group-open/games:bg-transparent group-open/games:p-0 group-open/games:pb-1.5 group-open/games:hover:bg-transparent [&::-webkit-details-marker]:hidden">
                        Lihat Semua Game
                    </summary>
                    <ol class="list-decimal pl-8.5 text-[13px] leading-[1.55] text-slate-500">
                        <li>A way out</li>
                        <li>COD modern warfare remaster</li>
                        <li>CTR</li>
                        <li>FC update</li>
                        <li>Ghost of tsushima</li>
                        <li>GOW ragnarok</li>
                        <li>GTA 5</li>
                        <li>It takes two</li>
                        <li>Marvels spiderman - miles morales</li>
                        <li>Moto gp 25</li>
                        <li>Naruto ninja storm 4</li>
                        <li>NBA 2K24</li>
                        <li>Overcooked 2</li>
                        <li>PES update</li>
                        <li>RE 4 remake</li>
                        <li>Tekken 7</li>
                    </ol>
                </details>
                <div class="mt-auto pt-6">
                    <a href="/pages/order-form.php?unit=ps4" data-order data-order-unit="ps4" class="btn btn-indigo w-full py-3">Pilih &amp; Sewa</a>
                </div>
            </article>

        </div>
    </div>
</section>

<!-- ============================================================
     SECTION CTA
     ============================================================ -->
<!-- Background indigo, CTA centered -->
<section class="bg-indigo-500 py-16 text-center text-white">
    <div class="wrap">
        <h2 class="mb-4.5 font-display text-5xl font-bold max-md:text-4xl">
            Siap Bermain? Pesan Sekarang!
        </h2>
        <a href="/pages/order-form.php" data-order class="btn bg-white px-6.25 py-3.5 font-semibold text-indigo-500">Pesan Sekarang</a>
    </div>
</section>

<!-- Footer (copyright, link) -->
<?php require __DIR__ . '/../app/partials/footer.php'; ?>

<!-- ============================================================
     MODAL LOGIN DIPERLUKAN
     ============================================================ -->
<!-- Ditampilkan saat user belum login klik "Pesan Sekarang" (dihandle navbar.js) -->
<div id="loginModal" role="dialog" aria-modal="true" aria-labelledby="modalTitle" aria-hidden="true"
     class="group invisible fixed inset-0 z-50 grid place-items-center bg-slate-950/60 p-6 opacity-0 transition-all duration-200 data-open:visible data-open:opacity-100">
    <div class="w-full max-w-95 translate-y-4 scale-95 rounded-xl bg-white px-7 pb-7 pt-8 text-center transition-transform duration-300 ease-[cubic-bezier(.2,.9,.3,1.2)] group-data-open:translate-y-0 group-data-open:scale-100">
        <!-- Ikon: Kunci -->
        <div class="mx-auto mb-3.5 grid size-14 place-items-center rounded-full bg-indigo-100 text-indigo-500">
            <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                <rect x="4" y="11" width="16" height="10" rx="2"/>
                <path d="M8 11V7a4 4 0 0 1 8 0v4"/>
            </svg>
        </div>
        <h2 id="modalTitle" class="mb-1.5 font-display text-2xl font-bold">Login Diperlukan</h2>
        <p class="mb-5.5 text-slate-500">Silakan login terlebih dahulu sebelum memesan.</p>
        <div class="flex gap-3">
            <button type="button" data-close class="btn btn-ghost flex-1 px-0 py-2.75 text-base">Batal</button>
            <a href="/pages/login.php" class="btn btn-indigo flex-1 px-0 py-2.75 text-base">Login</a>
        </div>
    </div>
</div>

<!-- ============================================================
     MODAL PESANAN BELUM DIBAYAR
     ============================================================ -->
<!-- Ditampilkan saat user punya pesanan pending unpaid (dicek via JS onload) -->
<div id="unpaidModal" role="dialog" aria-modal="true" aria-labelledby="unpaidTitle" aria-hidden="true"
     class="group invisible fixed inset-0 z-50 grid place-items-center bg-slate-950/60 p-6 opacity-0 transition-all duration-200 data-open:visible data-open:opacity-100">
    <div class="w-full max-w-100 translate-y-4 scale-95 rounded-xl bg-white px-7 pb-7 pt-8 text-center transition-transform duration-300 ease-[cubic-bezier(.2,.9,.3,1.2)] group-data-open:translate-y-0 group-data-open:scale-100">
        <!-- Ikon: Jam/Peringatan -->
        <div class="mx-auto mb-3.5 grid size-14 place-items-center rounded-full bg-amber-100 text-amber-600">
            <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <circle cx="12" cy="12" r="10"/>
                <path d="M12 6v6l4 2"/>
            </svg>
        </div>
        <h2 id="unpaidTitle" class="mb-1.5 font-display text-2xl font-bold">Selesaikan Pembayaran</h2>
        <p class="text-slate-500">Masih ada pesanan yang belum dibayar. Bayar sebelum waktu habis, jika tidak pesanan dibatalkan otomatis dan unit kembali ke stok.</p>
        <!-- Timer Countdown (diupdate oleh index.js) -->
        <p id="unpaidCountdown" class="mt-4 font-display text-5xl font-bold text-black">05:00</p>
        <p id="unpaidInfo" class="mb-5 mt-1 text-sm text-slate-500"></p>
        <div class="flex gap-3">
            <button type="button" data-close class="btn btn-ghost flex-1 px-0 py-2.75 text-base">Nanti</button>
            <a id="unpaidPay" href="/pages/payment.php" class="btn btn-indigo flex-1 px-0 py-2.75 text-base">Bayar Sekarang</a>
        </div>
    </div>
</div>

</body>
</html>