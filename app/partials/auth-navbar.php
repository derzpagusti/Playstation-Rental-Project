<?php
/**
 * Auth Navbar Partial untuk NovaPS
 *
 * Navbar khusus halaman autentikasi (login, signup, account).
 * Versi simplified dari navbar.php tanpa dropdown profile, overdue modal, dll.
 *
 * Variabel yang diharapkan (dari parent template):
 * - $authPage: string identifier halaman auth aktif
 *   - 'login'     -> tampilkan tombol "Sign Up" (link ke signup)
 *   - 'signup'    -> tampilkan tombol "Login" (link ke login)
 *   - 'account'   -> tampilkan tombol "My Account" (link ke account.php)
 *   - default     -> tampilkan tombol "Sign Up"
 *
 * Perbedaan dengan navbar.php (customer-facing utama):
 * - Tidak ada cek login status ($isCustomerLoggedIn)
 * - Tidak ada overdue warning/modal
 * - Tidak ada dropdown profile
 * - Hanya logo + 1 tombol aksi kontekstual
 *
 * Penggunaan:
 *   $authPage = 'login'; // atau 'signup', 'account'
 *   include __DIR__ . '/partials/auth-navbar.php';
 */

?>

<!-- Auth Navbar Header -->
<!--
    Kelas Tailwind:
    - h-17: Tinggi fixed 68px
    - bg-slate-900: Background gelap konsisten dengan navbar utama
    - wrap: Container max-width center (didefinisikan di CSS global)
-->
<header class="h-17 bg-slate-900">
    <div class="wrap flex h-full items-center justify-between">
        <!-- Logo NovaPS (sama dengan navbar.php) -->
        <a
            href="/index.php"
            aria-label="NovaPS home"
            class="group flex items-center gap-2.5 font-display text-2xl font-bold text-white transition-transform duration-150 active:scale-95"
        >
            <!--
                Icon Controller animasi:
                - group-hover:rotate-[-8deg] group-hover:scale-110
                - ease-[cubic-bezier(.3,1.6,.5,1)]: Easing "bouncy"
            -->
            <span
                class="grid size-7.5 place-items-center rounded-[7px] bg-cyan-400 transition-transform duration-300 ease-[cubic-bezier(.3,1.6,.5,1)] group-hover:rotate-[-8deg] group-hover:scale-110"
            >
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
                    <rect x="2" y="6" width="20" height="12" rx="3"/>
                    <path d="M6 12h4M8 10v4"/>
                    <circle cx="15.5" cy="11" r=".6"/>
                    <circle cx="17.5" cy="13" r=".6"/>
                </svg>
            </span>
            Nova<span class="text-cyan-400">PS</span>
        </a>

        <!-- Navigation: Single contextual button based on $authPage -->
        <nav class="flex items-center">
            <?php if ($authPage === 'account'): ?>
                <!-- Di halaman Account: tombol "My Account" (outline) -->
                <a href="/pages/account.php" class="btn btn-outline rounded px-4.5 py-2 text-[15px] font-semibold">
                    My Account
                </a>
            <?php elseif ($authPage === 'signup'): ?>
                <!-- Di halaman Signup: tombol "Login" (outline) -> arahkan ke login -->
                <a
                    href="/pages/login.php"
                    class="btn btn-outline rounded px-4.5 py-2 text-[15px] font-semibold"
                >Login</a>
            <?php else: ?>
                <!-- Default (Login page & fallback): tombol "Sign Up" (outline) -> arahkan ke signup -->
                <a
                    href="/pages/signup.php"
                    class="btn btn-outline rounded px-4.5 py-2 text-[15px] font-semibold"
                >Sign Up</a>
            <?php endif; ?>
        </nav>
    </div>
</header>