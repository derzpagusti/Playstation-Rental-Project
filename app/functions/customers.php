<?php
declare(strict_types=1);

/**
 * Mengambil informasi profil customer berdasarkan user ID
 *
 * Fungsi ini mengambil data pengguna dari tabel users dengan filter role = 'customer'.
 * Data mencakup informasi pribadi, alamat, serta status verifikasi identitas (KTP).
 *
 * @param PDO $pdo Instance koneksi database PostgreSQL
 * @param int $userId ID pengguna yang ingin dilihat profilnya
 * @return ?array Data profil pelanggan (array) atau null jika tidak ditemukan
 */
function get_customer_profile(PDO $pdo, int $userId): ?array
{
    // 1. Menyiapkan query untuk mengambil profil pelanggan berdasarkan user_id
    $stmt = $pdo->prepare(
        "SELECT
            user_id,
            full_name,
            phone,
            email,
            address,
            identity_doc_type,
            identity_doc_url,
            identity_status,
            identity_reject_reason,
            identity_verified_at
        FROM users
        WHERE user_id = :id
            AND role = 'customer'"
    );

    // 2. Menjalankan query dengan parameter user ID
    $stmt->execute(['id' => $userId]);

    // 3. Mengambil hasil query
    $user = $stmt->fetch();

    // 4. Jika data tidak ditemukan, kembalikan null
    if (!$user) {
        return null;
    }

    // 5. Memformat hasil ke struktur array yang konsisten
    return [
        'user_id' => (int) $user['user_id'],
        'full_name' => $user['full_name'],
        'phone' => $user['phone'],
        'email' => $user['email'],
        'address' => $user['address'],
        'identity_doc_type' => $user['identity_doc_type'],
        'identity_doc_uploaded' => trim((string) ($user['identity_doc_url'] ?? '')) !== '',
        'identity_status' => $user['identity_status'],
        'identity_reject_reason' => $user['identity_reject_reason'],
        'identity_verified_at' => $user['identity_verified_at']
    ];
}

/**
 * Memverifikasi data identitas pelanggan untuk keperluan pengiriman
 *
 * Fungsi ini memeriksa apakah pelanggan telah mengunggah dokumen identitas (KTP/SIM)
 * dan status verifikasi telah disetujui oleh admin.
 *
 * @param PDO $pdo Instance koneksi database
 * @param int $userId ID pengguna yang ingin diverifikasi
 * @return bool True jika identitas terverifikasi, false sebaliknya
 */
function verify_customer_identity(PDO $pdo, int $userId): bool
{
    // 1. Menyiapkan query sederhana untuk memeriksa status verifikasi identitas
    $stmt = $pdo->prepare(
        "SELECT identity_status
        FROM users
        WHERE user_id = :id
            AND role = 'customer'"
    );

    // 2. Menjalankan query
    $stmt->execute(['id' => $userId]);

    // 3. Mengambil status verifikasi identitas
    $user = $stmt->fetch();

    // 4. Mengembalikan true hanya jika status verifikasi adalah 'Verified'
    return $user && $user['identity_status'] === 'Verified';
}

/**
 * Memeriksa apakah email pelanggan sudah terdaftar dalam sistem
 *
 * @param PDO $pdo Instance koneksi database
 * @param string $email Alamat email yang ingin diperiksa
 * @return bool True jika email sudah digunakan, false jika tersedia
 */
function email_exists(PDO $pdo, string $email): bool
{
    // 1. Menyiapkan query untuk memeriksa keberadaan email
    $stmt = $pdo->prepare(
        "SELECT 1 FROM users WHERE email = :email AND role = 'customer'"
    );

    // 2. Menjalankan query dengan parameter email
    $stmt->execute(['email' => $email]);

    // 3. Mengembalikan true jika ada baris yang ditemukan
    return (bool) $stmt->fetch();
}

/**
 * Mendapatkan daftar pelanggan dengan paginasi
 *
 * @param PDO $pdo Instance koneksi database
 * @param int $page Nomor halaman (dimulai dari 1)
 * @param int $perPage Jumlah item per halaman (default 20)
 * @param string $search Kata kunci pencarian (opsional)
 * @return array Data paginasi (total, items, pagination_info)
 */
function get_customers_paginated(PDO $pdo, int $page = 1, int $perPage = 20, string $search = ''): array
{
    // 1. Menyiapkan query dasar untuk mengambil daftar pelanggan
    $sql = "
        SELECT
            user_id,
            full_name,
            email,
            phone,
            identity_status,
            created_at
        FROM users
        WHERE role = 'customer'
    ";

    // 2. Menambahkan kondisi pencarian jika kata kunci disediakan
    $params = [];
    if (!empty($search)) {
        $sql .= " AND (full_name ILIKE :search OR email ILIKE :search OR phone ILIKE :search)";
        $params[':search'] = "%$search%";
    }

    // 3. Menambahkan ORDER BY dan LIMIT/OFFSET
    $sql .= " ORDER BY created_at DESC LIMIT :perPage OFFSET :offset";

    // 4. Menyiapkan statement dan bind parameter
    $stmt = $pdo->prepare($sql);
    $stmt->execute(array_merge($params, [
        ':perPage' => $perPage,
        ':offset' => ($page - 1) * $perPage
    ]));

    // 5. Menghitung total data (untuk pagination)
    $totalStmt = $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'customer'" . (!empty($search) ? " AND (full_name ILIKE '{$search}' OR email ILIKE '{$search}' OR phone ILIKE '{$search}')" : ""));
    $total = (int) $totalStmt->fetchColumn();

    // 6. Mengambil dan memformat hasil
    $customers = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // 7. Mengembalikan data paginasi terstruktur
    return [
        'total' => $total,
        'page' => $page,
        'per_page' => $perPage,
        'items' => $customers,
        'last_page' => (int) ceil($total / $perPage)
    ];
}