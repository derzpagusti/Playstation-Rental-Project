<?php
/**
 * @file schedule.php
 * @description Admin Device Schedule API Endpoint
 *
 * Endpoint untuk admin mengambil jadwal/perencanaan perangkat PlayStation
 * dalam format DayPilot Scheduler (resources + events).
 * Digunakan untuk tampilan kalender admin (device scheduler UI).
 *
 * FLOW:
 * 1. Validasi HTTP method = GET
 * 2. Admin authorization
 * 3. Parse & validasi parameter query: start date, days range, category filter
 * 4. Setup event display styles (color coding per status)
 * 5. Setup date formatting helpers (WIB timezone)
 * 6. Begin READ ONLY REPEATABLE READ transaction (consistent snapshot)
 * 7. Query 1: Device resources (devices dalam kategori filter)
 * 8. Query 2: Rental schedule (complex CTE dengan overlap logic)
 * 9. Convert rentals ke DayPilot events dengan status display logic
 * 10. Commit transaction
 * 11. Return JSON: resources + events + summary
 *
 * SECURITY FEATURES:
 * - require_login(['admin', 'owner']) via admin_device_authorize()
 * - Cross-check role dengan database
 * - GET only (read-only)
 * - REPEATABLE READ isolation: consistent snapshot tanpa lock writers
 * - Cache-Control: private, no-store (dari _common.php)
 *
 * REQUEST:
 * GET /api/admin/devices/schedule.php?start=2024-01-15&days=14&category=PS3
 * Parameters:
 * - start: optional, format YYYY-MM-DD, default hari ini (WIB)
 * - days: optional, integer 1-31, default 14
 * - category: optional, 'PS3'|'PS4'|'all', default 'all'
 *
 * SUCCESS RESPONSE (200):
 * {
 *   "success": true,
 *   "data": {
 *     "timezone": "Asia/Jakarta",
 *     "start": "2024-01-15",
 *     "end": "2024-01-28",
 *     "days": 14,
 *     "category": "PS3",
 *     "generated_at": "2024-01-15T10:30:00+07:00",
 *     "resources": [...],
 *     "events": [...],
 *     "summary": {"total_devices": 5, "total_events": 12}
 *   }
 * }
 *
 * RESOURCE STRUCTURE (DayPilot):
 * {
 *   "id": "1",
 *   "name": "PS3 - Unit 001",
 *   "tags": {
 *     "device_id": 1,
 *     "serial_number": "NVPS-PS3-001",
 *     "category": "PS3",
 *     "status": "Available",
 *     "price_per_day": 150000
 *   }
 * }
 *
 * EVENT STRUCTURE (DayPilot):
 * {
 *   "id": "rental-123",
 *   "resource": "1",
 *   "start": "2024-01-15T10:00:00",
 *   "end": "2024-01-16T10:00:00",
 *   "text": "Confirmed Reservation | BKG-001",
 *   "backColor": "#6366f1",
 *   "fontColor": "#ffffff",
 *   "borderColor": "#6366f1",
 *   "tags": {...}
 * }
 *
 * EVENT STATUS COLORS:
 * - PendingPayment: #64748b (slate) - payment pending
 * - AwaitingVerification: #eab308 (yellow) - proof uploaded, awaiting verify
 * - Confirmed: #6366f1 (indigo) - paid, confirmed
 * - DelayedDelivery: #c2410c (orange) - scheduled passed, not delivered
 * - Shipped: #0284c7 (blue) - on delivery
 * - Rented: #16a34a (green) - active rental
 * - Overdue: #dc2626 (red) - overdue
 * - Returned: #94a3b8 (gray) - completed
 * - Maintenance: #d97706 (amber) - device maintenance
 *
 * RENTAL QUERY LOGIC (v_rental CTE):
 * Filter rentals yang overlap dengan range [range_start, range_end):
 * 1. Returned: returned_at dalam range
 * 2. Overdue/Rented past end: start_time < range_end (open-ended)
 * 3. Shipped (delivery): shipped_at < range_end
 * 4. Delayed pre-order: scheduled_at < now AND start_time < range_end
 * 5. Normal overlap: start_time < range_end AND end_time > range_start
 *
 * CONCURRENCY:
 * - REPEATABLE READ READ ONLY: snapshot konsisten, tidak block writer
 * - Tidak pakai FOR UPDATE karena read-only
 * - Consistent dengan isolation level untuk reporting
 *
 * @author NovaPS Team
 * @version 1.0.0
 */

