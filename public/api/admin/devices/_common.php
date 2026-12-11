<?php
/**
 * @file _common.php
 * @description Admin Device API Shared Functions
 *
 * File common/shared functions untuk semua admin device endpoints:
 * - create.php, list.php, schedule.php, update.php
 *
 * BERISI HELPER FUNCTIONS:
 * 1. admin_device_authorize() - Auth & role verification
 * 2. admin_device_require_csrf() - CSRF protection
 * 3. Field validation: category, status, price, quantity
 * 4. admin_device_lock_category() - Advisory lock per category
 * 5. admin_device_category_pricing() - Get pricing stats
 * 6. admin_device_next_number() - Generate next serial number
 * 7. admin_device_has_active_reservation() - Check device availability
 *
 * SECURITY FEATURES:
 * - All functions use strict typing (declare strict_types=1)
 * - require_login(['admin', 'owner']) for authorization
 * - CSRF: Sec-Fetch-Site + X-CSRF-Token (hash_equals timing safe)
 * - Advisory locks (pg_advisory_xact_lock) for category-level serialization
 * - Input validation dengan json_error() consistent error format
 * - Cache-Control: private, no-store
 *
 * USAGE:
 * ======
 * require_once __DIR__ . '/_common.php';
 *
 * $auth = admin_device_authorize($pdo);
 * admin_device_require_csrf();
 * $category = admin_device_category($input['category']);
 * // ... etc
 *
 * @author NovaPS Team
 * @version 1.0.0
 */

declare(strict_types=1);

require_once __DIR__ . '/../../../../app/includes/bootstrap.php';

/**
 * CACHE CONTROL
 * =============
 * private, no-store: prevent caching admin device API responses.
 * Applied to all endpoints including this common file.
 */
header('Cache-Control: private, no-store');


/* =========================================
   AUTHORIZATION
   ========================================= */

/**
 * admin_device_authorize
 * --------------------
 * Verifikasi autentikasi & autorisasi admin/owner.
 *
 * @param PDO $pdo Database connection
 * @return array $auth Data user: ['user_id', 'full_name', 'role', ...]
 * @throws json_error 401 UNAUTHORIZED / 403 FORBIDDEN
 *
 * FLOW:
 * 1. require_login(['admin', 'owner']) - validasi session & role
 * 2. Validate user_id dari auth (filter_var int >= 1)
 * 3. Query DB: SELECT role FROM users WHERE user_id = :id AND role IN ('admin','owner')
 * 4. Cross-check: DB role harus match session role (prevent session tampering)
 * 5. Return $auth array
 *
 * KENAPA CROSS-CHECK ROLE?
 * Session bisa dimanipulasi (kalau attacker bisa set session).
 * Query ke DB memastikan role di database masih valid.
 */
function admin_device_authorize(PDO $pdo): array
{
    $auth = require_login(['admin', 'owner']);

    $id = filter_var(
        $auth['user_id'] ?? null,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );

    if ($id === false || $id === null) {
        json_error(
            'UNAUTHORIZED',
            'Session tidak valid',
            401
        );
    }

    $stmt = $pdo->prepare(
        "SELECT role
         FROM users
         WHERE user_id = :id
           AND role IN ('admin', 'owner')"
    );

    $stmt->execute(['id' => $id]);

    if ($stmt->fetchColumn() !== ($auth['role'] ?? null)) {
        json_error(
            'FORBIDDEN',
            'Akun admin tidak valid',
            403
        );
    }

    return $auth;
}


/* =========================================
   CSRF PROTECTION
   ========================================= */

/**
 * admin_device_require_csrf
 * -------------------------
 * Validasi CSRF token untuk mutating operations (POST/PUT/DELETE).
 *
 * @return void
 * @throws json_error 403 FORBIDDEN
 *
 * DUAL LAYER PROTECTION:
 * 1. Sec-Fetch-Site header check (browser-enforced):
 *    - 'same-origin' = request dari domain yg sama (allowed)
 *    - 'cross-site' / 'same-site' / 'none' = blocked
 *    - Empty string = browser lama/tidak support -> allow (fallback)
 *
 * 2. X-CSRF-Token header validation (double-submit cookie):
 *    - Expected: $_SESSION['admin_csrf'] (64 char hex, generated at login)
 *    - Supplied: $_SERVER['HTTP_X_CSRF_TOKEN'] (dari header)
 *    - hash_equals() untuk TIMING ATTACK SAFE comparison
 *    - Validasi format: is_string + strlen === 64
 *
 * KEDUANYA HARUS LOLOS -> request valid.
 */
function admin_device_require_csrf(): void
{
    $fetchSite = $_SERVER['HTTP_SEC_FETCH_SITE'] ?? '';

    if ($fetchSite !== '' && $fetchSite !== 'same-origin') {
        json_error(
            'FORBIDDEN',
            'Cross-site request ditolak',
            403
        );
    }

    $expected = $_SESSION['admin_csrf'] ?? '';
    $supplied = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';

    if (
        !is_string($expected) ||
        strlen($expected) !== 64 ||
        !is_string($supplied) ||
        !hash_equals($expected, $supplied)
    ) {
        json_error(
            'FORBIDDEN',
            'CSRF token tidak valid',
            403
        );
    }
}


