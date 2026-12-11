<?php
/**
 * @file update.php
 * @description Admin API - Update Device (Status or Category Price)
 *
 * Endpoint untuk update perangkat PlayStation. 2 action mode:
 * 1. status: Update status device individual (Available <-> Maintenance)
 * 2. category_price: Update harga SEMUA device dalam kategori (PS3/PS4)
 *
 * METHOD: POST
 * AUTH: Admin/Owner session + CSRF token
 * CONTENT-TYPE: application/json
 *
 * REQUEST BODY (action: status):
 * {
 *   "action": "status",
 *   "device_id": 1,
 *   "status": "Maintenance"  // atau "Available"
 * }
 *
 * REQUEST BODY (action: category_price):
 * {
 *   "action": "category_price",
 *   "category": "PS3",
 *   "price_per_day": 150000
 * }
 *
 * RESPONSE (200):
 * {
 *   "success": true,
 *   "data": {
 *     "action": "status",
 *     "device_id": 1,
 *     "device_name": "PS3 - Unit 001",
 *     "status": "Maintenance"
 *   }
 * }
 *
 * OR (category_price):
 * {
 *   "success": true,
 *   "data": {
 *     "action": "category_price",
 *     "category": "PS3",
 *     "updated_units": 5,
 *     "previous_lowest_price": 150000,
 *     "previous_highest_price": 150000,
 *     "price_per_day": 175000
 *   }
 * }
 *
 * BUSINESS RULES:
 * ================
 *
 * ACTION: STATUS (individual device)
 * - Hanya boleh update status (Available <-> Maintenance)
 * - TIDAK boleh ubah price_per_day, device_name, category individual
 *   (harga harus konsisten per kategori, lewat action category_price)
 * - Device dg active reservation TIDAK BOLEH ke Maintenance
 *   (check via admin_device_has_active_reservation)
 * - Row lock: SELECT ... FOR UPDATE pada device row
 *
 * ACTION: CATEGORY_PRICE (bulk update)
 * - Update harga SEMUA device dalam kategori sekaligus
 * - Memastikan konsistensi harga (semua device sama price)
 * - Lock: advisory lock category + SELECT ... FOR UPDATE semua device
 * - Kategori harus sudah punya device (tidak kosong)
 * - Serialization: create.php juga pakai lock kategori yg sama
 *
 * CONCURRENCY:
 * - Advisory lock (pg_advisory_xact_lock) per kategori
 * - Row lock (FOR UPDATE) untuk device individual
 * - create.php & update.php share same lock keys -> serialized
 *
 * ERROR CODES:
 * - 400 INVALID_JSON
 * - 401 UNAUTHORIZED
 * - 403 FORBIDDEN (CSRF/role)
 * - 405 METHOD_NOT_ALLOWED
 * - 422 VALIDATION_ERROR (action, device_id, status, category, price)
 * - 422 INVALID_DEVICE_UPDATE (coba ubah field selain status)
 * - 404 NOT_FOUND (device_id tidak exist)
 * - 409 DEVICE_IN_USE (device booked -> maintenance)
 * - 409 CATEGORY_EMPTY (kategori kosong, tidak bisa update price)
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
        'Gunakan POST',
        405
    );
}

// =========================================
// AUTHORIZATION & CSRF
// =========================================
admin_device_authorize($pdo);
admin_device_require_csrf();

// =========================================
// READ & PARSE INPUT
// =========================================
$input = read_json_body();

// Action: 'status' | 'category_price'
$action = $input['action'] ?? null;

if (
    !is_string($action) ||
    !in_array(
        $action,
        ['status', 'category_price'],
        true
    )
) {
    json_error(
        'VALIDATION_ERROR',
        'Action harus status atau category_price',
        422
    );
}


/* =========================================
   VALIDATE REQUEST PER ACTION
   ========================================= */

if ($action === 'status') {
    // -----------------------------------------
    // ACTION: STATUS (INDIVIDUAL DEVICE)
    // -----------------------------------------
    // device_id: required, positive integer
    $id = filter_var(
        $input['device_id'] ?? null,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );

    if ($id === false || $id === null) {
        json_error(
            'VALIDATION_ERROR',
            'Device ID tidak valid',
            422
        );
    }

    // FORBIDDEN: price_per_day, device_name, category tidak bisa diubah individual
    // Harga harus konsisten per kategori (lewat category_price action)
    if (
        array_key_exists('price_per_day', $input) ||
        array_key_exists('device_name', $input) ||
        array_key_exists('category', $input)
    ) {
        json_error(
            'INVALID_DEVICE_UPDATE',
            'Edit Device hanya dapat mengubah status perangkat',
            422
        );
    }

    // status: 'Available' atau 'Maintenance'
    $status = admin_device_status(
        $input['status'] ?? null
    );

} else {
    // -----------------------------------------
    // ACTION: CATEGORY_PRICE (BULK UPDATE)
    // -----------------------------------------
    // category: 'PS3' atau 'PS4'
    $category = admin_device_category(
        $input['category'] ?? null
    );

    // price_per_day: required, integer 1-99999999
    $price = admin_device_price(
        $input['price_per_day'] ?? null
    );
}


