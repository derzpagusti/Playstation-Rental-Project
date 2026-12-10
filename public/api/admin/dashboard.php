<?php
declare(strict_types=1);

require_once __DIR__ . '/../../../app/includes/bootstrap.php';
require_once __DIR__ . '/../../../app/functions/reports.php';

header('Cache-Control: private, no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    json_error(
        'METHOD_NOT_ALLOWED',
        'Gunakan method GET',
        405
    );
}

require_login(['admin', 'owner']);

try {

    expire_unpaid_bookings($pdo);
    mark_overdue($pdo);


    /* ========================================
       Rental Status Summary
       ======================================== */

    $counts = [
        'Booked' => 0,
        'Rented' => 0,
        'Overdue' => 0,
        'Returned' => 0,
        'Cancelled' => 0,
    ];

    $statusQuery = $pdo->query(
        "SELECT
            rental_status,
            COUNT(*) AS total
         FROM rental
         GROUP BY rental_status"
    );

    foreach ($statusQuery->fetchAll(PDO::FETCH_ASSOC) as $row) {

        $status = $row['rental_status'];

        if (array_key_exists($status, $counts)) {
            $counts[$status] = (int) $row['total'];
        }
    }


    /* ========================================
       Order Management Summary
       ======================================== */

    $orderQuery = $pdo->query(
        "WITH rental_summary AS (
            SELECT
                booking_id,
                COUNT(*) AS items_count,
                BOOL_AND(
                    rental_status = 'Booked'
                ) AS all_booked

            FROM rental

            GROUP BY booking_id
        )

        SELECT
            COUNT(*) FILTER (
                WHERE b.fulfillment_status = 'Pending'
                  AND p.payment_method = 'QRIS'
                  AND p.payment_status = 'Pending'
                  AND p.payment_expires_at > statement_timestamp()
            ) AS awaiting_payment,

            COUNT(*) FILTER (
                WHERE b.fulfillment_status = 'Pending'
                  AND p.payment_verified_at IS NULL
                  AND (
                      (
                          p.payment_method = 'QRIS'
                          AND p.payment_status = 'AwaitingVerification'
                      )
                      OR (
                          p.payment_method = 'Cash'
                          AND p.payment_status = 'Pending'
                      )
                  )
            ) AS need_verification,

            COUNT(*) FILTER (
                WHERE b.fulfillment_status = 'Confirmed'
                  AND p.payment_status = 'Paid'
                  AND rs.all_booked IS TRUE
                  AND (
                      b.scheduled_at IS NULL
                      OR b.scheduled_at <=
                          statement_timestamp() + INTERVAL '1 hour'
                  )
            ) AS ready_to_ship,

            COUNT(*) FILTER (
                WHERE b.fulfillment_status = 'Shipped'
                  AND p.payment_status = 'Paid'
            ) AS on_delivery,

            COUNT(*) FILTER (
                WHERE b.fulfillment_status = 'Confirmed'
                  AND p.payment_status = 'Paid'
                  AND rs.all_booked IS TRUE
                  AND b.scheduled_at >
                      statement_timestamp() + INTERVAL '1 hour'
            ) AS scheduled_orders,

            COUNT(*) FILTER (
                WHERE b.fulfillment_status = 'Complete'
            ) AS completed,

            COUNT(*) FILTER (
                WHERE b.fulfillment_status = 'Cancelled'
                  AND p.payment_status <> 'Rejected'
            ) AS cancelled,

            COUNT(*) FILTER (
                WHERE p.payment_status = 'Rejected'
            ) AS rejected,

            COUNT(*) FILTER (
                WHERE b.fulfillment_status = 'Pending'
            ) AS pending,

            COUNT(*) FILTER (
                WHERE b.fulfillment_status IN (
                    'Confirmed',
                    'Shipped'
                )
                  AND p.payment_status = 'Paid'
                  AND b.scheduled_at IS NOT NULL
                  AND b.scheduled_at < statement_timestamp()
            ) AS delayed_delivery

        FROM booking b

        JOIN payment p
            ON p.booking_id = b.booking_id

        LEFT JOIN rental_summary rs
            ON rs.booking_id = b.booking_id"
    );

    $orderRow = $orderQuery->fetch(PDO::FETCH_ASSOC);

    $orderCounts = [
        'awaiting_payment' =>
            (int) $orderRow['awaiting_payment'],

        'need_verification' =>
            (int) $orderRow['need_verification'],

        'ready_to_ship' =>
            (int) $orderRow['ready_to_ship'],

        'on_delivery' =>
            (int) $orderRow['on_delivery'],

        'scheduled_orders' =>
            (int) $orderRow['scheduled_orders'],

        'completed' =>
            (int) $orderRow['completed'],

        'cancelled' =>
            (int) $orderRow['cancelled'],

        'rejected' =>
            (int) $orderRow['rejected'],

        'delayed_delivery' =>
            (int) $orderRow['delayed_delivery'],
    ];


    /* ========================================
       Identity Verification Summary
       ======================================== */

    $identityQuery = $pdo->query(
        "SELECT COUNT(*)
         FROM users
         WHERE role = 'customer'
           AND identity_status = 'Pending'"
    );

    $unverifiedIdentityDocs =
        (int) $identityQuery->fetchColumn();


    /* ========================================
       Refund Management Summary
       ======================================== */

    $refundQuery = $pdo->query(
        "SELECT

            COUNT(*) FILTER (
                WHERE p.refund_status = 'UnderReview'
            ) AS under_review,

            COUNT(*) FILTER (
                WHERE p.refund_status = 'Pending'
            ) AS pending_transfer,

            COALESCE(
                SUM(p.refund_amount) FILTER (
                    WHERE p.refund_status = 'Pending'
                ),
                0
            ) AS pending_amount

         FROM payment p

         JOIN booking b
            ON b.booking_id = p.booking_id

         WHERE b.fulfillment_status = 'Cancelled'
           AND p.payment_method = 'QRIS'
           AND p.payment_status IN (
               'Rejected',
               'Expired',
               'Cancelled'
           )"
    );

    $refundRow = $refundQuery->fetch(PDO::FETCH_ASSOC);

    $refundSummary = [

        'under_review' =>
            (int) $refundRow['under_review'],

        'pending_transfer' =>
            (int) $refundRow['pending_transfer'],

        'pending_amount' =>
            (float) $refundRow['pending_amount'],

        'total_action_required' =>
            (int) $refundRow['under_review'] +
            (int) $refundRow['pending_transfer'],
    ];


    /* ========================================
       Rental Operations Summary
       ======================================== */

    $operations = [

        'active_rentals' =>
            $counts['Rented'],

        'overdue_rentals' =>
            $counts['Overdue'],

        'pending_identity_verifications' =>
            $unverifiedIdentityDocs,

        'refunds_to_process' =>
            $refundSummary['total_action_required'],
    ];


    /* ========================================
       Monthly Financial Overview
       ======================================== */

    $timezone = new DateTimeZone('Asia/Jakarta');

    $today = new DateTimeImmutable(
        'today',
        $timezone
    );

    $monthStart = $today->modify(
        'first day of this month'
    );

    // Exclusive end date.
    $periodEnd = $today->modify('+1 day');

    $report = get_business_report(
        $pdo,
        $monthStart,
        $periodEnd
    );

    $financialSummary = $report['summary'];

    $dailyRevenue = $report['revenue'];

    $financial = [

        'period' => [
            'label' =>
                $monthStart->format('F Y'),

            'start_date' =>
                $monthStart->format('Y-m-d'),

            'end_date' =>
                $today->format('Y-m-d'),
        ],

        'gross_receipts' =>
            (float) $financialSummary['receipts'],

        'total_refunds' =>
            (float) $financialSummary['refunds'],

        'net_receipts' =>
            (float) $financialSummary['net_receipts'],

        'units_rented' =>
            (int) $financialSummary['units_rented'],

        'bookings' =>
            (int) $financialSummary['bookings'],

        'extensions' =>
            (int) $financialSummary['extensions'],

        'chart' => [
            'labels' =>
                $dailyRevenue['labels'],

            'gross_receipts' =>
                $dailyRevenue['values'],

            'refunds' =>
                $dailyRevenue['refunds'],

            'net_receipts' =>
                $dailyRevenue['net_values'],
        ],
    ];


    /* ========================================
       Overdue Rental Details
       ======================================== */

    $overdueQuery = $pdo->query(
        "SELECT
            r.rental_id,
            b.booking_code,
            u.full_name,
            u.phone,
            d.device_name,

            to_char(
                r.end_time,
                'YYYY-MM-DD\"T\"HH24:MI:SSTZH:TZM'
            ) AS end_time,

            GREATEST(
                0,
                EXTRACT(
                    EPOCH FROM (
                        statement_timestamp() - r.end_time
                    )
                ) / 3600
            ) AS hours_overdue

         FROM v_rental r

         JOIN booking b
            ON b.booking_id = r.booking_id

         JOIN users u
            ON u.user_id = b.customer_id

         JOIN device d
            ON d.device_id = r.device_id

         WHERE r.rental_status = 'Overdue'

         ORDER BY
            r.end_time ASC,
            r.rental_id ASC

         LIMIT 20"
    );

    $overdueRentals = [];

    foreach ($overdueQuery->fetchAll(PDO::FETCH_ASSOC) as $row) {

        $overdueRentals[] = [

            'rental_id' =>
                (int) $row['rental_id'],

            'booking_code' =>
                $row['booking_code'],

            'full_name' =>
                $row['full_name'],

            'phone' =>
                $row['phone'],

            'device_name' =>
                $row['device_name'],

            'end_time' =>
                $row['end_time'],

            'hours_overdue' =>
                round(
                    (float) $row['hours_overdue'],
                    2
                ),
        ];
    }


    /* ========================================
    Action Required Queue
    ======================================== */

    $actionQuery = $pdo->query(
        "WITH rental_summary AS (
            SELECT
                booking_id,
                COUNT(*) AS items_count,
                SUM(total_cost) AS rental_subtotal,
                BOOL_AND(
                    rental_status = 'Booked'
                ) AS all_booked

            FROM v_rental

            GROUP BY booking_id
        ),

        action_candidates AS (
            SELECT
                b.booking_id,
                b.booking_code,
                u.full_name,
                b.created_at,
                b.scheduled_at,
                b.fulfillment_status,
                p.payment_method,
                p.payment_status,
                p.refund_status,
                rs.items_count,

                rs.rental_subtotal
                    + b.shipping_cost AS total_cost,

                CASE

                    WHEN b.fulfillment_status = 'Cancelled'
                        AND p.payment_method = 'QRIS'
                        AND p.payment_status IN (
                            'Rejected',
                            'Expired',
                            'Cancelled'
                        )
                        AND p.refund_status = 'UnderReview'
                    THEN 'review_refund'

                    WHEN b.fulfillment_status = 'Cancelled'
                        AND p.payment_method = 'QRIS'
                        AND p.payment_status IN (
                            'Rejected',
                            'Expired',
                            'Cancelled'
                        )
                        AND p.refund_status = 'Pending'
                    THEN 'process_refund'

                    WHEN b.fulfillment_status = 'Pending'
                        AND p.payment_verified_at IS NULL
                        AND p.payment_method = 'QRIS'
                        AND p.payment_status = 'AwaitingVerification'
                    THEN 'verify_payment'

                    WHEN b.fulfillment_status = 'Pending'
                        AND p.payment_verified_at IS NULL
                        AND p.payment_method = 'Cash'
                        AND p.payment_status = 'Pending'
                    THEN 'confirm_cash'

                    WHEN b.fulfillment_status = 'Confirmed'
                        AND p.payment_status = 'Paid'
                        AND rs.all_booked IS TRUE
                        AND (
                            b.scheduled_at IS NULL
                            OR b.scheduled_at <=
                                statement_timestamp()
                                + INTERVAL '1 hour'
                        )
                    THEN 'ship_order'

                    WHEN b.fulfillment_status = 'Shipped'
                        AND p.payment_status = 'Paid'
                        AND rs.all_booked IS TRUE
                        AND (
                            b.scheduled_at IS NULL
                            OR b.scheduled_at <=
                                statement_timestamp()
                        )
                    THEN 'confirm_delivery'

                    ELSE NULL

                END AS action_type,

                (
                    b.fulfillment_status IN (
                        'Confirmed',
                        'Shipped'
                    )
                    AND p.payment_status = 'Paid'
                    AND b.scheduled_at IS NOT NULL
                    AND b.scheduled_at < statement_timestamp()
                ) AS is_delayed

            FROM booking b

            JOIN payment p
                ON p.booking_id = b.booking_id

            JOIN users u
                ON u.user_id = b.customer_id

            LEFT JOIN rental_summary rs
                ON rs.booking_id = b.booking_id
        )

        SELECT
            *,
            COUNT(*) OVER () AS queue_total

        FROM action_candidates

        WHERE action_type IS NOT NULL

        ORDER BY
            is_delayed DESC,

            CASE action_type
                WHEN 'confirm_delivery' THEN 1
                WHEN 'ship_order' THEN 2
                WHEN 'verify_payment' THEN 3
                WHEN 'confirm_cash' THEN 3
                WHEN 'process_refund' THEN 4
                WHEN 'review_refund' THEN 5
                ELSE 6
            END,

            COALESCE(scheduled_at, created_at) ASC,

            booking_id ASC

        LIMIT 50"
    );

    $actionQueue = [];

    $actionQueueTotal = 0;

    foreach (
        $actionQuery->fetchAll(PDO::FETCH_ASSOC)
        as $row
    ) {
        $actionQueueTotal = (int) $row['queue_total'];

        $actionQueue[] = [

            'booking_id' =>
                (int) $row['booking_id'],

            'booking_code' =>
                $row['booking_code'],

            'full_name' =>
                $row['full_name'],

            'created_at' =>
                (new DateTimeImmutable(
                    $row['created_at']
                ))->format(DATE_ATOM),

            'scheduled_at' =>
                $row['scheduled_at'] !== null
                    ? (new DateTimeImmutable(
                        $row['scheduled_at']
                    ))->format(DATE_ATOM)
                    : null,

            'items_count' =>
                (int) $row['items_count'],

            'total_cost' =>
                (float) $row['total_cost'],

            'payment_method' =>
                $row['payment_method'],

            'payment_status' =>
                $row['payment_status'],

            'fulfillment_status' =>
                $row['fulfillment_status'],

            'refund_status' =>
                $row['refund_status'],

            'action_type' =>
                $row['action_type'],

            'is_delayed' =>
                in_array(
                    $row['is_delayed'],
                    [true, 1, '1', 't', 'true'],
                    true
                ),
        ];
    }


    /* ========================================
       Legacy Dashboard Compatibility
       ======================================== */

    $fulfillmentCounts = [

        'Pending' =>
            (int) $orderRow['pending'],

        'Confirmed' =>
            $orderCounts['ready_to_ship'] +
            $orderCounts['scheduled_orders'],

        'Shipped' =>
            $orderCounts['on_delivery'],

        'Complete' =>
            $orderCounts['completed'],

        'Cancelled' =>
            $orderCounts['cancelled'],

        'Rejected' =>
            $orderCounts['rejected'],
    ];

    $todayReceipts = 0.0;

    $lastIndex = array_key_last(
        $dailyRevenue['values']
    );

    if ($lastIndex !== null) {
        $todayReceipts = (float)
            $dailyRevenue['values'][$lastIndex];
    }


    /* ========================================
       Dashboard Response
       ======================================== */

    json_response([

        'success' => true,

        'data' => [

            // New dashboard structure.

            'orders' =>
                $orderCounts,

            'operations' =>
                $operations,

            'financial' =>
                $financial,

            'refund_summary' =>
                $refundSummary,

            'action_queue' =>
                $actionQueue,

            'action_queue_total' =>
                $actionQueueTotal,

            'overdue_rentals' =>
                $overdueRentals,

            // Compatibility with existing JavaScript.

            'counts' =>
                $counts,

            'fulfillment_counts' =>
                $fulfillmentCounts,

            'revenue_today' =>
                $todayReceipts,

            'revenue_this_month' =>
                $financial['gross_receipts'],

            'pending_payment_verifications' =>
                $orderCounts['need_verification'],

            'unverified_identity_docs' =>
                $unverifiedIdentityDocs,
        ],
    ]);

} catch (Throwable $e) {

    error_log(
        'Admin Dashboard API Error: ' .
        $e->getMessage()
    );

    json_error(
        'SERVER_ERROR',
        'Ringkasan dashboard gagal diambil',
        500
    );
}
