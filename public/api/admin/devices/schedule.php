<?php
declare(strict_types=1);

require_once __DIR__ . '/_common.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    json_error('METHOD_NOT_ALLOWED', 'Gunakan method GET', 405);
}

admin_device_authorize($pdo);


/* =========================================
   Validate Schedule Range
   ========================================= */

$timezone = new DateTimeZone('Asia/Jakarta');

$now = new DateTimeImmutable('now', $timezone);

$rawStart = $_GET['start'] ??
    $now->format('Y-m-d');

if (!is_string($rawStart)) {
    json_error('VALIDATION_ERROR', 'Tanggal awal tidak valid', 422);
}

$rangeStart = DateTimeImmutable::createFromFormat(
    '!Y-m-d',
    $rawStart,
    $timezone
);

if ($rangeStart === false || $rangeStart->format('Y-m-d') !== $rawStart) {
    json_error('VALIDATION_ERROR', 'Gunakan format tanggal YYYY-MM-DD', 422);
}

$days = filter_var(
    $_GET['days'] ?? 14,
    FILTER_VALIDATE_INT,
    [
        'options' => [
            'min_range' => 1,
            'max_range' => 31
        ]
    ]
);

if ($days === false || $days === null) {
    json_error('VALIDATION_ERROR', 'Rentang scheduler harus 1 sampai 31 hari', 422);
}

$rangeEnd = $rangeStart->modify("+{$days} days");

$category = $_GET['category'] ?? 'all';

if ($category !== 'all') {
    $category = admin_device_category($category);
}


/* =========================================
   Event Display Configuration
   ========================================= */

$eventStyles = [
    'PendingPayment' => [
        'label' => 'Pending Payment',
        'color' => '#64748b',
        'font' => '#ffffff'
    ],

    'AwaitingVerification' => [
        'label' => 'Awaiting Verification',
        'color' => '#eab308',
        'font' => '#422006'
    ],

    'Confirmed' => [
        'label' => 'Confirmed Reservation',
        'color' => '#6366f1',
        'font' => '#ffffff'
    ],

    'DelayedDelivery' => [
        'label' => 'Delayed Delivery',
        'color' => '#c2410c',
        'font' => '#ffffff'
    ],

    'Shipped' => [
        'label' => 'On Delivery',
        'color' => '#0284c7',
        'font' => '#ffffff'
    ],

    'Rented' => [
        'label' => 'Rented',
        'color' => '#16a34a',
        'font' => '#ffffff'
    ],

    'Overdue' => [
        'label' => 'Overdue',
        'color' => '#dc2626',
        'font' => '#ffffff'
    ],

    'Returned' => [
        'label' => 'Returned',
        'color' => '#94a3b8',
        'font' => '#0f172a'
    ],

    'Maintenance' => [
        'label' => 'Maintenance',
        'color' => '#d97706',
        'font' => '#ffffff'
    ]
];


/* =========================================
   Date Formatting
   ========================================= */

// DayPilot receives local WIB wall-clock values.
$formatScheduleDate = static function (
    DateTimeImmutable $date
) use ($timezone): string {
    return $date->setTimezone($timezone)->format('Y-m-d\TH:i:s');
};

$parseScheduleDate = static function (
    mixed $value
) use ($timezone): ?DateTimeImmutable {

    if ($value === null) {
        return null;
    }

    return (new DateTimeImmutable((string) $value))->setTimezone($timezone);
};


/* =========================================
   Load Schedule
   ========================================= */