/* =========================================
   EXECUTE UPDATE IN TRANSACTION
   ========================================= */

try {
    $pdo->beginTransaction();


    /* =====================================
       ACTION: STATUS - UPDATE INDIVIDUAL DEVICE
       ===================================== */

    if ($action === 'status') {

        // -----------------------------------------
        // ROW LOCK: SELECT FOR UPDATE
        // -----------------------------------------
        // Lock device row untuk prevent concurrent update
        // dan check active reservation dalam transaksi yg sama
        $stmt = $pdo->prepare(
            "SELECT
                device_id,
                device_name,
                category,
                status
             FROM device
             WHERE device_id = :id
             FOR UPDATE"
        );

        $stmt->execute([
            'id' => $id
        ]);

        $device = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$device) {
            $pdo->rollBack();

            json_error(
                'NOT_FOUND',
                'Perangkat tidak ditemukan',
                404
            );
        }

        // -----------------------------------------
        // BUSINESS RULE: DEVICE IN USE -> NO MAINTENANCE
        // -----------------------------------------
        // Jika mau set Maintenance, cek apakah device punya
        // active reservation (booking/rental aktif)
        if (
            $status === 'Maintenance' &&
            admin_device_has_active_reservation(
                $pdo,
                $id
            )
        ) {
            $pdo->rollBack();

            json_error(
                'DEVICE_IN_USE',
                'Perangkat masih memiliki booking/rental aktif',
                409
            );
        }

        // -----------------------------------------
        // UPDATE STATUS
        // -----------------------------------------
        $stmt = $pdo->prepare(
            "UPDATE device
             SET status = :status
             WHERE device_id = :device_id"
        );

        $stmt->execute([
            'status' => $status,
            'device_id' => $id
        ]);

        $pdo->commit();

        json_response([
            'success' => true,

            'data' => [
                'action' => 'status',

                'device_id' => $id,

                'device_name' =>
                    $device['device_name'],

                'status' => $status
            ]
        ]);

        exit;
    }


    /* =====================================
       ACTION: CATEGORY_PRICE - BULK UPDATE
       ===================================== */

    // -----------------------------------------
    // ADVISORY LOCK CATEGORY
    // -----------------------------------------
    // Serialize dengan create.php (sama key: 4242 + category_id)
    // Mencegah race condition: create + update price bersamaan
    admin_device_lock_category(
        $pdo,
        $category
    );

    // -----------------------------------------
    // ROW LOCK: ALL DEVICES IN CATEGORY
    // -----------------------------------------
    // SELECT FOR UPDATE semua device di kategori
    // ORDER BY device_id untuk deadlock prevention (consistent order)
    // Konsisten dengan checkout logic yang juga lock by device_id order
    $stmt = $pdo->prepare(
        "SELECT device_id
         FROM device
         WHERE category = :category
         ORDER BY device_id
         FOR UPDATE"
    );

    $stmt->execute([
        'category' => $category
    ]);

    $deviceIds = $stmt->fetchAll(
        PDO::FETCH_COLUMN
    );

    // Kategori harus punya device (tidak kosong)
    // create.php handle kategori kosong (initial price)
    if (!$deviceIds) {
        $pdo->rollBack();

        json_error(
            'CATEGORY_EMPTY',
            "Kategori {$category} belum memiliki perangkat",
            409
        );
    }

    // -----------------------------------------
    // GET OLD PRICING FOR RESPONSE
    // -----------------------------------------
    $oldPricing = admin_device_category_pricing(
        $pdo,
        $category
    );

    // -----------------------------------------
    // BULK UPDATE PRICE
    // -----------------------------------------
    // Single UPDATE statement untuk semua device di kategori
    $stmt = $pdo->prepare(
        "UPDATE device
         SET price_per_day = :price
         WHERE category = :category"
    );

    $stmt->execute([
        'price' => $price,
        'category' => $category
    ]);

    $updatedUnits = $stmt->rowCount();

    $pdo->commit();

    json_response([
        'success' => true,

        'data' => [
            'action' => 'category_price',

            'category' => $category,

            'updated_units' => $updatedUnits,

            'previous_lowest_price' =>
                $oldPricing['lowest_price'],

            'previous_highest_price' =>
                $oldPricing['highest_price'],

            'price_per_day' => $price
        ]
    ]);

} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log(
        'Update device: ' . $e->getMessage()
    );

    json_error(
        'SERVER_ERROR',
        'Gagal memperbarui perangkat',
        500
    );
}