/* =========================================
   FIELD VALIDATION
   ========================================= */

/**
 * admin_device_category
 * ---------------------
 * Validasi kategori perangkat: hanya 'PS3' atau 'PS4'.
 *
 * @param mixed $value Input value
 * @return string Validated category ('PS3'|'PS4')
 * @throws json_error 422 VALIDATION_ERROR
 */
function admin_device_category(mixed $value): string
{
    if (
        !is_string($value) ||
        !in_array($value, ['PS3', 'PS4'], true)
    ) {
        json_error(
            'VALIDATION_ERROR',
            'Kategori perangkat harus PS3 atau PS4',
            422
        );
    }

    return $value;
}

/**
 * admin_device_status
 * -------------------
 * Validasi status perangkat: hanya 'Available' atau 'Maintenance'.
 *
 * @param mixed $value Input value
 * @return string Validated status
 * @throws json_error 422 VALIDATION_ERROR
 */
function admin_device_status(mixed $value): string
{
    if (
        !is_string($value) ||
        !in_array(
            $value,
            ['Available', 'Maintenance'],
            true
        )
    ) {
        json_error(
            'VALIDATION_ERROR',
            'Status perangkat tidak valid',
            422
        );
    }

    return $value;
}

/**
 * admin_device_price
 * ------------------
 * Validasi harga harian: integer positif 1 - 99,999,999 (max ~100 juta).
 *
 * @param mixed $value Input value
 * @return int Validated price (rupiah)
 * @throws json_error 422 VALIDATION_ERROR
 *
 * Note: pakai is_int() strict (bukan filter_var) karena JSON number
 * bisa jadi float. is_int() memastikan integer type.
 * Range: 1 - 99,999,999 (8 digit, cukup untuk harga rental harian)
 */
function admin_device_price(mixed $value): int
{
    if (
        !is_int($value) ||
        $value < 1 ||
        $value > 99999999
    ) {
        json_error(
            'VALIDATION_ERROR',
            'Harga harian harus berupa bilangan bulat positif',
            422
        );
    }

    return $value;
}

/**
 * admin_device_quantity
 * ---------------------
 * Validasi jumlah unit: integer 1 - 50.
 *
 * @param mixed $value Input value
 * @return int Validated quantity
 * @throws json_error 422 VALIDATION_ERROR
 *
 * Max 50 unit per category per operation (batch create/update).
 * Mencegah bulk insert berlebihan.
 */
function admin_device_quantity(mixed $value): int
{
    if (
        !is_int($value) ||
        $value < 1 ||
        $value > 50
    ) {
        json_error(
            'VALIDATION_ERROR',
            'Jumlah perangkat harus antara 1 sampai 50',
            422
        );
    }

    return $value;
}


/* =========================================
   CATEGORY LOCK (ADVISORY LOCK)
   ========================================= */

/**
 * admin_device_lock_category
 * --------------------------
 * Acquire PostgreSQL advisory transaction lock untuk kategori.
 *
 * @param PDO $pdo Database connection
 * @param string $category 'PS3' atau 'PS4'
 * @return void
 *
 * MEKANISME:
 * pg_advisory_xact_lock(key1, key2) - lock otomatis release di END TRANSACTION.
 * - key1 = 4242 (constant namespace NovaPS)
 * - key2 = category_id (3 untuk PS3, 4 untuk PS4)
 *
 * TUJUAN:
 * Serialize concurrent operations pada KATEGORI YANG SAMA.
 * Contoh: 2 admin create PS3 device bersamaan -> queue, tidak race condition.
 * Kategori berbeda (PS3 vs PS4) -> parallel (lock beda key2).
 *
 * KENAPA ADVISORY LOCK BUKAN ROW LOCK?
 * - Row lock butuh row existing (INSERT tidak ada row)
 * - Advisory lock works pada logical key (category)
 * - Auto-release di transaction end (tidak perlu manual unlock)
 * - Non-blocking untuk kategori lain
 *
 * PENTING: Harus dipanggil DI DALAM TRANSAKSI (beginTransaction dulu).
 */
function admin_device_lock_category(
    PDO $pdo,
    string $category
): void {
    $stmt = $pdo->prepare(
        "SELECT pg_advisory_xact_lock(
            4242,
            :category_id
        )"
    );

    $stmt->execute([
        'category_id' => $category === 'PS3' ? 3 : 4
    ]);
}


/* =========================================
   CATEGORY PRICING QUERY
   ========================================= */

/**
 * admin_device_category_pricing
 * -----------------------------
 * Ambil statistik pricing untuk kategori tertentu.
 *
 * @param PDO $pdo Database connection
 * @param string $category 'PS3' atau 'PS4'
 * @return array [
 *   'total_units' => int,
 *   'price_variations' => int,
 *   'lowest_price' => float|null,
 *   'highest_price' => float|null
 * ]
 *
 * QUERY:
 * SELECT COUNT(*) total_units,
 *        COUNT(DISTINCT price_per_day) price_variations,
 *        MIN(price_per_day) lowest_price,
 *        MAX(price_per_day) highest_price
 * FROM device WHERE category = :category
 *
 * DIGUNAKAN DI: admin-units-ssr.js untuk tampilkan pricing summary per kategori.
 */
