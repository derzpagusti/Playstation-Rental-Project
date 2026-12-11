<?php
/**
 * @file reports.php
 * @description Fungsi untuk Menghasilkan Laporan Bisnis dan Statistik
 *
 * File ini berisi fungsi get_business_report yang mengumpulkan data keuangan,
 * statistik penyewaan, dan popularitas perangkat dalam rentang waktu tertentu.
 *
 * Catatan: Kode asli dipertahankan 100%, hanya ditambahkan dokumentasi komentar inline.
 * @author NovaPS Team
 * @version 1.0.0
 */

declare(strict_types=1);

/**
 * Menghasilkan laporan bisnis komprehensif berdasarkan rentang tanggal
 *
 * @param PDO $pdo Koneksi database
 * @param DateTimeImmutable $start Tanggal mulai laporan
 * @param DateTimeImmutable $end Tanggal akhir laporan
 * @return array Data laporan terstruktur
 */
function get_business_report(
    PDO $pdo,
    DateTimeImmutable $start,
    DateTimeImmutable $end
): array {

    // 1. Menyiapkan parameter parameter untuk query SQL
    $params = [
        'start' => $start->format(DATE_ATOM),
        'end' => $end->format(DATE_ATOM),
    ];

    // 2. Inisialisasi variabel akumulasi (keuangan & statistik)
    $receipts = 0.0;
    $extensions = 0;
    $refunds = 0.0;

    // 3. Inisialisasi breakdown metode pembayaran
    $payments = [
        'QRIS' => 0.0,
        'Cash' => 0.0,
    ];

    // 4. Inisialisasi statistik penggunaan konsol
    $consoles = [
        'PS3' => 0,
        'PS4' => 0,
    ];

    /**
     * Penentuan Granularitas Grafik
     *
     * Rentang maksimal 31 hari: grafik harian.
     * Rentang lebih panjang: grafik bulanan.
     */
    $daily = $start->diff($end)->days <= 31;

    $keyFormat = $daily ? 'Y-m-d' : 'Y-m';
    $labelFormat = $daily ? 'd M' : 'M Y';

    // 5. Inisialisasi sumbu waktu (labels) dan data series untuk grafik
    $cursor = $daily
        ? $start
        : $start->modify('first day of this month');

    $step = $daily ? '+1 day' : '+1 month';

    $revenue = [];
    $labels = [];
    $refundSeries = [];

    // Loop untuk membuat slot waktu kosong di data series
    while ($cursor < $end) {
        $revenue[$cursor->format($keyFormat)] = 0.0;
        $refundSeries[$cursor->format($keyFormat)] = 0.0;
        $labels[] = $cursor->format($labelFormat);

        $cursor = $cursor->modify($step);
    }

    /**
     * Shared receipt aggregation closure
     * Menambahkan nilai pendapatan ke total dan ke slot waktu grafik yang sesuai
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

        // Jika tanggal berada di luar rentang laporan yang diminta, abaikan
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

    // Mengambil data pendapatan dari pembayaran booking awal dan perpanjangan sewa (extensions)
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

    // Memproses hasil query pendapatan gabungan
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

    // Mengambil data denda keterlambatan (late fees) yang telah dibayar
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

        // Menghitung nominal denda berdasarkan selisih waktu kembali
        $amount = calculate_late_fee(
            $row['end_time'],
            $row['returned_at']
        );

        $paidDate = new DateTimeImmutable(
            $row['late_fee_paid_at']
        );

        // Menambahkan denda ke total pendapatan
        $addReceipt(
            $paidDate->setTimezone($timezone)->format('Y-m-d'),
            $row['late_fee_payment_method'],
            (float) $amount
        );
    }

    /* ========================================
    Manual Refund Cash Flow
    ======================================== */

    /**
     * Pengolahan Arus Kas Refund
     *
     * Receipt (QRIS): Uang diterima dari customer saat booking reject (under review)
     * Refund: Uang dikirim balik ke customer oleh admin
     */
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

            // Menambahkan uang refund yang baru diterima ke arus kas masuk
            $addReceipt(
                $row['event_date'],
                'QRIS',
                $amount
            );

        } else {

            // Menghitung pengeluaran refund ke arus kas keluar grafik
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

    // Menghitung jumlah total transaksi booking yang dibuat dalam periode ini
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

    // Menghitung statistik penggunaan konsol per kategori (PS3 / PS4)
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

    // 6. Menggabungkan semua data ke dalam array response terstruktur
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
