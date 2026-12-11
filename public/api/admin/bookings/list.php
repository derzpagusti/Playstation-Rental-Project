<?php
/**
 * @file list.php
 * @description Admin Booking List API Endpoint
 *
 * Endpoint untuk mengambil daftar booking dengan filtering, search, dan pagination.
 * Menggabungkan data booking, customer, payment, dan rental items summary.
 * Digunakan oleh admin-order-list.js untuk tabel order management.
 *
 * FEATURES:
 * - Multi-filter: rental_status, payment_status, fulfillment_status, payment_verified
 * - Search: booking_code, customer name, phone (dengan escape LIKE wildcards)
 * - Exclude rejected: filter khusus untuk exclude payment_status = 'Rejected'
 * - Pagination: page (min 1), per_page (1-100, default 20)
 * - Auto-maintenance: expire_unpaid_bookings() + mark_overdue() sebelum query
 * - Items summary: JSON aggregated device info per booking
 * - Status counts: booked/rented/overdue/returned/cancelled per booking
 *
 * SECURITY:
 * - require_login(['admin', 'owner'])
 * - Input validation: whitelist enum values, string type checks, length limits
 * - Prepared statements untuk SQL injection prevention
 * - Cache-Control: private, no-store
 *
 * REQUEST:
 * GET /api/admin/bookings/list.php?status=Booked&payment_status=Paid&page=1&per_page=20
 * Query params (all optional):
 * - status: rental status filter (Booked|Rented|Overdue|Returned|Cancelled)
 * - payment_status: payment status filter (Pending|AwaitingVerification|Paid|Expired|Rejected|Cancelled)
 * - exclude_rejected: 'true' untuk exclude payment_status='Rejected'
 * - fulfillment_status: fulfillment filter (Pending|Confirmed|Shipped|Complete|Cancelled)
 * - payment_verified: 'true'|'false' untuk filter verified status
 * - search: string max 50 chars (booking_code, full_name, phone)
 * - page: int >= 1 (default 1)
 * - per_page: int 1-100 (default 20)
 *
 * SUCCESS RESPONSE (200):
 * {
 *   "success": true,
 *   "data": [
 *     {
 *       "booking_id": int,
 *       "booking_code": "string",
 *       "full_name": "string",
 *       "phone": "string",
 *       "fulfillment_status": "string",
 *       "created_at": "ISO8601",
 *       "scheduled_at": "ISO8601|null",
 *       "shipped_at": "ISO8601|null",
 *       "completed_at": "ISO8601|null",
 *       "payment_method": "string",
 *       "payment_status": "string",
 *       "refund_status": "string|null",
 *       "payment_expires_at": "ISO8601|null",
 *       "seconds_left": int|null,
 *       "payment_proof_uploaded": bool,
 *       "payment_verified": bool,
 *       "items_count": int,
 *       "items_summary": [
 *         {"device_id": int, "device_name": "string", "category": "string", "duration_days": float, "rental_status": "string"}
 *       ],
 *       "rental_subtotal": float,
 *       "shipping_cost": int,
 *       "total_cost": float,
 *       "status_count": {"Booked": int, "Rented": int, "Overdue": int, "Returned": int, "Cancelled": int}
 *     }
 *   ],
 *   "meta": {"page": int, "per_page": int, "total": int}
 * }
 *
 * ERROR RESPONSES:
 * - 405: METHOD_NOT_ALLOWED
 * - 422: VALIDATION_ERROR (invalid enum, type, length)
 * - 401/403: UNAUTHENTICATED/FORBIDDEN
 * - 500: SERVER_ERROR
 *
 * @author NovaPS Team
 * @version 1.0.0
 */

declare(strict_types=1);

require_once __DIR__ . '/../../../../app/includes/bootstrap.php';

// Prevent caching of sensitive order list data
header('Cache-Control: private, no-store');

/**
 * VALIDASI HTTP METHOD
 * ====================
 * Hanya GET allowed untuk read endpoint.
 */
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    json_error('METHOD_NOT_ALLOWED', 'Gunakan metode GET', 405);
}

