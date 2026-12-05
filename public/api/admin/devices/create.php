<?php
declare(strict_types=1);

require_once __DIR__ . '/_common.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error(
        'METHOD_NOT_ALLOWED',
        'Gunakan method POST',
        405
    );
}

admin_device_authorize($pdo);
admin_device_require_csrf();

$input = read_json_body();

$category = admin_device_category(
    $input['category'] ?? null
);

$quantity = admin_device_quantity(
    $input['quantity'] ?? 1
);

$status = admin_device_status(
    $input['status'] ?? 'Available'
);

$initialPrice = array_key_exists(
    'price_per_day',
    $input
) ? admin_device_price(
    $input['price_per_day']
) : null;

try {
    $pdo->beginTransaction();

    // 1. Kunci kategori untuk mencegah konflik
    // penomoran dan perubahan harga bersamaan.
    admin_device_lock_category(
        $pdo,
        $category
    );

    // 2. Ambil informasi harga kategori.
    $pricing = admin_device_category_pricing(
        $pdo,
        $category
    );

    // Harga perangkat harus seragam.
    if ($pricing['price_variations'] > 1) {
        $pdo->rollBack();

        json_error(
            'INCONSISTENT_CATEGORY_PRICE',
            "Harga perangkat {$category} belum seragam. " .
            "Perbarui harga kategori terlebih dahulu.",
            409
        );
    }

    // 3. Tentukan harga perangkat baru.
    if ($pricing['total_units'] === 0) {

        // Kategori belum memiliki perangkat.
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

        // Gunakan harga aktual kategori dari database.
        $price = $pricing['lowest_price'];

        // Jangan mengizinkan harga individual berbeda.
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

    // 4. Cari nomor inventaris berikutnya.
    $nextNumber = admin_device_next_number(
        $pdo,
        $category
    );

    // 5. Siapkan query INSERT.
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

    // 6. Tambahkan seluruh perangkat.
    for ($i = 0; $i < $quantity; $i++) {

        $number = $nextNumber + $i;

        $deviceName = sprintf(
            '%s - Unit %03d',
            $category,
            $number
        );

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

    // Seluruh perangkat berhasil ditambahkan.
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
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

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
