<?php
declare(strict_types=1);

/**
 * Fungsi utama untuk menghasilkan laporan bisnis dan keuangan
 *
 * Mengumpulkan data pendapatan, pembayaran, pengembalian dana, dan penggunaan perangkat
 * dalam rentang waktu tertentu. Menggunakan format data untuk grafik berdasarkan rentang waktu.
 *
 * @param PDO $pdo Instance koneksi database PostgreSQL
 * @param DateTimeImmutable $start Tanggal awal periode laporan
 * @param DateTimeImmutable $end Tanggal akhir periode laporan
 * @return array Data laporan terstruktur (pendapatan, pembayaran, pengembalian, perangkat)
 */
function get_business_report(PDO $pdo, DateTimeImmutable $start, DateTimeImmutable $end): array
{
    // 1. Menyiapkan parameter tanggal untuk query (format ISO 8601)
    $params = [
        'start' => $start->format(DATE_ATOM),
        'end' => $end->format(DATE_ATOM),
    ];

    // 2. Inisialisasi variabel agregasi
    $receipts = 0.0;        // Total pendapatan dari pembayaran
    $extensions = 0;        // Jumlah perpanjangan sewa
    $refunds = 0.0;         // Total pengembalian dana
    $payments = [
        'QRIS' => 0.0,
        'Cash' => 0.0,
    ]; // Pendapatan per metode pembayaran
    $consoles = [
        'PS3' => 0,
        'PS4' => 0,
    ]; // Jumlah penyewaan per kategori perangkat

    // 3. Menentukan format data untuk grafik berdasarkan rentang waktu
    /*
     * Rentang maksimal 31 hari: grafik harian.
     * Rentang lebih panjang: grafik bulanan.
     */
    $daily = $start->diff($end)->days <= 31;
    $keyFormat = $daily ? 'Y-m-d' : 'Y-m'; // Format kunci data (tanggal)
    $labelFormat = $daily ? 'd M' : 'M Y'; // Format label untuk tampilan

    // 4. Menyiapkan cursor tanggal untuk iterasi data
    $cursor = $daily
        ? $start
        : $start->modify('first day of this month');
    $step = $daily ? '+1 day' : '+1 month';

    // 5. Inisialisasi struktur data untuk grafik
    $revenue = [];          // Pendapatan per periode
    $labels = [];           // Label untuk sumbu x grafik
    $refundSeries = [];     // Data pengembalian dana per periode

    // 6. Fungsi pembantu untuk menambahkan penerimaan ke struktur data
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
        // Mengubah tanggal ke format kunci yang konsisten
        $key = (new DateTimeImmutable(
            $date,
            new DateTimeZone('Asia/Jakarta')
        ))->format($keyFormat);
        // Pastikan kunci ada dalam struktur data
        if (!isset($revenue[$key])) {
            return;
        }
        // Akumulasi nilai ke variabel dan struktur data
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
            WHERE created_at BETWEEN (SELECT start_at FROM bounds) AND (SELECT end_at FROM bounds)
            AND status = 'Approved'
            GROUP BY rental_id
        ),
        booking_receipts AS (
            SELECT
                b.booking_code,
                p.payment_method,
                p.amount,
                p.payment_at,
                CASE
                    WHEN ae.rental_id IS NOT NULL THEN 'Extension'
                    ELSE 'Booking'
                END AS receipt_type
            FROM booking b
            JOIN payment p ON p.booking_id = b.booking_id
            LEFT JOIN approved_extensions ae ON ae.rental_id = b.rental_id
            CROSS JOIN bounds
            WHERE b.created_at BETWEEN bounds.start_at AND bounds.end_at
            AND b.fulfillment_status <> 'Cancelled'
            AND p.payment_status = 'Paid'
            AND p.payment_at BETWEEN bounds.start_at AND bounds.end_at
        )
        SELECT
            receipt_type,
            payment_method,
            SUM(amount) AS total_amount
        FROM booking_receipts
        GROUP BY receipt_type, payment_method
    ");
    $stmt->execute($params);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $addReceipt(
            $row['payment_at'],
            $row['payment_method'],
            (float) $row['total_amount']
        );
    }

    /* ========================================
       Query 2: Rental and Console Usage
       ======================================== */
    $rentalStmt = $pdo->prepare(
        "SELECT
            r.rental_id,
            d.category AS console_type,
            r.start_time,
            r.end_time
        FROM v_rental r
        JOIN device d ON d.device_id = r.device_id
        CROSS JOIN bounds
        WHERE r.start_time >= bounds.start_at
            AND r.end_time <= bounds.end_at
            AND r.rental_status IN ('Rented', 'Overdue', 'Completed')
    ");
    $rentalStmt->execute($params);
    foreach ($rentalStmt->fetchAll(PDO::FETCH_ASSOC) as $rental) {
        $console = $rental['console_type'] === 'PS3' ? 'PS3' : 'PS4';
        $consoles[$console]++;
    }

    // 7. Mengembalikan data laporan yang telah diproses
    return [
        'period' => [
            'start' => $start->format('Y-m-d'),
            'end' => $end->format('Y-m-d'),
            'daily' => $daily,
        ],
        'summary' => [
            'total_receipts' => $receipts,
            'total_extensions' => $extensions,
            'total_refunds' => $refunds,
        ],
        'payments' => $payments,
        'consoles' => $consoles,
        'revenue' => $revenue,
        'labels' => $labels,
        'refund_series' => $refundSeries,
    ];
}