try {

    // Keep a consistent snapshot for resources and events.
    // This endpoint does not modify booking/rental data.
    $pdo->beginTransaction();

    $pdo->exec(
        "SET TRANSACTION ISOLATION LEVEL
         REPEATABLE READ, READ ONLY"
    );

    $categoryFilter = '';

    $deviceParams = [];

    if ($category !== 'all') {

        $categoryFilter = 'WHERE d.category = :category';

        $deviceParams['category'] = $category;
    }


    /* =====================================
       1. Load Device Resources
       ===================================== */

    $deviceStmt = $pdo->prepare(
        "SELECT
            d.device_id,
            d.device_name,
            d.serial_number,
            d.category,
            d.status,
            d.price_per_day
         FROM device d
         {$categoryFilter}
         ORDER BY
            d.category,
            d.serial_number,
            d.device_id"
    );

    $deviceStmt->execute($deviceParams);

    $devices = $deviceStmt->fetchAll(
        PDO::FETCH_ASSOC
    );

    $resources = [];
    $events = [];

    foreach ($devices as $device) {
        $deviceId = (int) $device['device_id'];
        $resources[] = [
            // DayPilot resource identifier.
            'id' => (string) $deviceId,
            'name' => $device['device_name'],
            'tags' => [
                'device_id' => $deviceId,
                'serial_number' => $device['serial_number'],
                'category' => $device['category'],
                'status' => $device['status'],
                'price_per_day' => (float) $device['price_per_day']
            ]
        ];

        /* =================================
           Maintenance Event
           ================================= */

        if ($device['status'] === 'Maintenance' && $rangeEnd > $now) {
            // Maintenance has no estimated completion
            // timestamp in the current database.
            $maintenanceStart =
                $rangeStart > $now
                    ? $rangeStart
                    : $now;

            $style = $eventStyles['Maintenance'];

            $events[] = [
                'id' => 'maintenance-' . $deviceId,
                'resource' => (string) $deviceId,
                'start' =>
                    $formatScheduleDate(
                        $maintenanceStart
                    ),
                'end' =>
                    $formatScheduleDate($rangeEnd),
                'text' => $style['label'],
                'backColor' => $style['color'],
                'fontColor' => $style['font'],
                'borderColor' => $style['color'],
                'tags' => [
                    'type' => 'maintenance',
                    'device_id' => $deviceId,
                    'device_name' => $device['device_name'],
                    'status' => 'Maintenance',
                    'open_ended' => true
                ]
            ];
        }
    }

    /* =====================================
       2. Load Rental Schedule
       ===================================== */

    $rentalCategoryFilter = '';

    $rentalParams = [
        'range_start' => $rangeStart->format('Y-m-d H:i:sP'),
        'range_end' => $rangeEnd->format('Y-m-d H:i:sP'),
        'as_of' => $now->format('Y-m-d H:i:sP')
    ];

    if ($category !== 'all') {
        $rentalCategoryFilter = 'AND d.category = :category';
        $rentalParams['category'] = $category;
    }

    $rentalStmt = $pdo->prepare(
        "WITH schedule_range AS (
            SELECT
                CAST(:range_start AS TIMESTAMPTZ)
                    AS range_start,

                CAST(:range_end AS TIMESTAMPTZ)
                    AS range_end,

                CAST(:as_of AS TIMESTAMPTZ)
                    AS as_of
         )
         SELECT
            r.rental_id,
            r.booking_id,
            r.device_id,

            r.start_time,
            r.end_time,
            r.duration_hours,

            r.price_per_day,
            r.total_cost,

            r.rental_status,
            r.rented_at,
            r.overdue_at,
            r.returned_at,

            b.booking_code,
            b.fulfillment_status,
            b.scheduled_at,
            b.shipped_at,

            p.payment_method,
            p.payment_status,

            d.device_name,
            d.serial_number,
            d.category,

            u.full_name AS customer_name

         FROM v_rental r

         JOIN booking b
            ON b.booking_id = r.booking_id

         JOIN payment p
            ON p.booking_id = b.booking_id

         JOIN device d
            ON d.device_id = r.device_id

         JOIN users u
            ON u.user_id = b.customer_id

         CROSS JOIN schedule_range sr

         WHERE b.fulfillment_status <> 'Cancelled'

           AND r.rental_status IN (
                'Booked',
                'Rented',
                'Overdue',
                'Returned'
           )

           AND p.payment_status IN (
                'Pending',
                'AwaitingVerification',
                'Paid'
           )

           AND (
                p.payment_status <> 'Pending'
                OR p.payment_expires_at IS NULL
                OR p.payment_expires_at > sr.as_of
           )

           {$rentalCategoryFilter}

           AND (

                -- Returned rental history.
                (
                    r.rental_status = 'Returned'
                    AND r.returned_at IS NOT NULL
                    AND r.start_time < sr.range_end
                    AND r.returned_at > sr.range_start
                )

                OR

                -- Open-ended overdue rentals.
                (
                    (
                        r.rental_status = 'Overdue'
                        OR (
                            r.rental_status = 'Rented'
                            AND r.end_time < sr.as_of
                        )
                    )
                    AND r.start_time < sr.range_end
                )

                OR

                -- Devices currently being delivered.
                (
                    r.rental_status = 'Booked'
                    AND b.fulfillment_status = 'Shipped'
                    AND p.payment_status = 'Paid'
                    AND COALESCE(
                        b.shipped_at,
                        r.start_time
                    ) < sr.range_end
                )

                OR

                -- Confirmed pre-orders with delayed delivery.
                (
                    r.rental_status = 'Booked'
                    AND b.fulfillment_status = 'Confirmed'
                    AND p.payment_status = 'Paid'
                    AND b.scheduled_at IS NOT NULL
                    AND b.scheduled_at < sr.as_of
                    AND r.start_time < sr.range_end
                )

                OR

                -- Normal reservation/rental overlap.
                (
                    r.rental_status IN (
                        'Booked',
                        'Rented'
                    )
                    AND r.start_time < sr.range_end
                    AND r.end_time > sr.range_start
                )
           )

         ORDER BY
            r.device_id,
            r.start_time,
            r.rental_id"
    );

    $rentalStmt->execute($rentalParams);

    $rentals = $rentalStmt->fetchAll(
        PDO::FETCH_ASSOC
    );


    /* =====================================
       3. Convert Rentals to Events
       ===================================== */

    foreach ($rentals as $rental) {
        $rentalStart = $parseScheduleDate(
            $rental['start_time']
        );

        $expectedEnd = $parseScheduleDate(
            $rental['end_time']
        );

        $scheduledAt = $parseScheduleDate(
            $rental['scheduled_at']
        );

        $returnedAt = $parseScheduleDate(
            $rental['returned_at']
        );

        $shippedAt = $parseScheduleDate(
            $rental['shipped_at']
        );

        if ($rentalStart === null || $expectedEnd === null) {
            continue;
        }

        $rentalStatus = $rental['rental_status'];

        $fulfillmentStatus = $rental['fulfillment_status'];

        $paymentStatus = $rental['payment_status'];

        $eventStatus = 'PendingPayment';

        $eventStart = $rentalStart;

        $eventEnd = $expectedEnd;

        $openEnded = false;


        /* =================================
           Determine Display Status
           ================================= */

        if ($rentalStatus === 'Returned') {

            $eventStatus = 'Returned';

            if ($returnedAt !== null) {
                $eventEnd = $returnedAt;
            }

        } elseif ($rentalStatus === 'Overdue' ||($rentalStatus === 'Rented' &&$expectedEnd < $now)) {
            $eventStatus = 'Overdue';

            $eventEnd = $rangeEnd;

            $openEnded = true;

        } elseif ($rentalStatus === 'Rented') {

            $eventStatus = 'Rented';

        } elseif ($fulfillmentStatus === 'Shipped' && $paymentStatus === 'Paid') {

            $eventStatus = 'Shipped';

            if ($shippedAt !== null && $shippedAt < $eventStart) {
                $eventStart = $shippedAt;
            }
            // The existing availability logic blocks
            // shipped devices until delivery is completed.
            $eventEnd = $rangeEnd;

            $openEnded = true;

        } elseif (
            $rentalStatus === 'Booked' &&
            $fulfillmentStatus === 'Confirmed' &&
            $paymentStatus === 'Paid' &&
            $scheduledAt !== null &&
            $scheduledAt < $now
        ) {
            $eventStatus = 'DelayedDelivery';

            //Keep unresolved reservations visible
            $eventEnd = $rangeEnd;

            $openEnded = true;

        } elseif ($paymentStatus === 'Paid') {
            $eventStatus = 'Confirmed';

        } elseif ($paymentStatus === 'AwaitingVerification') {
            $eventStatus = 'AwaitingVerification';
        }

        /* =================================
           Validate Visible Interval
           ================================= */

        if ($eventEnd <= $eventStart || $eventStart >= $rangeEnd || $eventEnd <= $rangeStart) {
            continue;
        }

        // Clip displayed event to the requested range.
        $visibleStart = $eventStart < $rangeStart
            ? $rangeStart
            : $eventStart;

        $visibleEnd = $eventEnd > $rangeEnd
            ? $rangeEnd
            : $eventEnd;

        $style = $eventStyles[$eventStatus];

        $bookingCode = (string)
            $rental['booking_code'];

        $bookingType = $scheduledAt !== null
            ? 'Pre-order'
            : 'Rent Now';


        /* =================================
           Build DayPilot Event
           ================================= */

        $events[] = [
            'id' => 'rental-' . $rental['rental_id'],
            'resource' => (string) $rental['device_id'],
            'start' => $formatScheduleDate($visibleStart),
            'end' => $formatScheduleDate($visibleEnd),
            'text' =>$style['label'] . ' | ' . $bookingCode,
            'backColor' => $style['color'],
            'fontColor' => $style['font'],
            'borderColor' => $style['color'],
            'tags' => [
                'type' => 'rental',
                'rental_id' => (int) $rental['rental_id'],
                'booking_id' => (int) $rental['booking_id'],
                'booking_code' => $bookingCode,
                'booking_type' => $bookingType,
                'customer_name' => $rental['customer_name'],
                'device_id' => (int) $rental['device_id'],
                'device_name' => $rental['device_name'],
                'serial_number' => $rental['serial_number'],
                'category' => $rental['category'],
                'display_status' => $style['label'],
                'display_status_code' => $eventStatus,
                'rental_status' => $rentalStatus,
                'fulfillment_status' => $fulfillmentStatus,
                'payment_status' => $paymentStatus,
                'payment_method' => $rental['payment_method'],
                'duration_hours' => (int) $rental['duration_hours'],
                'price_per_day' => (float) $rental['price_per_day'],
                'total_cost' => (float) $rental['total_cost'],
                'start_time' => $formatScheduleDate($rentalStart),
                'expected_end' => $formatScheduleDate($expectedEnd),
                'scheduled_at' =>
                    $scheduledAt !== null
                        ? $formatScheduleDate($scheduledAt)
                        : null,
                'returned_at' =>
                    $returnedAt !== null
                        ? $formatScheduleDate($returnedAt)
                        : null,
                'delivery_delay_minutes' => 
                    $eventStatus === 'DelayedDelivery' &&
                    $scheduledAt !== null
                        ? intdiv(max(0, $now->getTimestamp() - $scheduledAt->getTimestamp()), 60)
                        : null,
                'open_ended' => $openEnded
            ]
        ];
    }

    $pdo->commit();

    /* =====================================
       4. JSON Response
       ===================================== */
    json_response([
        'success' => true,
        'data' => [
            'timezone' => 'Asia/Jakarta',
            'start' => $rangeStart->format('Y-m-d'),
            'end' => $rangeEnd->format('Y-m-d'),
            'days' => $days,
            'category' => $category,
            'generated_at' => $now->format(DATE_ATOM),
            'resources' => $resources,
            'events' => $events,
            'summary' => [
                'total_devices' => count($resources),
                'total_events' => count($events)
            ]
        ]
    ]);

} catch (Throwable $e) {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log('Admin Device Schedule: ' .$e->getMessage()
    );

    json_error('SERVER_ERROR', 'Gagal mengambil jadwal perangkat', 500);
}
