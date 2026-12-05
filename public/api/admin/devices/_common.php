<?php
declare(strict_types=1);

require_once __DIR__ . '/../../../../app/includes/bootstrap.php';

header('Cache-Control: private, no-store');


/* =========================================
   Authorization
   ========================================= */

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
   CSRF Protection
   ========================================= */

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
   Field Validation
   ========================================= */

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
   Category Lock
   ========================================= */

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
   Category Pricing
   ========================================= */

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
   Inventory Number
   ========================================= */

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
   Active Reservation Check
   ========================================= */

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
