<?php
declare(strict_types=1);

/**
 * Admin Layout Partials untuk NovaPS
 *
 * Berisi fungsi-fungsi render komponen layout halaman admin:
 * - render_admin_header(): Header/topbar admin dengan brand, nama staff, dropdown account
 * - render_admin_sidebar(): Sidebar navigasi admin dengan highlight active menu
 *
 * Keamanan:
 * - Semua output user-controlled di-escape dengan htmlspecialchars()
 * - Fungsi ini HANYA dipanggil dari halaman admin yang sudah terproteksi require_login(['admin','owner'])
 * - Tidak ada logika bisnis, hanya presentasi (separation of concerns)
 *
 * Penggunaan di halaman admin:
 *   require_once __DIR__ . '/../partials/admin-layout.php';
 *   render_admin_header($staffName);
 *   render_admin_sidebar('dashboard'); // key menu yang aktif
 */

/**
 * Render Header/Topbar Admin
 *
 * Menampilkan:
 * - Logo NovaPS (link ke dashboard)
 * - Nama staff (sudah di-escape)
 * - Dropdown account: "View website" + "Logout"
 *
 * @param string $staffName Nama staff/admin yang login (dari session auth['name'])
 * @return void (langsung echo HTML)
 */
function render_admin_header(string $staffName): void
{
    // 1. Escape nama staff untuk keamanan XSS
    // ENT_QUOTES: escape single & double quotes
    // UTF-8: encoding standar
    $name = htmlspecialchars(
        $staffName,
        ENT_QUOTES,
        'UTF-8'
    );
    ?>
    <!-- Admin Topbar/Header -->
    <!--
        Kelas CSS (custom admin stylesheet):
        - admin-topbar: Fixed top bar, flex layout, background slate-900
        - admin-brand: Logo link dengan flex items-center gap
        - admin-brand-icon: Container icon controller PS (bg cyan-400, rounded)
        - admin-brand-accent: Warna cyan untuk "PS" text
        - admin-account: Wrapper dropdown di kanan
        - admin-account-button: Tombol trigger dropdown (flex, gap)
        - admin-account-menu: Dropdown panel (absolute, hidden default, show via JS)
    -->
    <header class="admin-topbar">
        <!-- Brand/Logo NovaPS -->
        <a href="/admin/dashboard.php"
           class="admin-brand"
           aria-label="NovaPS Dashboard">
            <!-- Icon Controller PlayStation -->
            <span class="admin-brand-icon">
                <svg width="20" height="20"
                     viewBox="0 0 24 24"
                     fill="none" stroke="#0f172a"
                     stroke-width="2"
                     stroke-linecap="round"
                     stroke-linejoin="round">
                    <rect x="2" y="6" width="20"
                          height="12" rx="3"/>
                    <path d="M6 12h4M8 10v4"/>
                    <circle cx="15.5" cy="11" r=".6"/>
                    <circle cx="17.5" cy="13" r=".6"/>
                </svg>
            </span>
            <!-- Text Logo: "Nova" putih + "PS" cyan -->
            <span>Nova<span class="admin-brand-accent">PS</span></span>
        </a>

        <!-- Account Dropdown (kanan) -->
        <div class="admin-account">
            <!-- Trigger Button Dropdown -->
            <button type="button"
                    id="adminBtn"
                    class="admin-account-button"
                    aria-haspopup="true"
                    aria-expanded="false">
                <!-- Nama Staff (sudah escaped) -->
                <span><?= $name ?></span>
                <!-- Icon User/Profile -->
                <svg width="20" height="20"
                     viewBox="0 0 24 24"
                     fill="none"
                     stroke="currentColor"
                     stroke-width="1.6"
                     aria-hidden="true">
                    <circle cx="12" cy="8" r="4"/>
                    <path d="M4 21c0-4.4 3.6-7 8-7s8 2.6 8 7"/>
                </svg>
            </button>

            <!-- Dropdown Menu Panel -->
            <div id="account-menu"
                 class="admin-account-menu">
                <!-- Link ke website customer-facing -->
                <a href="/index.php">View website</a>
                <!-- Tombol Logout (handle via JavaScript di admin-layout.js) -->
                <button type="button"
                        id="adminLogout">
                    Logout
                </button>
            </div>
        </div>
    </header>
    <?php
}

/**
 * Render Sidebar Navigasi Admin
 *
 * Menampilkan menu navigasi vertikal di sisi kiri halaman admin.
 * Menu yang aktif ($active) mendapat attribute aria-current="page" untuk accessibility.
 *
 * Struktur $menus:
 * - Key: identifier menu (string) - dipakai untuk matching $active
 * - Value: array [label, url] - label tampilan, URL tujuan
 * - URL null = menu disabled (placeholder untuk fitur belum implement)
 *
 * @param string $active Key menu yang sedang aktif (contoh: 'dashboard', 'orders', 'units', dll)
 * @return void (langsung echo HTML)
 */
function render_admin_sidebar(string $active): void
{
    // 1. Definisi daftar menu admin
    // Key digunakan untuk bandingkan dengan $active parameter
    // Value: [Label tampilan, URL tujuan]
    $menus = [
        'dashboard' => ['Dashboard', '/admin/dashboard.php'],
        'orders' => ['Orders', '/admin/orders.php'],
        'time' => ['Time Remaining', '/admin/time-remaining.php'],
        'units' => ['Unit', '/admin/units.php'],
        'users' => ['Users', '/admin/users.php'],
        'reports' => ['Reports', '/admin/reports.php'],
    ];
    ?>
    <!-- Admin Sidebar -->
    <!--
        Kelas CSS:
        - admin-sidebar: Fixed left sidebar, width ~260px, bg slate-950
        - admin-nav: Nav container, flex column, gap
        - admin-nav-link: Link menu, padding, hover:bg-slate-800
        - is-disabled: Style untuk menu disabled (opacity-50, cursor-not-allowed)
        - aria-current="page": Highlight menu aktif (style: bg-cyan-500/10, text-cyan-400)
    -->
    <aside class="admin-sidebar">
        <nav class="admin-nav" aria-label="Admin menu">
            <!-- Loop setiap menu -->
            <?php foreach ($menus as $key => [$label, $url]): ?>
                <?php if ($url === null): ?>
                    <!-- Menu Disabled (placeholder fitur belum implement) -->
                    <span class="admin-nav-link is-disabled"
                          aria-disabled="true">
                        <?= htmlspecialchars($label) ?>
                    </span>
                <?php else: ?>
                    <!-- Menu Aktif/Normal -->
                    <a href="<?= htmlspecialchars($url) ?>"
                       class="admin-nav-link"
                       <!-- Jika key cocok dengan $active, tambah aria-current="page" -->
                       <?= $active === $key
                           ? 'aria-current="page"'
                           : '' ?>>
                        <?= htmlspecialchars($label) ?>
                    </a>
                <?php endif; ?>
            <?php endforeach; ?>
        </nav>
    </aside>
    <?php
}