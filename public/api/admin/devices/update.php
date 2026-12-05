<?php
declare(strict_types=1);

require_once __DIR__ . '/_common.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error(
        'METHOD_NOT_ALLOWED',
        'Gunakan POST',
        405
    );
}

admin_device_authorize($pdo);
admin_device_require_csrf();

$input = read_json_body();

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
   Validate Request
   ========================================= */

if ($action === 'status') {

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

    // Harga tidak boleh diubah secara individual.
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

    $status = admin_device_status(
        $input['status'] ?? null
    );

} else {

    $category = admin_device_category(
        $input['category'] ?? null
    );

    $price = admin_device_price(
        $input['price_per_day'] ?? null
    );
}


try {
    $pdo->beginTransaction();


    /* =====================================
       Update Individual Device Status
       ===================================== */

    if ($action === 'status') {

        // Kunci perangkat yang akan diperbarui.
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

        // Perangkat dengan reservasi aktif
        // tidak boleh masuk maintenance.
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
       Update Category Price
       ===================================== */

    // Gunakan lock yang sama dengan create.php.
    admin_device_lock_category(
        $pdo,
        $category
    );

    // Kunci seluruh perangkat secara berurutan
    // untuk menjaga konsistensi dengan checkout.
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

    if (!$deviceIds) {
        $pdo->rollBack();

        json_error(
            'CATEGORY_EMPTY',
            "Kategori {$category} belum memiliki perangkat",
            409
        );
    }

    // Ambil harga lama sebagai informasi response.
    $oldPricing = admin_device_category_pricing(
        $pdo,
        $category
    );

    // Perbarui seluruh perangkat dalam kategori.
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
