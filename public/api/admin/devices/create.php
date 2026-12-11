<?php
/**
 * @file create.php
 * @description Admin API - Create Device(s)
 *
 * Endpoint untuk menambah perangkat PlayStation (PS3/PS4) secara batch.
 *
 * METHOD: POST
 * AUTH: Admin/Owner session + CSRF token (Sec-Fetch-Site + X-CSRF-Token)
 * CONTENT-TYPE: application/json
 *
 * REQUEST BODY:
 * {
 *   "category": "PS3" | "PS4",     // Required
 *   "quantity": 1-50,               // Optional, default 1
 *   "status": "Available" | "Maintenance", // Optional, default "Available"
 *   "price_per_day": 100000         // Optional, required jika kategori kosong
 * }
 *
 * RESPONSE (201):
 * {
 *   "success": true,
 *   "data": {
 *     "category": "PS3",
 *     "quantity": 5,
 *     "price_per_day": 150000,
 *     "devices": [...]
 *   }
 * }
 *
 * BUSINESS RULES:
 * 1. PRICING CONSISTENCY: Semua device dalam 1 kategori HARUS punya harga yg sama.
 *    - Jika kategori kosong (total_units = 0): price_per_day WAJIB diisi (initial price).
 *    - Jika kategori sudah ada device: price TIDAK BOLEH di-override (pakai harga DB).
 *    - Jika price_variations > 1: reject (harga belum seragam, perlu update dulu).
 *
 * 2. SERIAL NUMBER: Auto-generate NVPS-PS3-001, NVPS-PS4-015, etc.
 *    - pakai admin_device_next_number() dengan advisory lock category.
 *    - Lock mencegah race condition: 2 admin create PS3 bersamaan -> queue.
 *
 * 3. ATOMIC TRANSACTION: Semua INSERT dalam 1 transaksi.
 *    - beginTransaction() -> lock -> validate -> insert loop -> commit
 *    - Error -> rollBack() seluruh batch.
 *
 * 4. CONCURRENCY: admin_device_lock_category() serialize per kategori.
 *    - PS3 & PS4 parallel (lock beda key).
 *
 * ERROR CODES:
 * - 400 INVALID_JSON
 * - 401 UNAUTHORIZED
 * - 403 FORBIDDEN (CSRF/role)
 * - 405 METHOD_NOT_ALLOWED
 * - 422 VALIDATION_ERROR (category/status/price/quantity)
 * - 422 CATEGORY_PRICE_REQUIRED (kategori kosong tapi no price)
 * - 409 INCONSISTENT_CATEGORY_PRICE (harga existing beda2)
 * - 409 CATEGORY_PRICE_MISMATCH (input price != kategori price)
 * - 409 CONFLICT (serial number duplicate - rare, race condition)
 * - 500 SERVER_ERROR
 *
 * @author NovaPS Team
 * @version 1.0.0
 */

declare(strict_types=1);

require_once __DIR__ . '/_common.php';

// =========================================
// HTTP METHOD VALIDATION
// =========================================
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error(
        'METHOD_NOT_ALLOWED',
        'Gunakan method POST',
        405
    );
}

// =========================================
// AUTHORIZATION & CSRF
// =========================================
// Verifikasi session admin/owner + cross-check role ke DB
admin_device_authorize($pdo);

// Validasi CSRF: Sec-Fetch-Site + X-CSRF-Token (hash_equals timing safe)
admin_device_require_csrf();

// =========================================
// READ & VALIDATE INPUT
// =========================================
// read_json_body() dari bootstrap.php: baca php://input, decode JSON, validasi
$input = read_json_body();

// Validasi kategori: hanya 'PS3' atau 'PS4'
$category = admin_device_category(
    $input['category'] ?? null
);

// Validasi quantity: integer 1-50, default 1
$quantity = admin_device_quantity(
    $input['quantity'] ?? 1
);

// Validasi status: 'Available' atau 'Maintenance', default 'Available'
$status = admin_device_status(
    $input['status'] ?? 'Available'
);

// Validasi price_per_day: optional, integer 1-99999999
// array_key_exists untuk bedakan "tidak dikirim" vs "dikirim null/0"
$initialPrice = array_key_exists(
    'price_per_day',
    $input
) ? admin_device_price(
    $input['price_per_day']
) : null;