declare(strict_types=1);

/**
 * LOAD COMMON HELPERS
 * ===================
 * Memuat:
 * - bootstrap.php (database, helpers)
 * - _common.php functions: admin_device_authorize, admin_device_category, dll
 */
require_once __DIR__ . '/_common.php';

/**
 * VALIDASI HTTP METHOD
 * ====================
 * Hanya GET allowed untuk read operation.
 */
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    json_error('METHOD_NOT_ALLOWED', 'Gunakan method GET', 405);
}

/**
 * AUTENTIKASI & AUTHORIZATION
 * ===========================
 * admin_device_authorize() melakukan:
 * 1. require_login(['admin', 'owner']) - validasi session & role
 * 2. Cross-check role dengan database (prevent session tampering)
 * 3. Return $auth array
 */
admin_device_authorize($pdo);


/* =========================================
   VALIDATE SCHEDULE RANGE
   ========================================= */

/**
 * TIMEZONE KONFIGURASI
 * ====================
 * Asia/Jakarta (WIB) - semua datetime handling pakai timezone ini.
 */
$timezone = new DateTimeZone('Asia/Jakarta');

/**
 * CURRENT TIME (WIB)
 * ==================
 * now() dalam timezone Asia/Jakarta untuk perbandingan waktu.
 */
$now = new DateTimeImmutable('now', $timezone);

/**
 * PARSE START DATE
 * ================
 * Query param 'start': format YYYY-MM-DD, default hari ini.
 * Validasi: is_string + DateTimeImmutable::createFromFormat + round-trip check.
 */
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

/**
 * VALIDASI FORMAT TANGGAL
 * =======================
 * 1. Parsing berhasil ($rangeStart !== false)
 * 2. Round-trip format check (prevent overflow/invalid dates seperti 2024-02-30)
 */
if ($rangeStart === false || $rangeStart->format('Y-m-d') !== $rawStart) {
    json_error('VALIDATION_ERROR', 'Gunakan format tanggal YYYY-MM-DD', 422);
}

/**
 * PARSE DAYS RANGE
 * ================
 * Query param 'days': integer 1-31, default 14 hari.
 * filter_var dengan FILTER_VALIDATE_INT + min/max range.
 */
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

/**
 * CALCULATE RANGE END
 * ===================
 * rangeEnd = rangeStart + days (exclusive upper bound untuk overlap logic).
 */
$rangeEnd = $rangeStart->modify("+{$days} days");

/**
 * PARSE CATEGORY FILTER
 * =====================
 * Query param 'category': 'PS3'|'PS4'|'all', default 'all'.
 * Jika bukan 'all', validasi via admin_device_category().
 */
$category = $_GET['category'] ?? 'all';

if ($category !== 'all') {
    $category = admin_device_category($category);
}


/* =========================================
   EVENT DISPLAY CONFIGURATION
   ========================================= */

/**
 * EVENT STYLES (DAYPILOT COLOR CODING)
 * ====================================
 * Mapping status display -> visual style untuk DayPilot Scheduler.
 * Setiap status punya: label (text), color (background), font (text color).
 *
 * STATUS MAPPING LOGIC (di bagian Convert Rentals to Events):
 * - PendingPayment: payment_status='Pending'
 * - AwaitingVerification: payment_status='AwaitingVerification'
 * - Confirmed: payment_status='Paid' + fulfillment_status='Confirmed' + scheduled_at >= now
 * - DelayedDelivery: Booked + Confirmed + Paid + scheduled_at < now (lewat jadwal)
 * - Shipped: Booked + Shipped + Paid (sedang diantar)
 * - Rented: rental_status='Rented' + end_time >= now
 * - Overdue: rental_status='Overdue' ATAU (Rented + end_time < now)
 * - Returned: rental_status='Returned'
 * - Maintenance: device.status='Maintenance'
 */