/**
 * Menghasilkan data untuk grafik pendapatan dan pengembalian dana
 *
 * Mengambil data dari tabel payment dan rental_extension untuk ditampilkan pada chart.
 *
 * @param PDO $pdo Instance koneksi database
 * @param DateTimeImmutable $start Tanggal awal periode
 * @param DateTimeImmutable $end Tanggal akhir periode
 * @return array Data untuk grafik (labels, revenue, refunds)
 */
function get_chart_data(PDO $pdo, DateTimeImmutable $start, DateTimeImmutable $end): array
{
    // 1. Menyiapkan parameter tanggal
    $params = [
        'start' => $start->format(DATE_ATOM),
        'end' => $end->format(DATE_ATOM),
    ];

    // 2. Query pendapatan per periode
    $revenueStmt = $pdo->prepare(
        "SELECT
            DATE(p.payment_at) AS payment_date,
            SUM(p.amount) AS total_amount
        FROM payment p
        JOIN booking b ON b.booking_id = p.booking_id
        WHERE p.payment_at BETWEEN :start AND :end
            AND p.payment_status = 'Paid'
            AND b.fulfillment_status <> 'Cancelled'
        GROUP BY DATE(p.payment_at)
        ORDER BY payment_date ASC"
    );
    $revenueStmt->execute($params);
    $revenueData = $revenueStmt->fetchAll(PDO::FETCH_KEYED);

    // 3. Query pengembalian dana per periode
    $refundStmt = $pdo->prepare(
        "SELECT
            DATE(r.refunded_at) AS refund_date,
            SUM(r.refund_amount) AS total_refund
        FROM refund r
        JOIN payment p ON p.payment_id = r.payment_id
        WHERE r.refunded_at BETWEEN :start AND :end
            AND r.status = 'Processed'
        GROUP BY DATE(r.refunded_at)
        ORDER BY refund_date ASC"
    );
    $refundStmt->execute($params);
    $refundData = $refundStmt->fetchAll(PDO::FETCH_KEYED);

    // 4. Menyiapkan struktur data untuk grafik
    $daily = $start->diff($end)->days <= 31;
    $cursor = $daily
        ? $start
        : $start->modify('first day of this month');
    $step = $daily ? '+1 day' : '+1 month';
    $labels = [];
    $revenueSeries = [];
    $refundSeries = [];

    while ($cursor <= $end) {
        $key = $cursor->format('Y-m-d');
        $labels[] = $cursor->format($daily ? 'd M' : 'M Y');
        $revenueSeries[] = (float) ($revenueData[$key]['total_amount'] ?? 0);
        $refundSeries[] = (float) ($refundData[$key]['total_refund'] ?? 0);
        $cursor = $cursor->modify($step);
    }

    return [
        'labels' => $labels,
        'revenue' => $revenueSeries,
        'refunds' => $refundSeries,
    ];
}