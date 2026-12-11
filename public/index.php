<?php
/**
 * @file index.php
 * @description Dokumentasi inline untuk file index.php
 * 
 * Catatan: Kode asli dipertahankan 100%, hanya ditambahkan dokumentasi komentar inline.
 * @author NovaPS Team
 * @version 1.0.0
 */

declare(strict_types=1);

require_once __DIR__ . '/../app/includes/bootstrap.php';
require_once __DIR__ . '/../app/functions/devices.php';

$devices = [];
$unitsMessage = '';
$deviceLoadFailed = false;

try {
    $devices = get_devices($pdo);

    if (empty($devices)) {
        $unitsMessage = 'No units are listed yet';
    }
} catch (PDOException $e) {
    error_log('Homepage device error' . $e->getMessage());
    $deviceLoadFailed = true;
    $unitsMessage = 'Unable to load units. Please try again shortly';
}

$unitSummary = [];

foreach(['PS3', 'PS4'] as $category) {
    $units = array_filter(
        $devices,
        fn(array $device): bool => $device['category'] === $category);

    $availableUnits = array_filter(
        $units,
        fn(array $device): bool => $device['status'] === 'Available' && !$device['is_rented']);

    $prices = array_column($units, 'price_per_day');

    $priceLabel = '—';

    if (!empty($prices)) {
        $lowestPrice = min($prices);
        $differentPrices = min($prices) !== max($prices);

        $priceLabel = ($differentPrices ? 'From ' : '')
            . 'Rp'
            . number_format($lowestPrice, 0, ',', '.');
    }

    $stockCount = count($availableUnits);

    $stockColor = $stockCount === 0 
        ? '#dc2626'
        : ($stockCount <= 5 ? '#f97316' : '#16a34a');

    $unitSummary[$category] = [
        'stock' => count($availableUnits),
        'stock_label' => $deviceLoadFailed ? 'Unable to load' : 'Available now: ' . $stockCount,
        'stock_color' => $deviceLoadFailed ? '#64748b' : $stockColor,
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
    <link rel="preconnect" href="https://fonts.googleapis.com"/>
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin/>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&family=Poppins:wght@600;700&display=swap" rel="stylesheet"/>
    <link rel="stylesheet" href="<?= asset('/assets/css/tailwind.css') ?>"/>
    <script src="/assets/js/shared/session.js"></script>
    <script src="/assets/js/shared/api.js" data-api-base="/api" defer></script>

    <?php require __DIR__ . '/../app/partials/popup-assets.php'; ?>
    
    <script src="<?= asset('/assets/js/shared/navbar.js') ?>" defer></script>
    <script src="<?= asset('/assets/js/index.js') ?>" defer></script>
</head>
<body class="bg-white text-slate-800">

<?php require __DIR__ . '/../app/partials/navbar.php'; ?>

<!-- Hero -->
<section class="bg-indigo-950 pb-26.5 pt-28 text-white max-sm:py-18">
    <div class="wrap">
        <div class="grid grid-cols-1 items-center gap-8
            min-[901px]:grid-cols-[minmax(0,1.5fr)_minmax(0,0.85fr)]
            min-[901px]:gap-10">

            <!-- Hero Content -->
            <div class="min-w-0">
                <h1 class="mb-3.5 font-display text-5xl font-bold
                           leading-[1.3] max-md:text-4xl">
                    Rent your PS now,<br/>And Enjoy the Game!
                </h1>

                <p class="mb-6 max-w-180 text-xl">
                    NovaPS is a PlayStation rental shop that offers
                    PS3 and PS4 consoles and has a large selection
                    of games you can play with friends.
                </p>

                <div class="flex flex-wrap gap-6">
                    <a
                        href="/pages/order-form.php"
                        data-order
                        class="btn btn-cyan">
                        Order Now
                    </a>

                    <a href="#steps" class="btn btn-outline">
                        How to order
                    </a>
                </div>
            </div>

            <!-- Location Card -->
            <aside class="w-full max-w-full justify-self-stretch
                    overflow-hidden rounded-2xl bg-white p-3
                    text-slate-800
                    shadow-[0_12px_30px_rgba(0,0,0,0.18)]
                    min-[901px]:max-w-95
                    min-[901px]:justify-self-end">

                <iframe
                    title="Sewa.Psmalang Store Location"
                    src="https://www.google.com/maps/embed?pb=!1m18!1m12!1m3!1d3951.649629990741!2d112.60829389999999!3d-7.9316133!2m3!1f0!2f0!3f0!3m2!1i1024!2i768!4f13.1!3m3!1m2!1s0x2e78830045c8b25d%3A0x98cace39ba6d2244!2sSewa.Psmalang%20By%20MODERATE%20ENTERTAIN!5e0!3m2!1sid!2sid!4v1795484241743!5m2!1sid!2sid"
                    class="block h-55 w-full rounded-[10px] border-0"
                    loading="lazy"
                    allowfullscreen
                    referrerpolicy="strict-origin-when-cross-origin">
                </iframe>

                <div class="px-2 pb-2 pt-4">
                    <h2 class="font-display text-lg font-bold">
                        Our Location
                    </h2>

                    <p class="mt-1 text-sm text-slate-500">
                        Sewa.Psmalang By MODERATE ENTERTAIN
                    </p>

                    <a
                        href="https://www.google.com/maps/search/?api=1&amp;query=Sewa.Psmalang%20By%20MODERATE%20ENTERTAIN"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="mt-4 block rounded-lg bg-indigo-600
                               px-4 py-3 text-center text-sm
                               font-semibold text-white
                               transition-colors hover:bg-indigo-700">
                        Get Directions
                    </a>
                </div>
            </aside>

        </div>
    </div>
</section>

<!-- Why choose us -->
<section class="bg-slate-800 pb-16 pt-15.5 text-white">
    <div class="wrap">
        <h2 class="mb-10 font-display text-[44px] font-bold max-md:text-4xl">
            Why choose us?
        </h2>
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <div
                    class="group min-h-41.25 rounded-lg bg-slate-700 px-4 py-8 text-center font-display text-xl font-semibold leading-snug transition-colors duration-200 hover:bg-slate-600"
            >
                <svg
                        class="mx-auto mb-4 transition-transform duration-300 group-hover:-translate-y-1 group-hover:scale-110"
                        width="36"
                        height="36"
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke="#fff"
                        stroke-width="1.2"
                        stroke-linecap="round"
                        stroke-linejoin="round"
                >
                    <circle cx="12" cy="12" r="10"/>
                    <path d="M12 6v6l4 2"/>
                </svg>
                Booking 24/7
            </div>
            <div
                    class="group min-h-41.25 rounded-lg bg-slate-700 px-4 py-8 text-center font-display text-xl font-semibold leading-snug transition-colors duration-200 hover:bg-slate-600"
            >
                <svg
                        class="mx-auto mb-4 transition-transform duration-300 group-hover:-translate-y-1 group-hover:scale-110"
                        width="36"
                        height="36"
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke="#fff"
                        stroke-width="1.2"
                        stroke-linecap="round"
                        stroke-linejoin="round"
                >
                    <path d="M12 2l3 3-3 3-3-3z"/>
                    <path d="M12 16l3 3-3 3-3-3z"/>
                    <path d="M2 12l3-3 3 3-3 3z"/>
                    <path d="M16 12l3-3 3 3-3 3z"/>
                </svg>
                A large collection of games
            </div>
            <div
                    class="group min-h-41.25 rounded-lg bg-slate-700 px-4 py-8 text-center font-display text-xl font-semibold leading-snug transition-colors duration-200 hover:bg-slate-600"
            >
                <svg
                        class="mx-auto mb-4 transition-transform duration-300 group-hover:-translate-y-1 group-hover:scale-110"
                        width="36"
                        height="36"
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke="#fff"
                        stroke-width="1.2"
                        stroke-linecap="round"
                        stroke-linejoin="round"
                >
                    <circle cx="5.5" cy="17.5" r="3.5"/>
                    <circle cx="18.5" cy="17.5" r="3.5"/>
                    <path d="M15 6h-3l-3.5 6.5M5.5 17.5 9 10h9l.5 7.5M15 6h2"/>
                </svg>
                Affordable delivery charges
            </div>
            <div
                    class="group min-h-41.25 rounded-lg bg-slate-700 px-4 py-8 text-center font-display text-xl font-semibold leading-snug transition-colors duration-200 hover:bg-slate-600"
            >
                <svg
                        class="mx-auto mb-4 transition-transform duration-300 group-hover:-translate-y-1 group-hover:scale-110"
                        width="36"
                        height="36"
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke="#fff"
                        stroke-width="1.2"
                        stroke-linecap="round"
                        stroke-linejoin="round"
                >
                    <rect x="3" y="3" width="7" height="7" rx="1"/>
                    <rect x="14" y="3" width="7" height="7" rx="1"/>
                    <rect x="3" y="14" width="7" height="7" rx="1"/>
                    <path d="M14 14h2v2h-2zM19 14h2M14 19h2M18 18h3v3"/>
                </svg>
                QRIS payments are available
            </div>
        </div>
    </div>
</section>

<!-- Steps -->
<section id="steps" class="bg-white pb-12.5 pt-14">
    <div class="wrap">
        <h2 class="mb-10 font-display text-[44px] font-bold max-md:text-4xl">
            3 Easy Step Order
        </h2>
        <div
                class="flex flex-col items-center gap-4 px-2.5 md:flex-row md:items-start md:justify-between"
        >
            <div class="w-45 text-center font-display text-xl font-semibold">
                <div
                        class="mx-auto mb-2 grid size-16 place-items-center rounded-full bg-indigo-500 text-[32px] text-white"
                >
                    1
                </div>
                Select a Unit &amp; Schedule
            </div>
            <svg
                    class="mt-2 hidden shrink-0 text-slate-800 md:block"
                    width="124"
                    height="44"
                    viewBox="0 0 124 44"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="1.3"
                    aria-hidden="true"
            >
                <path d="M0 22h122M101 1l21 21-21 21"/>
            </svg>
            <svg
                    class="shrink-0 text-slate-800 md:hidden"
                    width="44"
                    height="56"
                    viewBox="0 0 44 56"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="1.3"
                    aria-hidden="true"
            >
                <path d="M22 0v54M1 33l21 21 21-21"/>
            </svg>
            <div class="w-45 text-center font-display text-xl font-semibold">
                <div
                        class="mx-auto mb-2 grid size-16 place-items-center rounded-full bg-indigo-500 text-[32px] text-white"
                >
                    2
                </div>
                Fill the Form &amp; Pay
            </div>
            <svg
                    class="mt-2 hidden shrink-0 text-slate-800 md:block"
                    width="124"
                    height="44"
                    viewBox="0 0 124 44"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="1.3"
                    aria-hidden="true"
            >
                <path d="M0 22h122M101 1l21 21-21 21"/>
            </svg>
            <svg
                    class="shrink-0 text-slate-800 md:hidden"
                    width="44"
                    height="56"
                    viewBox="0 0 44 56"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="1.3"
                    aria-hidden="true"
            >
                <path d="M22 0v54M1 33l21 21 21-21"/>
            </svg>
            <div class="w-45 text-center font-display text-xl font-semibold">
                <div
                        class="mx-auto mb-2 grid size-16 place-items-center rounded-full bg-indigo-500 text-[32px] text-white"
                >
                    3
                </div>
                The PS will be delivered
            </div>
        </div>
    </div>
</section>

<!-- Unit options (both cards stretch to the same height) -->
<section id="units" class="bg-slate-50 pb-8 pt-9.5">
    <div class="wrap">
        <h2 class="text-center font-display text-5xl font-bold max-md:text-4xl">
            Unit Options &amp; Prices
        </h2>
        <p
                id="unitsMessage"
                role="status"
                aria-live="polite"
                class="mt-3 text-center text-sm text-slate-500"
        ><?= htmlspecialchars($unitsMessage) ?></p>
        <div
                class="mt-1 grid grid-cols-[minmax(0,340px)] items-stretch justify-center gap-7 md:grid-cols-[repeat(2,340px)]"
        >
            <!-- PS3 -->
            <article
                    class="flex flex-col rounded-[10px] border border-slate-200 bg-white p-6"
            >
                <div class="flex justify-between text-[15px]">
                    <strong class="font-semibold text-black">PS3</strong
                    ><span data-stock="ps3" style="color: <?= $unitSummary['PS3']['stock_color'] ?>"><?= htmlspecialchars($unitSummary['PS3']['stock_label']) ?></span>
                </div>
                <p class="mb-4.5 mt-9 font-display text-[32px] font-bold text-black">
                    <span data-price="ps3"><?= htmlspecialchars($unitSummary['PS3']['price_label']) ?></span>
                    <small class="font-sans text-base font-normal text-slate-500">
                        /day
                    </small>
                </p>
                <ul class="grid gap-1 text-[15px]">
                    <li class="feature">1 PlayStation console + 2 controller</li>
                    <li class="feature">A large collection of games</li>
                    <li class="feature">HDMI Cable</li>
                </ul>
                <details
                        class="group/games mt-4 w-fit rounded-xl open:w-full open:bg-slate-200 open:px-1.5 open:pb-4 open:pt-1.5"
                >
                    <summary
                            class="cursor-pointer list-none rounded-md bg-slate-200 px-4.5 py-0.75 text-[15px] text-slate-500 transition-colors hover:bg-slate-300 group-open/games:bg-transparent group-open/games:p-0 group-open/games:pb-1.5 group-open/games:hover:bg-transparent [&::-webkit-details-marker]:hidden"
                    >
                        See all game
                    </summary>
                    <ol
                            class="list-decimal pl-8.5 text-[13px] leading-[1.55] text-slate-500"
                    >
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
                <div class="mt-auto pt-6">
                    <a
                            href="/pages/order-form.php?unit=ps3"
                            data-order
                            data-order-unit="ps3"
                            class="btn btn-indigo w-full py-3"
                    >Choose &amp; Rent</a
                    >
                </div>
            </article>

            <!-- PS4 -->
            <article
                    class="flex flex-col rounded-[10px] border border-indigo-500 bg-white p-6"
            >
                <div class="flex justify-between text-[15px]">
                    <strong class="font-semibold text-black">PS4</strong
                    ><span data-stock="ps4" style="color:<?= $unitSummary['PS4']['stock_color'] ?>"><?= htmlspecialchars($unitSummary['PS4']['stock_label']) ?></span
                >
                </div>
                <p class="mb-4.5 mt-9 font-display text-[32px] font-bold text-black">
                    <span data-price="ps4"><?= htmlspecialchars($unitSummary['PS4']['price_label']) ?></span>
                    <small class="font-sans text-base font-normal text-slate-500">
                        /day
                    </small>
                </p>
                <ul class="grid gap-1 text-[15px]">
                    <li class="feature">1 PlayStation console + 2 controller</li>
                    <li class="feature">A large collection of games</li>
                    <li class="feature">HDMI Cable</li>
                    <li class="feature">
                        Best display quality &amp; new additional features
                    </li>
                </ul>
                <details
                        class="group/games mt-4 w-fit rounded-xl open:w-full open:bg-slate-200 open:px-1.5 open:pb-4 open:pt-1.5"
                >
                    <summary
                            class="cursor-pointer list-none rounded-md bg-slate-200 px-4.5 py-0.75 text-[15px] text-slate-500 transition-colors hover:bg-slate-300 group-open/games:bg-transparent group-open/games:p-0 group-open/games:pb-1.5 group-open/games:hover:bg-transparent [&::-webkit-details-marker]:hidden"
                    >
                        See all game
                    </summary>
                    <ol
                            class="list-decimal pl-8.5 text-[13px] leading-[1.55] text-slate-500"
                    >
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
                    <a
                            href="/pages/order-form.php?unit=ps4"
                            data-order
                            data-order-unit="ps4"
                            class="btn btn-indigo w-full py-3"
                    >Choose &amp; Rent</a
                    >
                </div>
            </article>
        </div>
    </div>
</section>

<!-- CTA -->
<section class="bg-indigo-500 py-16 text-center text-white">
    <div class="wrap">
        <h2 class="mb-4.5 font-display text-5xl font-bold max-md:text-4xl">
            Ready to play? Book Now!
        </h2>
        <a
                href="/pages/order-form.php"
                data-order
                class="btn bg-white px-6.25 py-3.5 font-semibold text-indigo-500"
        >Order Now</a
        >
    </div>
</section>

<?php require __DIR__ . '/../app/partials/footer.php'; ?>

<!-- Login required pop-up -->
<div
        id="loginModal"
        role="dialog"
        aria-modal="true"
        aria-labelledby="modalTitle"
        aria-hidden="true"
        class="group invisible fixed inset-0 z-50 grid place-items-center bg-slate-950/60 p-6 opacity-0 transition-all duration-200 data-open:visible data-open:opacity-100"
>
    <div
            class="w-full max-w-95 translate-y-4 scale-95 rounded-xl bg-white px-7 pb-7 pt-8 text-center transition-transform duration-300 ease-[cubic-bezier(.2,.9,.3,1.2)] group-data-open:translate-y-0 group-data-open:scale-100"
    >
        <div
                class="mx-auto mb-3.5 grid size-14 place-items-center rounded-full bg-indigo-100 text-indigo-500"
        >
            <svg
                    width="28"
                    height="28"
                    viewBox="0 0 24 24"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="1.8"
                    stroke-linecap="round"
                    stroke-linejoin="round"
            >
                <rect x="4" y="11" width="16" height="10" rx="2"/>
                <path d="M8 11V7a4 4 0 0 1 8 0v4"/>
            </svg>
        </div>
        <h2 id="modalTitle" class="mb-1.5 font-display text-2xl font-bold">
            Login required
        </h2>
        <p class="mb-5.5 text-slate-500">
            Please log in first before you place an order.
        </p>
        <div class="flex gap-3">
            <button
                    type="button"
                    data-close
                    class="btn btn-ghost flex-1 px-0 py-2.75 text-base"
            >
                Cancel
            </button>
            <a
                    href="/pages/login.php"
                    class="btn btn-indigo flex-1 px-0 py-2.75 text-base"
            >Login</a
            >
        </div>
    </div>
</div>

<!-- Unpaid order pop-up -->
<div
        id="unpaidModal"
        role="dialog"
        aria-modal="true"
        aria-labelledby="unpaidTitle"
        aria-hidden="true"
        class="group invisible fixed inset-0 z-50 grid place-items-center bg-slate-950/60 p-6 opacity-0 transition-all duration-200 data-open:visible data-open:opacity-100"
>
    <div
            class="w-full max-w-100 translate-y-4 scale-95 rounded-xl bg-white px-7 pb-7 pt-8 text-center transition-transform duration-300 ease-[cubic-bezier(.2,.9,.3,1.2)] group-data-open:translate-y-0 group-data-open:scale-100"
    >
        <div
                class="mx-auto mb-3.5 grid size-14 place-items-center rounded-full bg-amber-100 text-amber-600"
        >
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
                <circle cx="12" cy="12" r="10"/>
                <path d="M12 6v6l4 2"/>
            </svg>
        </div>
        <h2 id="unpaidTitle" class="mb-1.5 font-display text-2xl font-bold">
            Complete your payment
        </h2>
        <p class="text-slate-500">
            You still have an unpaid order. Pay before the time runs out,
            otherwise it is canceled automatically and the unit goes back to
            stock.
        </p>
        <p
                id="unpaidCountdown"
                class="mt-4 font-display text-5xl font-bold text-black"
        >
            05:00
        </p>
        <p id="unpaidInfo" class="mb-5 mt-1 text-sm text-slate-500"></p>
        <div class="flex gap-3">
            <button
                    type="button"
                    data-close
                    class="btn btn-ghost flex-1 px-0 py-2.75 text-base"
            >
                Later
            </button>
            <a
                    id="unpaidPay"
                    href="/pages/payment.php"
                    class="btn btn-indigo flex-1 px-0 py-2.75 text-base"
            >Pay Now</a
            >
        </div>
    </div>
</div>
</body>
</html>