$eventStyles = [
    'PendingPayment' => [
        'label' => 'Pending Payment',
        'color' => '#64748b',  // slate
        'font' => '#ffffff'
    ],

    'AwaitingVerification' => [
        'label' => 'Awaiting Verification',
        'color' => '#eab308',  // yellow
        'font' => '#422006'
    ],

    'Confirmed' => [
        'label' => 'Confirmed Reservation',
        'color' => '#6366f1',  // indigo
        'font' => '#ffffff'
    ],

    'DelayedDelivery' => [
        'label' => 'Delayed Delivery',
        'color' => '#c2410c',  // orange
        'font' => '#ffffff'
    ],

    'Shipped' => [
        'label' => 'On Delivery',
        'color' => '#0284c7',  // blue
        'font' => '#ffffff'
    ],

    'Rented' => [
        'label' => 'Rented',
        'color' => '#16a34a',  // green
        'font' => '#ffffff'
    ],

    'Overdue' => [
        'label' => 'Overdue',
        'color' => '#dc2626',  // red
        'font' => '#ffffff'
    ],

    'Returned' => [
        'label' => 'Returned',
        'color' => '#94a3b8',  // gray
        'font' => '#0f172a'
    ],

    'Maintenance' => [
        'label' => 'Maintenance',
        'color' => '#d97706',  // amber
        'font' => '#ffffff'
    ]
];


/* =========================================
   DATE FORMATTING HELPERS
   ========================================= */

/**
 * FORMAT SCHEDULE DATE (OUTPUT)
 * =============================
 * DayPilot menerima local WIB wall-clock values (tanpa offset).
 * Format: Y-m-d\TH:i:s (contoh: 2024-01-15T10:00:00)
 *
 * @param DateTimeImmutable $date
 * @return string
 */
$formatScheduleDate = static function (
    DateTimeImmutable $date
) use ($timezone): string {
    return $date->setTimezone($timezone)->format('Y-m-d\TH:i:s');
};

/**
 * PARSE SCHEDULE DATE (INPUT)
 * ===========================
 * Parse berbagai format input ke DateTimeImmutable dalam WIB.
 * Handle null gracefully.
 *
 * @param mixed $value
 * @return DateTimeImmutable|null
 */
$parseScheduleDate = static function (
    mixed $value
) use ($timezone): ?DateTimeImmutable {

    if ($value === null) {
        return null;
    }

    return (new DateTimeImmutable((string) $value))->setTimezone($timezone);
};


/* =========================================
   LOAD SCHEDULE (MAIN LOGIC)
   ========================================= */