try {
    // =========================================
    // TRANSACTION START
    // =========================================
    $pdo->beginTransaction();

    // 1. KUNCI KATEGORI (ADVISORY LOCK)
    // -----------------------------------------
    // Serialize concurrent operations pada kategori yg sama.
    // pg_advisory_xact_lock auto-release di END TRANSACTION.
    // PS3 & PS4 parallel (lock beda category_id).
    admin_device_lock_category(
        $pdo,
        $category
    );

    // 2. AMBIL PRICING INFO KATEGORI
    // -----------------------------------------
    // total_units, price_variations, lowest_price, highest_price
    $pricing = admin_device_category_pricing(
        $pdo,
        $category
    );

    // HARGA HARUS SERAGAM PER KATEGORI
    // Jika price_variations > 1 -> existing devices punya harga beda2
    // Admin harus update semua device ke 1 harga dulu (via update.php)
    if ($pricing['price_variations'] > 1) {
        $pdo->rollBack();

        json_error(
            'INCONSISTENT_CATEGORY_PRICE',
            "Harga perangkat {$category} belum seragam. " .
            "Perbarui harga kategori terlebih dahulu.",
            409
        );
    }

    // 3. TENTUKAN HARGA DEVICE BARU
    // -----------------------------------------
    if ($pricing['total_units'] === 0) {

        // KATEGORI KOSONG (belum ada device)
        // price_per_day WAJIB diisi sebagai initial price kategori
        if ($initialPrice === null) {
            $pdo->rollBack();

            json_error(
                'CATEGORY_PRICE_REQUIRED',
                "Tentukan harga awal untuk kategori {$category}",
                422
            );
        }

        $price = $initialPrice;

    } else {

        // KATEGORI SUDAH ADA DEVICE
        // Pakai harga aktual dari DB (lowest_price = highest_price = harga unik)
        $price = $pricing['lowest_price'];

        // TIDAK BOLEH override harga individual
        // Jika client kirim price_per_day, harus match harga kategori
        if (
            $initialPrice !== null &&
            (float) $initialPrice !== (float) $price
        ) {
            $pdo->rollBack();

            json_error(
                'CATEGORY_PRICE_MISMATCH',
                "Harga perangkat baru harus mengikuti " .
                "harga kategori {$category}",
                409
            );
        }
    }

    // 4. CARI NOMOR INVENTARIS BERIKUTNYA
    // -----------------------------------------
    // NVPS-PS3-001, NVPS-PS4-015, etc.
    // Dipanggil dalam transaksi + lock -> no race condition
    $nextNumber = admin_device_next_number(
        $pdo,
        $category
    );

    // 5. SIAPKAN QUERY INSERT
    // -----------------------------------------
    // RETURNING device_id untuk response
    $stmt = $pdo->prepare(
        "INSERT INTO device (
            device_name,
            category,
            serial_number,
            price_per_day,
            status
         ) VALUES (
            :device_name,
            :category,
            :serial_number,
            :price_per_day,
            :status
         )
         RETURNING device_id"
    );

    $created = [];

    // 6. TAMBAHKAN SELURUH PERANGKAT (BATCH)
    // -----------------------------------------
    // Loop quantity kali, generate name + serial sequential
    for ($i = 0; $i < $quantity; $i++) {

        $number = $nextNumber + $i;

        // Device name: "PS3 - Unit 001", "PS4 - Unit 015"
        $deviceName = sprintf(
            '%s - Unit %03d',
            $category,
            $number
        );

        // Serial number: "NVPS-PS3-001", "NVPS-PS4-015"
        $serial = sprintf(
            'NVPS-%s-%03d',
            $category,
            $number
        );

        $stmt->execute([
            'device_name' => $deviceName,
            'category' => $category,
            'serial_number' => $serial,
            'price_per_day' => $price,
            'status' => $status
        ]);

        $created[] = [
            'device_id' => (int) $stmt->fetchColumn(),

            'device_name' => $deviceName,

            'category' => $category,

            'serial_number' => $serial,

            'price_per_day' => $price,

            'status' => $status
        ];
    }

    // SEMUA BERHASIL -> COMMIT
    $pdo->commit();

    json_response([
        'success' => true,

        'data' => [
            'category' => $category,

            'quantity' => count($created),

            'price_per_day' => $price,

            'devices' => $created
        ]
    ], 201);

} catch (PDOException $e) {
    // ROLLBACK ON DB ERROR
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    // UNIQUE VIOLATION (serial_number duplicate)
    // SQLSTATE 23505 = unique_violation
    if ($e->getCode() === '23505') {
        json_error(
            'CONFLICT',
            'Kode inventaris sudah digunakan',
            409
        );
    }

    error_log(
        'Create device: ' . $e->getMessage()
    );

    json_error(
        'SERVER_ERROR',
        'Gagal menambah perangkat',
        500
    );

} catch (Throwable $e) {
    // CATCH-ALL: Throwable untuk error non-PDO (json_error throw, dll)
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log(
        'Create device: ' . $e->getMessage()
    );

    json_error(
        'SERVER_ERROR',
        'Gagal menambah perangkat',
        500
    );
}