<?php
/**
 * @file customers.php
 * @description Fungsi-fungsi untuk mengelola data profil dan identitas pelanggan.
 *
 * Catatan: Kode asli dipertahankan 100%, hanya ditambahkan dokumentasi komentar inline.
 * @author NovaPS Team
 * @version 1.0.0
 */

declare(strict_types=1);

/**
 * Mengambil informasi profil lengkap seorang customer berdasarkan ID penggunanya.
 * Fungsi ini memvalidasi bahwa user yang dicari memiliki role 'customer'.
 *
 * @param PDO $pdo Koneksi database.
 * @param int $userId ID pengguna yang ingin dicari profilnya.
 * @return array|null Mengembalikan data profil atau null jika tidak ditemukan/bukan customer.
 */
function get_customer_profile(PDO $pdo, int $userId): ?array
{
    // Menyiapkan statement untuk mengambil data dari tabel users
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

    // Mengeksekusi query dengan parameter yang aman dari SQL injection
    $stmt->execute(['id' => $userId]);

    // Mengambil satu baris hasil
    $user = $stmt->fetch();

    // Jika user tidak ditemukan atau bukan customer, kembalikan null
    if (!$user) {
        return null;
    }

    // Mengembalikan data dalam bentuk array asosiatif dengan tipe data yang tepat
    return [
        'user_id' => (int) $user['user_id'],
        'full_name' => $user['full_name'],
        'phone' => $user['phone'],
        'email' => $user['email'],
        'address' => $user['address'],
        'identity_doc_type' => $user['identity_doc_type'],
        // Mengecek apakah dokumen identitas sudah diupload (URL tidak kosong/hanya spasi)
        'identity_doc_uploaded' => trim((string) ($user['identity_doc_url'] ?? '')) !== '',
        'identity_status' => $user['identity_status'],
        'identity_reject_reason' => $user['identity_reject_reason'],
        'identity_verified_at' => $user['identity_verified_at'],
    ];
}
