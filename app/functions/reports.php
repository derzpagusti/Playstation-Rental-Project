<?php
declare(strict_types=1);

function get_business_report(
    PDO $pdo,
    DateTimeImmutable $start,
    DateTimeImmutable $end
): array {

    $params = [
        'start' => $start->format(DATE_ATOM),
        'end' => $end->format(DATE_ATOM),
    ];

    $receipts = 0.0;
    $extensions = 0;
    $refunds = 0.0;

    $payments = [
        'QRIS' => 0.0,
        'Cash' => 0.0,
    ];

    $consoles = [
        'PS3' => 0,
        'PS4' => 0,
    ];

    /*
     * Rentang maksimal 31 hari: grafik harian.
     * Rentang lebih panjang: grafik bulanan.
     */

    $daily = $start->diff($end)->days <= 31;

    $keyFormat = $daily ? 'Y-m-d' : 'Y-m';
    $labelFormat = $daily ? 'd M' : 'M Y';

    $cursor = $daily
        ? $start
        : $start->modify('first day of this month');

    $step = $daily ? '+1 day' : '+1 month';

    $revenue = [];
    $labels = [];
    $refundSeries = [];

    while ($cursor < $end) {
        $revenue[$cursor->format($keyFormat)] = 0.0;
        $refundSeries[$cursor->format($keyFormat)] = 0.0;
        $labels[] = $cursor->format($labelFormat);

        $cursor = $cursor->modify($step);
    }

    /*
     * Shared receipt aggregation.
     */

    $addReceipt = function (
        string $date,
        string $method,
        float $amount
    ) use (
        &$receipts,
        &$payments,
        &$revenue,
        $keyFormat
    ): void {

        $key = (new DateTimeImmutable(
            $date,
            new DateTimeZone('Asia/Jakarta')
        ))->format($keyFormat);

        if (!isset($revenue[$key])) {
            return;
        }

        $receipts += $amount;
        $revenue[$key] += $amount;

        if (isset($payments[$method])) {
            $payments[$method] += $amount;
        }
    };

    /* ========================================
       Query 1: Booking and Extension Receipts
       ======================================== */

    $stmt = $pdo->prepare(
        "WITH bounds AS (
            SELECT
                CAST(:start AS TIMESTAMPTZ) AS start_at,
                CAST(:end AS TIMESTAMPTZ) AS end_at
        ),
        approved_extensions AS (
            SELECT rental_id, SUM(extra_days) AS extra_days
            FROM rental_extension
            WHERE status = 'Approved'
            GROUP BY rental_id
        ),
        receipt_events AS (
            SELECT
                p.paid_at AS receipt_at,
                p.payment_method AS method,

                SUM(
                    (
                        r.duration_hours / 24
                        - COALESCE(e.extra_days, 0)
                    ) * r.price_per_day
                ) + b.shipping_cost AS amount,

                0 AS extension_count

            FROM payment p
            JOIN booking b
                ON b.booking_id = p.booking_id
            JOIN rental r
                ON r.booking_id = b.booking_id
            LEFT JOIN approved_extensions e
                ON e.rental_id = r.rental_id
            CROSS JOIN bounds x

            WHERE p.payment_status = 'Paid'
              AND p.paid_at >= x.start_at
              AND p.paid_at < x.end_at

            GROUP BY
                b.booking_id,
                b.shipping_cost,
                p.payment_id,
                p.paid_at,
                p.payment_method

            UNION ALL

            SELECT
                e.reviewed_at AS receipt_at,
                'QRIS' AS method,
                e.extra_days * r.price_per_day AS amount,
                1 AS extension_count

            FROM rental_extension e
            JOIN rental r
                ON r.rental_id = e.rental_id
            CROSS JOIN bounds x

            WHERE e.status = 'Approved'
              AND e.reviewed_at >= x.start_at
              AND e.reviewed_at < x.end_at
        )

        SELECT
            (receipt_at AT TIME ZONE 'Asia/Jakarta')::DATE
                AS receipt_date,
            method,
            SUM(amount) AS amount,
            SUM(extension_count) AS extension_count

        FROM receipt_events

        GROUP BY receipt_date, method
        ORDER BY receipt_date"
    );

    $stmt->execute($params);

    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $addReceipt(
            $row['receipt_date'],
            $row['method'],
            (float) $row['amount']
        );

        $extensions += (int) $row['extension_count'];
    }

    /* ========================================
       Query 2: Paid Late Fees
       ======================================== */

    $stmt = $pdo->prepare(
        "SELECT
            end_time,
            returned_at,
            late_fee_paid_at,
            late_fee_payment_method

         FROM v_rental

         WHERE returned_at IS NOT NULL
           AND late_fee_paid_at >= :start
           AND late_fee_paid_at < :end"
    );

    $stmt->execute($params);

    $timezone = new DateTimeZone('Asia/Jakarta');

    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {

        $amount = calculate_late_fee(
            $row['end_time'],
            $row['returned_at']
        );

        $paidDate = new DateTimeImmutable(
            $row['late_fee_paid_at']
        );

        $addReceipt(
            $paidDate->setTimezone($timezone)->format('Y-m-d'),
            $row['late_fee_payment_method'],
            (float) $amount
        );
    }

    /* ========================================
    Manual Refund Cash Flow
    ======================================== */

    $stmt = $pdo->prepare(
        "WITH bounds AS (
            SELECT
                CAST(:start AS TIMESTAMPTZ) AS start_at,
                CAST(:end AS TIMESTAMPTZ) AS end_at
        ),
        refund_events AS (
            SELECT
                p.refund_received_at AS event_at,
                p.refund_amount AS amount,
                'Receipt' AS event_type
            FROM payment p
            CROSS JOIN bounds x
            WHERE p.refund_status IN ('Pending', 'Refunded')
            AND p.refund_received_at >= x.start_at
            AND p.refund_received_at < x.end_at

            UNION ALL

            SELECT
                p.refunded_at AS event_at,
                p.refund_amount AS amount,
                'Refund' AS event_type
            FROM payment p
            CROSS JOIN bounds x
            WHERE p.refund_status = 'Refunded'
            AND p.refunded_at >= x.start_at
            AND p.refunded_at < x.end_at
        )

        SELECT
            (event_at AT TIME ZONE 'Asia/Jakarta')::DATE
                AS event_date,
            event_type,
            SUM(amount) AS amount
        FROM refund_events
        GROUP BY event_date, event_type
        ORDER BY event_date"
    );

    $stmt->execute($params);

    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {

        $amount = (float) $row['amount'];

        if ($row['event_type'] === 'Receipt') {

            $addReceipt(
                $row['event_date'],
                'QRIS',
                $amount
            );

        } else {

            $key = (
                new DateTimeImmutable(
                    $row['event_date'],
                    $timezone
                )
            )->format($keyFormat);

            if (isset($refundSeries[$key])) {
                $refunds += $amount;
                $refundSeries[$key] += $amount;
            }
        }
    }

    /* ========================================
       Query 3: Total Bookings
       ======================================== */

    $stmt = $pdo->prepare(
        "SELECT COUNT(*)
         FROM booking
         WHERE created_at >= :start
           AND created_at < :end"
    );

    $stmt->execute($params);

    $bookings = (int) $stmt->fetchColumn();

    /* ========================================
       Query 4: Console Popularity
       ======================================== */

    $stmt = $pdo->prepare(
        "SELECT
            d.category,
            COUNT(*) AS total

         FROM rental r
         JOIN device d
             ON d.device_id = r.device_id

         WHERE r.rented_at >= :start
           AND r.rented_at < :end

         GROUP BY d.category"
    );

    $stmt->execute($params);

    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        if (isset($consoles[$row['category']])) {
            $consoles[$row['category']] =
                (int) $row['total'];
        }
    }

    return [
        'summary' => [
            'receipts' => $receipts,
            'refunds' => $refunds,
            'net_receipts' => $receipts - $refunds,
            'bookings' => $bookings,
            'units_rented' => array_sum($consoles),
            'extensions' => $extensions,
        ],

        'revenue' => [
            'labels' => $labels,
            'values' => array_values($revenue),
            'refunds' => array_values($refundSeries),
            'net_values' => array_values(
                array_map(
                    static fn($receipt, $refund) =>
                        $receipt - $refund,
                    $revenue,
                    $refundSeries
                )
            ),
        ],

        'consoles' => [
            'labels' => array_keys($consoles),
            'values' => array_values($consoles),
        ],

        'payments' => [
            'labels' => array_keys($payments),
            'values' => array_values($payments),
        ],

        'granularity' => $daily ? 'daily' : 'monthly',
    ];
}