/**
 * AUTENTIKASI & AUTHORIZATION
 * ===========================
 * require_login(['admin', 'owner']) validasi session & role.
 */
require_login(['admin', 'owner']);

/**
 * BUILD WHERE CLAUSES DYNAMICALLY
 * ===============================
 * Setiap filter menambah kondisi ke array $where dan parameter ke $params.
 * Digabungkan dengan AND di akhir untuk query count dan list.
 */
$where = [];
$params = [];

/**
 * FILTER: RENTAL STATUS
 * =====================
 * Filter booking berdasarkan rental status salah satu item-nya.
 * Menggunakan EXISTS subquery untuk efisiensi (stop at first match).
 * Allowed values: Booked, Rented, Overdue, Returned, Cancelled
 */
if (isset($_GET['status'])) {
    $status = $_GET['status'];

    $allowedStatuses = [
        'Booked',
        'Rented',
        'Overdue',
        'Returned',
        'Cancelled'
    ];

    if (!is_string($status) || !in_array($status, $allowedStatuses, true)) {
        json_error('VALIDATION_ERROR', 'Parameter status tidak valid', 422);
    }

    $where[] = "EXISTS (
        SELECT 1
        FROM rental r_sub
        WHERE r_sub.booking_id = b.booking_id
          AND r_sub.rental_status = :status
    )";

    $params['status'] = $status;
}

/**
 * FILTER: PAYMENT STATUS
 * ======================
 * Filter booking berdasarkan payment status.
 * Allowed values: Pending, AwaitingVerification, Paid, Expired, Rejected, Cancelled
 */
if (isset($_GET['payment_status'])) {
    $paymentStatus = $_GET['payment_status'];

    $allowedPaymentStatuses = [
        'Pending',
        'AwaitingVerification',
        'Paid',
        'Expired',
        'Rejected',
        'Cancelled'
    ];

    if (!is_string($paymentStatus) || !in_array($paymentStatus, $allowedPaymentStatuses, true)) {
        json_error('VALIDATION_ERROR', 'Parameter payment_status tidak valid', 422);
    }

    $where[] = 'p.payment_status = :payment_status';
    $params['payment_status'] = $paymentStatus;
}

/**
 * FILTER: EXCLUDE REJECTED
 * ========================
 * Khusus filter cancelled, kecuali booking yang ditolak admin (payment_status = 'Rejected').
 * Parameter harus bernilai 'true' string (bukan boolean).
 */
if (isset($_GET['exclude_rejected'])) {
    if ($_GET['exclude_rejected'] !== 'true') {
        json_error('VALIDATION_ERROR', 'exclude_rejected harus bernilai true', 422);
    }

    $where[] = "p.payment_status <> 'Rejected'";
}

/**
 * FILTER: FULFILLMENT STATUS
 * ==========================
 * Filter booking berdasarkan fulfillment status.
 * Allowed values: Pending, Confirmed, Shipped, Complete, Cancelled
 */
if (isset($_GET['fulfillment_status'])) {
    $fulfillmentStatus = $_GET['fulfillment_status'];

    $allowedFulfillmentStatuses = [
        'Pending',
        'Confirmed',
        'Shipped',
        'Complete',
        'Cancelled'
    ];

    if (!is_string($fulfillmentStatus) || !in_array($fulfillmentStatus, $allowedFulfillmentStatuses, true)) {
        json_error('VALIDATION_ERROR', 'Parameter fulfillment_status tidak valid', 422);
    }

    $where[] = 'b.fulfillment_status = :fulfillment_status';
    $params['fulfillment_status'] = $fulfillmentStatus;
}

/**
 * FILTER: PAYMENT VERIFIED
 * ========================
 * Filter booking berdasarkan apakah payment sudah diverifikasi admin.
 * true: payment_verified_at IS NOT NULL
 * false: payment_verified_at IS NULL
 */
if (isset($_GET['payment_verified'])) {
    $paymentVerified = $_GET['payment_verified'];

    if ($paymentVerified !== 'true' && $paymentVerified !== 'false') {
        json_error('VALIDATION_ERROR', 'Parameter payment_verified harus true atau false', 422);
    }

    $where[] = $paymentVerified === 'true'
        ? 'p.payment_verified_at IS NOT NULL'
        : 'p.payment_verified_at IS NULL';
}