try {

    /**
     * BEGIN READ-ONLY TRANSACTION
     * ===========================
     * REPEATABLE READ READ ONLY:
     * - Snapshot konsisten untuk resources + events
     * - Tidak mengubah data (read-only)
     * - Tidak block writer (no locks)
     * - Consistent snapshot untuk reporting/scheduling
     */
    $pdo->beginTransaction();

    $pdo->exec(
        "SET TRANSACTION ISOLATION LEVEL
         REPEATABLE READ, READ ONLY"
    );

    /**
     * BUILD CATEGORY FILTER UNTUK DEVICE QUERY
     * ========================================
     */
    $categoryFilter = '';

    $deviceParams = [];

    if ($category !== 'all') {
        $categoryFilter = 'WHERE d.category = :category';
        $deviceParams['category'] = $category;
    }


    /* =====================================
       1. LOAD DEVICE RESOURCES
       ===================================== */

    /**
     * QUERY DEVICE RESOURCES
     * ======================
     * Select device info untuk DayPilot resources.
     * ORDER BY category, serial_number, device_id untuk konsistensi tampilan.
     */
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

    /**
     * BUILD RESOURCES ARRAY
     * =====================
     * Loop devices -> build DayPilot resource objects.
     * Tags berisi metadata untuk frontend (serial, category, status, price).
     */
    foreach ($devices as $device) {
        $deviceId = (int) $device['device_id'];
        $resources[] = [
            // DayPilot resource identifier (string).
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
           MAINTENANCE EVENT
           ================================= */
        /**
         * Jika device status = Maintenance DAN rangeEnd > now,
         * buat maintenance event yang span dari max(rangeStart, now) sampai rangeEnd.
         *
         * Maintenance open-ended (tidak ada estimated completion di DB).
         * open_ended = true di tags.
         */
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
       2. LOAD RENTAL SCHEDULE
       ===================================== */

    /**
     * BUILD CATEGORY FILTER UNTUK RENTAL QUERY
     * ========================================
     */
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

    /**
     * COMPLEX RENTAL SCHEDULE QUERY (CTE)
     * ===================================
     * Menggunakan CTE schedule_range untuk parameter time range.
     * Join: v_rental (view) + booking + payment + device + users.
     *
     * FILTER CONDITIONS:
     * - booking.fulfillment_status <> 'Cancelled' (exclude cancelled)
     * - rental_status IN ('Booked','Rented','Overdue','Returned')
     * - payment_status IN ('Pending','AwaitingVerification','Paid')
     * - Payment tidak expired: (paid/awaiting) OR (pending + expires_at > now OR NULL)
     * - Category filter (optional)
     *
     * OVERLAP LOGIC (WHERE clause dengan OR conditions):
     * 1. Returned: returned_at dalam range [range_start, range_end)
     * 2. Overdue/Rented past end: start_time < range_end (open-ended, no upper bound)
     * 3. Shipped (delivery): shipped_at < range_end
     * 4. Delayed pre-order: Booked + Confirmed + Paid + scheduled_at < now + start_time < range_end
     * 5. Normal overlap: start_time < range_end AND end_time > range_start
     *
     * ORDER BY: device_id, start_time, rental_id (konsisten untuk DayPilot)
     */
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
       3. CONVERT RENTALS TO EVENTS
       ===================================== */

    /**
     * LOOP RENTALS -> BUILD DAYPILOT EVENTS
     * =====================================
     * Setiap rental di-convert ke 1 event dengan display status logic.
     */
    foreach ($rentals as $rental) {
        /**
         * PARSE DATETIME FIELDS
         * =====================
         * Gunakan $parseScheduleDate helper untuk konsistensi WIB.
         */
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

        /**
         * SKIP JIKA TANGGAL INVALID
         * =========================
         */
        if ($rentalStart === null || $expectedEnd === null) {
            continue;
        }

        $rentalStatus = $rental['rental_status'];

        $fulfillmentStatus = $rental['fulfillment_status'];

        $paymentStatus = $rental['payment_status'];

        /**
         * DEFAULT EVENT STATUS
         * ====================
         */
        $eventStatus = 'PendingPayment';

        $eventStart = $rentalStart;

        $eventEnd = $expectedEnd;

        $openEnded = false;


        /* =================================
           DETERMINE DISPLAY STATUS
           ================================= */
        /**
         * LOGIKA TENTUKAN EVENT STATUS (DISPLAY):
         * Prioritas: Returned > Overdue > Rented > Shipped > DelayedDelivery > Confirmed > AwaitingVerification > PendingPayment
         */

        if ($rentalStatus === 'Returned') {

            $eventStatus = 'Returned';

            if ($returnedAt !== null) {
                $eventEnd = $returnedAt;
            }

        } elseif ($rentalStatus === 'Overdue' || ($rentalStatus === 'Rented' && $expectedEnd < $now)) {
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

            // Keep unresolved reservations visible
            $eventEnd = $rangeEnd;

            $openEnded = true;

        } elseif ($paymentStatus === 'Paid') {
            $eventStatus = 'Confirmed';

        } elseif ($paymentStatus === 'AwaitingVerification') {
            $eventStatus = 'AwaitingVerification';
        }

        /* =================================
           VALIDATE VISIBLE INTERVAL
           ================================= */
        /**
         * SKIP EVENT YANG TIDAK OVERLAP DENGAN RANGE:
         * - eventEnd <= eventStart (invalid duration)
         * - eventStart >= rangeEnd (sepenuhnya di masa depan setelah range)
         * - eventEnd <= rangeStart (sepenuhnya di masa lalu sebelum range)
         */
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
           BUILD DAYPILOT EVENT
           ================================= */
        /**
         * EVENT OBJECT UNTUK DAYPILOT SCHEDULER
         * =====================================
         * id: 'rental-{rental_id}' (unique)
         * resource: device_id (string) - match resource.id
         * start/end: visible clipped range (format WIB)
         * text: "Status Label | Booking Code"
         * backColor/fontColor/borderColor: dari $eventStyles
         * tags: metadata lengkap untuk frontend (detail modal, dll)
         */
        $events[] = [
            'id' => 'rental-' . $rental['rental_id'],
            'resource' => (string) $rental['device_id'],
            'start' => $formatScheduleDate($visibleStart),
            'end' => $formatScheduleDate($visibleEnd),
            'text' => $style['label'] . ' | ' . $bookingCode,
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

    /**
     * COMMIT TRANSACTION
     * ==================
     * Read-only transaction commit (no-op tapi best practice).
     */
    $pdo->commit();

    /* =====================================
       4. JSON RESPONSE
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

    error_log('Admin Device Schedule: ' . $e->getMessage()
    );

    json_error('SERVER_ERROR', 'Gagal mengambil jadwal perangkat', 500);
}