function admin_device_category_pricing(
    PDO $pdo,
    string $category
): array {
    $stmt = $pdo->prepare(
        "SELECT
            COUNT(*) AS total_units,
            COUNT(DISTINCT price_per_day) AS price_variations,
            MIN(price_per_day) AS lowest_price,
            MAX(price_per_day) AS highest_price
         FROM device
         WHERE category = :category"
    );

    $stmt->execute([
        'category' => $category
    ]);

    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return [
        'total_units' => (int) $row['total_units'],

        'price_variations' =>
            (int) $row['price_variations'],

        'lowest_price' =>
            $row['lowest_price'] !== null
                ? (float) $row['lowest_price']
                : null,

        'highest_price' =>
            $row['highest_price'] !== null
                ? (float) $row['highest_price']
                : null
    ];
}


/* =========================================
   INVENTORY NUMBER GENERATION
   ========================================= */

/**
 * admin_device_next_number
 * ------------------------
 * Generate next serial number untuk kategori.
 *
 * @param PDO $pdo Database connection
 * @param string $category 'PS3' atau 'PS4'
 * @return int Next number (1-based)
 *
 * SERIAL NUMBER FORMAT: NVPS-PS3-001, NVPS-PS4-015, etc.
 * Pattern regex: ^NVPS-PS[34]-([0-9]+)$
 *
 * LOGIC:
 * 1. Filter device WHERE category = :category AND serial_number ~ pattern
 * 2. Extract number part: SUBSTRING(serial_number FROM '^NVPS-PS[34]-([0-9]+)$')::BIGINT
 * 3. MAX() + COALESCE(..., 0) -> current max number (0 jika belum ada)
 * 4. Return max + 1
 *
 * CONCURRENCY: Dipanggil dalam transaksi dengan advisory lock category,
 * jadi tidak akan duplicate number.
 */
function admin_device_next_number(
    PDO $pdo,
    string $category
): int {
    $stmt = $pdo->prepare(
        "SELECT COALESCE(
            MAX(
                SUBSTRING(
                    serial_number
                    FROM '^NVPS-PS[34]-([0-9]+)$'
                )::BIGINT
            ),
            0
         )
         FROM device
         WHERE category = :category
           AND serial_number ~ :pattern"
    );

    $stmt->execute([
        'category' => $category,

        'pattern' =>
            '^NVPS-' . $category . '-[0-9]+$'
    ]);

    return (int) $stmt->fetchColumn() + 1;
}


/* =========================================
   ACTIVE RESERVATION CHECK
   ========================================= */

/**
 * admin_device_has_active_reservation
 * -----------------------------------
 * Cek apakah device memiliki reservasi aktif (tidak bisa di-delete/maintenance).
 *
 * @param PDO $pdo Database connection
 * @param int $deviceId Device ID
 * @return bool True jika ada reservasi aktif
 *
 * DEFINISI "AKTIF" (rental + booking + payment):
 * - rental.rental_status IN ('Booked', 'Rented', 'Overdue')
 * - booking.fulfillment_status <> 'Cancelled'
 * - payment.payment_status IN ('Pending', 'AwaitingVerification', 'Paid')
 * - Payment tidak expired:
 *     (payment_status <> 'Pending'
 *      OR payment_expires_at IS NULL
 *      OR payment_expires_at > statement_timestamp())
 *
 * statement_timestamp() = transaction start time (consistent dalam transaksi).
 *
 * DIGUNAKAN DI:
 * - update.php: prevent status change ke Maintenance jika device booked
 * - delete (jika ada): prevent delete device dengan active reservation
 *
 * RETURN: true = device SEDANG DIPAKAI / TERBOOKING, false = bebas.
 */
function admin_device_has_active_reservation(
    PDO $pdo,
    int $deviceId
): bool {
    $stmt = $pdo->prepare(
        "SELECT EXISTS (
            SELECT 1
            FROM rental r
            JOIN booking b
                ON b.booking_id = r.booking_id
            JOIN payment p
                ON p.booking_id = b.booking_id
            WHERE r.device_id = :device_id
              AND r.rental_status IN (
                  'Booked',
                  'Rented',
                  'Overdue'
              )
              AND b.fulfillment_status <> 'Cancelled'
              AND p.payment_status IN (
                  'Pending',
                  'AwaitingVerification',
                  'Paid'
              )
              AND (
                  p.payment_status <> 'Pending'
                  OR p.payment_expires_at IS NULL
                  OR p.payment_expires_at >
                     statement_timestamp()
              )
        )"
    );

    $stmt->execute([
        'device_id' => $deviceId
    ]);

    return in_array(
        $stmt->fetchColumn(),
        [true, 1, '1', 't', 'true'],
        true
    );
}