/**
 * FILTER: SEARCH
 * ==============
 * Search booking_code (exact prefix match, uppercase), full_name (ILIKE), phone (LIKE).
 * Escape LIKE wildcards (\, %, _) untuk mencegah wildcard injection.
 * Max 50 karakter.
 */
if (isset($_GET['search'])) {
    if (!is_string($_GET['search'])) {
        json_error('VALIDATION_ERROR', 'Parameter search harus berupa teks', 422);
    }

    $search = trim($_GET['search']);

    if (mb_strlen($search) > 50) {
        json_error('VALIDATION_ERROR', 'Parameter search maksimal 50 karakter', 422);
    }

    if ($search !== '') {
        $escaped = str_replace(
            ['\\', '%', '_'],
            ['\\\\', '\\%', '\\_'],
            $search
        );

        $where[] = "(
            b.booking_code LIKE :search_code
            OR u.full_name ILIKE :search_name
            OR u.phone LIKE :search_phone
        )";

        $params['search_code'] =
            '%' . strtoupper($escaped) . '%';

        $params['search_name'] =
            '%' . $escaped . '%';

        $params['search_phone'] =
            '%' . $escaped . '%';
    }
}

/**
 * PAGINATION
 * ==========
 * page: minimal 1 (default 1)
 * per_page: 1-100 (default 20)
 * offset = (page - 1) * per_page
 */
$page = 1;

if (isset($_GET['page'])) {
    $page = filter_var(
        $_GET['page'],
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );

    if ($page === false) {
        json_error('VALIDATION_ERROR', 'Parameter page harus bilangan bulat minimal 1', 422);
    }
}

$perPage = 20;

if (isset($_GET['per_page'])) {
    $perPage = filter_var(
        $_GET['per_page'],
        FILTER_VALIDATE_INT,
        [
            'options' => [
                'min_range' => 1,
                'max_range' => 100
            ]
        ]
    );

    if ($perPage === false) {
        json_error('VALIDATION_ERROR', 'Parameter per_page harus antara 1 sampai 100', 422);
    }
}

$offset = ($page - 1) * $perPage;

/**
 * BUILD WHERE SQL
 * ===============
 * Gabungkan semua kondisi WHERE dengan AND.
 * Jika tidak ada filter, string kosong.
 */
$whereSql = $where
    ? 'WHERE ' . implode(' AND ', $where)
    : '';

