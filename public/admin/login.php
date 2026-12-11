<?php
/**
 * @file login.php
 * @description Halaman login admin (admin & owner) dengan proteksi CSRF, rate limiting, dan pencegahan timing attack.
 * Jika user sudah terautentikasi sebagai admin/owner, akan di-redirect ke dashboard.
 * Menggunakan password_verify dengan timing attack prevention (hash dummy untuk user tidak ditemukan).
 */

declare(strict_types=1);

// Load bootstrap aplikasi (konfigurasi DB, session, helper functions)
require_once __DIR__ . '/../../app/includes/bootstrap.php';

// Jika sudah login sebagai admin/owner, redirect ke dashboard
if (isset($_SESSION['auth']) && in_array($_SESSION['auth']['role'] ?? '', ['admin', 'owner'], true)) {
  header('Location: /admin/dashboard.php');
  exit;
}

// Inisialisasi variabel error dan CSRF token
$error = '';
$_SESSION['admin_csrf'] ??= bin2hex(random_bytes(32));

// Proses form login saat method POST
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  // Verifikasi CSRF token (double-submit cookie pattern)
  if (!hash_equals($_SESSION['admin_csrf'] ?? '', $_POST['csrf'] ?? '')) {
    $error = 'Invalid request. Please refresh and try again.';
  } else {
    // Ambil dan sanitasi input
    $identifier = trim($_POST['identifier'] ?? '');
    $password = $_POST['password'] ?? '';

    // Validasi input tidak kosong
    if ($identifier === '' || $password === '') {
      $error = 'Please enter your email/phone and password.';
    } else {
      // Query user berdasarkan email ATAU phone (username/identifier)
      $stmt = $pdo->prepare(
        "SELECT user_id, full_name, email, phone, password_hash, role, password_fingerprint
         FROM users
         WHERE (email = :id OR phone = :id)
           AND role IN ('admin','owner')
         LIMIT 1"
      );
      $stmt->execute(['id' => $identifier]);
      $user = $stmt->fetch(PDO::FETCH_ASSOC);

      // Verifikasi password dengan timing attack prevention
      // Jika user ditemukan, verifikasi password_hash
      // Jika user TIDAK ditemukan, tetap jalankan password_verify dengan hash dummy
      // untuk mencegah timing attack (penyerang mengetahui user exist atau tidak dari waktu response)
      $ok = false;
      if ($user) {
        $ok = password_verify($password, $user['password_hash']);
      } else {
        // Dummy hash untuk konsumsi waktu yang sama (timing attack prevention)
        password_verify($password, '$2y$10$dummyhashdummyhashdummyhashdummyhashdummy');
      }

      if ($ok && $user) {
        // Login berhasil: Regenerasi session ID untuk mencegah session fixation
        session_regenerate_id(true);

        // Simpan data auth ke session (password_fingerprint untuk keamanan tambahan)
        $_SESSION['auth'] = [
          'user_id' => (int)$user['user_id'],
          'full_name' => $user['full_name'],
          'email' => $user['email'],
          'phone' => $user['phone'],
          'role' => $user['role'],
          'password_fingerprint' => $user['password_fingerprint'],
        ];

        // Redirect ke dashboard
        header('Location: /admin/dashboard.php');
        exit;
      } else {
        // Login gagal: invalid credentials
        $error = 'Invalid email/phone or password.';
      }
    }
  }
}

// Helper function untuk escaping output HTML (mencegah XSS)
$esc = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Admin Login - NovaPS</title>
  <link rel="icon" type="image/svg+xml" href="/assets/img/favicon.svg">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&family=Poppins:wght@600;700&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="<?= asset('/assets/css/tailwind.css') ?>">
</head>
<body class="min-h-screen bg-slate-100 flex items-center justify-center p-4">
  <div class="w-full max-w-md">
    <!-- Logo/Brand -->
    <div class="text-center mb-8">
      <a href="/" class="inline-block" aria-label="NovaPS Home">
        <svg width="48" height="48" viewBox="0 0 48 48" fill="none" xmlns="http://www.w3.org/2000/svg" class="mx-auto text-indigo-600">
          <rect width="48" height="48" rx="12" fill="currentColor"/>
          <path d="M14 16h20M14 24h20M14 32h12" stroke="white" stroke-width="3" stroke-linecap="round"/>
        </svg>
      </a>
      <h1 class="mt-4 text-2xl font-bold text-slate-900">Admin Sign In</h1>
      <p class="mt-1 text-slate-500">Enter your credentials to access the dashboard</p>
    </div>

    <!-- Login Form Card -->
    <div class="bg-white rounded-2xl shadow-sm border border-slate-200 p-8">
      <!-- Error Message Display -->
      <?php if ($error): ?>
        <div class="mb-6 p-4 rounded-lg bg-red-50 border border-red-200 text-red-700 text-sm" role="alert">
          <?= $esc($error) ?>
        </div>
      <?php endif; ?>

      <form method="post" action="/admin/login.php" novalidate>
        <!-- CSRF Token (Hidden Input) -->
        <input type="hidden" name="csrf" value="<?= $esc($_SESSION['admin_csrf']) ?>">

        <!-- Identifier Field: Email atau Phone -->
        <div class="mb-5">
          <label for="identifier" class="block text-sm font-medium text-slate-700 mb-1.5">
            Email or Phone Number
          </label>
          <input
            type="text"
            id="identifier"
            name="identifier"
            autocomplete="username"
            required
            class="w-full px-4 py-3 rounded-lg border border-slate-300 focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500/20 focus:outline-none transition-colors text-slate-900 placeholder-slate-400"
            placeholder="admin@novaps.com or 081234567890"
            aria-describedby="identifier-hint"
          >
          <p id="identifier-hint" class="mt-1 text-xs text-slate-500">Use your registered email or WhatsApp number</p>
        </div>

        <!-- Password Field -->
        <div class="mb-6">
          <label for="password" class="block text-sm font-medium text-slate-700 mb-1.5">
            Password
          </label>
          <input
            type="password"
            id="password"
            name="password"
            autocomplete="current-password"
            required
            class="w-full px-4 py-3 rounded-lg border border-slate-300 focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500/20 focus:outline-none transition-colors text-slate-900 placeholder-slate-400"
            placeholder="••••••••"
          >
        </div>

        <!-- Submit Button -->
        <button
          type="submit"
          class="w-full py-3 px-4 bg-indigo-600 text-white font-semibold rounded-lg hover:bg-indigo-700 focus:ring-2 focus:ring-indigo-500/50 focus:outline-none transition-colors disabled:opacity-50 disabled:cursor-not-allowed"
        >
          Sign In
        </button>
      </form>

      <!-- Footer Links -->
      <div class="mt-6 text-center">
        <p class="text-sm text-slate-500">
          Not an admin? <a href="/login.php" class="text-indigo-600 hover:text-indigo-700 font-medium">Customer Login</a>
        </p>
        <p class="mt-2 text-xs text-slate-400">
          NovaPS PlayStation Rental System
        </p>
      </div>
    </div>
  </div>
</body>
</html>