try {
    /**
     * AUTO-MAINTENANCE
     * ================
     * Sebelum query, jalankan maintenance untuk memastikan status up-to-date:
     * - expire_unpaid_bookings(): booking QRIS expired -> Cancelled, Cash expired -> Cancelled
     * - mark_overdue(): rental end_time passed -> Overdue status
     */
    expire_unpaid_bookings($pdo);
    mark_overdue($pdo);

    /**
     * QUERY 1: COUNT TOTAL BOOKINGS
     * =============================
     * Hitung jumlah DISTINCT booking_id yang match filter.
     * Join booking, users (customer), payment, rental untuk filter yang membutuhkan rental/payment.
     * WHERE clause di-inject dari $whereSql.
     */
    $countSql = "SELECT COUNT(DISTINCT b.booking_id)
                 FROM booking b
                 JOIN users u
                    ON u.user_id = b.customer_id
                 JOIN payment p
                    ON p.booking_id = b.booking_id
                 JOIN rental r
                    ON r.booking_id = b.booking_id
                 $whereSql";

    $stmtCount = $pdo->prepare($countSql);
    $stmtCount->execute($params);

    $total = (int) $stmtCount->fetchColumn();

    /**
     * QUERY 2: FETCH BOOKING LIST WITH SUMMARY
     * ========================================
     * Ambil daftar booking dengan agregasi rental items.
     * Select fields:
     * - booking core fields + timestamps (ISO8601 via to_char)
     * - customer name, phone
     * - payment method, status, refund_status, expires_at, seconds_left (QRIS countdown)
     * - payment_proof_uploaded (boolean: payment_proof_url IS NOT NULL)
     * - payment_verified (boolean: payment_verified_at IS NOT NULL)
     * - items_summary: JSON aggregated dari rental+device (device_id, name, category, duration_days, rental_status)
     * - status counts: count_booked, count_rented, count_overdue, count_returned, count_cancelled (FILTER aggregate)
     * - rental_subtotal (SUM r.total_cost), shipping_cost, total_cost
     * GROUP BY: booking_id, user_id, payment_id (untuk agregasi yang benar)
     * ORDER BY: created_at DESC, booking_id DESC (baru dulu)
     * LIMIT/OFFSET untuk pagination
     */
    $listSql = "SELECT
                    b.booking_id,
                    b.booking_code,
                    u.full_name,
                    u.phone,
                    b.fulfillment_status,
                    to_char(
                        b.scheduled_at,
                        'YYYY-MM-DD\"T\"HH24:MI:SSTZH:TZM'
                    ) AS scheduled_at,

                    to_char(
                        b.created_at,
                        'YYYY-MM-DD\"T\"HH24:MI:SSTZH:TZM'
                    ) AS created_at,

                    to_char(
                        b.shipped_at,
                        'YYYY-MM-DD\"T\"HH24:MI:SSTZH:TZM'
                    ) AS shipped_at,

                    to_char(
                        b.completed_at,
                        'YYYY-MM-DD\"T\"HH24:MI:SSTZH:TZM'
                    ) AS completed_at,

                    p.payment_method,
                    p.payment_status,
                    p.refund_status,

                    to_char(
                        p.payment_expires_at,
                        'YYYY-MM-DD\"T\"HH24:MI:SSTZH:TZM'
                    ) AS payment_expires_at,

                    CASE
                        WHEN p.payment_expires_at IS NULL
                            THEN NULL
                        WHEN p.payment_status = 'Pending'
                            THEN GREATEST(
                                0,
                                CEIL(EXTRACT(EPOCH FROM (
                                    p.payment_expires_at -
                                    statement_timestamp()
                                )))
                            )::INTEGER
                        ELSE 0
                    END AS seconds_left,

                    (p.payment_proof_url IS NOT NULL)
                        AS payment_proof_uploaded,

                    (p.payment_verified_at IS NOT NULL)
                        AS payment_verified,
                    COUNT(*) AS items_count,
                    SUM(r.total_cost) AS rental_subtotal,
                    b.shipping_cost,
                    SUM(r.total_cost) + b.shipping_cost AS total_cost,
                    (
                        SELECT COALESCE(
                            json_agg(
                                json_build_object(
                                    'device_id', ri.device_id,
                                    'device_name', di.device_name,
                                    'category', di.category,
                                    'duration_days', ri.duration_hours / 24,
                                    'rental_status', ri.rental_status
                                )
                                ORDER BY ri.rental_id
                            ),
                            '[]'::json
                        )
                        FROM rental ri
                        JOIN device di
                            ON di.device_id = ri.device_id
                        WHERE ri.booking_id = b.booking_id
                    ) AS items_summary,

                    COUNT(*) FILTER (
                        WHERE r.rental_status = 'Booked'
                    ) AS count_booked,

                    COUNT(*) FILTER (
                        WHERE r.rental_status = 'Rented'
                    ) AS count_rented,

                    COUNT(*) FILTER (
                        WHERE r.rental_status = 'Overdue'
                    ) AS count_overdue,

                    COUNT(*) FILTER (
                        WHERE r.rental_status = 'Returned'
                    ) AS count_returned,

                    COUNT(*) FILTER (
                        WHERE r.rental_status = 'Cancelled'
                    ) AS count_cancelled

                FROM booking b

                JOIN users u
                    ON u.user_id = b.customer_id

                JOIN payment p
                    ON p.booking_id = b.booking_id

                JOIN v_rental r
                    ON r.booking_id = b.booking_id

                $whereSql

                GROUP BY
                    b.booking_id,
                    u.user_id,
                    p.payment_id

                ORDER BY
                    b.created_at DESC,
                    b.booking_id DESC

                LIMIT :limit OFFSET :offset";

    $stmtList = $pdo->prepare($listSql);

    /**
     * BIND DYNAMIC PARAMETERS
     * =======================
     * Bind semua parameter dari $params array (filter values).
     * Lalu bind limit dan offset sebagai PDO::PARAM_INT.
     */
    foreach ($params as $key => $value) {
        $stmtList->bindValue(':' . $key, $value);
    }

    $stmtList->bindValue(
        ':limit',
        $perPage,
        PDO::PARAM_INT
    );

    $stmtList->bindValue(
        ':offset',
        $offset,
        PDO::PARAM_INT
    );

    $stmtList->execute();

    $rows = $stmtList->fetchAll(PDO::FETCH_ASSOC);

    /**
     * HELPER: TRUTHY NORMALIZATION
     * ============================
     * PostgreSQL return boolean sebagai 't'/'f' string atau true/false PHP.
     * Fungsi ini normalize ke PHP bool konsisten.
     * Digunakan untuk: payment_proof_uploaded, payment_verified.
     */
    $isTruthy = static fn(mixed $value): bool =>
        in_array(
            $value,
            [true, 1, '1', 't', 'true'],
            true
        );

    $data = [];

    foreach ($rows as $row) {
        /**
         * PARSE ITEMS SUMMARY JSON
         * ========================
         * items_summary dari subquery JSON sudah berupa string JSON.
         * Decode ke array PHP, validate is_array.
         */
        $itemsSummary = json_decode((string) ($row['items_summary'] ?? '[]'), true);
        if (!is_array($itemsSummary)) {
            throw new RuntimeException('Format ringkasan perangkat tidak valid');
        }

        /**
         * BUILD RESPONSE ITEM
         * ===================
         * Map database row ke structured response object.
         * Type casting untuk konsistensi: int, float, bool.
         * status_count object dengan 5 status rental.
         */
        $data[] = [
            'booking_id' => (int) $row['booking_id'],
            'booking_code' => $row['booking_code'],
            'full_name' => $row['full_name'],
            'phone' => $row['phone'],

            'fulfillment_status' => $row['fulfillment_status'],
            'created_at' => $row['created_at'],
            'scheduled_at' => $row['scheduled_at'],
            'shipped_at' => $row['shipped_at'],
            'completed_at' => $row['completed_at'],

            'payment_method' => $row['payment_method'],
            'payment_status' => $row['payment_status'],
            'refund_status' => $row['refund_status'],
            'payment_expires_at' => $row['payment_expires_at'],

            'seconds_left' => $row['seconds_left'] !== null
                ? (int) $row['seconds_left']
                : null,

            'payment_proof_uploaded' => $isTruthy(
                $row['payment_proof_uploaded']
            ),

            'payment_verified' => $isTruthy(
                $row['payment_verified']
            ),

            'items_count' => (int) $row['items_count'],
            'items_summary' => $itemsSummary,
            'rental_subtotal' => (float) $row['rental_subtotal'],
            'shipping_cost' => (int) $row['shipping_cost'],
            'total_cost' => (float) $row['total_cost'],

            'status_count' => [
                'Booked' => (int) $row['count_booked'],
                'Rented' => (int) $row['count_rented'],
                'Overdue' => (int) $row['count_overdue'],
                'Returned' => (int) $row['count_returned'],
                'Cancelled' => (int) $row['count_cancelled']
            ]
        ];
    }

    /**
     * SUCCESS RESPONSE
     * ================
     * Return data array + pagination meta (page, per_page, total).
     */
    json_response([
        'success' => true,
        'data' => $data,
        'meta' => [
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total
        ]
    ]);

} catch (Throwable $e) {
    /**
     * ERROR HANDLING
     * ==============
     * Log error detail untuk debugging.
     * Return generic SERVER_ERROR ke client.
     */
    error_log('Admin Booking List API Error: ' . $e->getMessage());
    json_error('SERVER_ERROR', 'Gagal mengambil daftar booking', 500);
}