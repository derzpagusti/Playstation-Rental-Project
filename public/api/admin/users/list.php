<?php
/**
 * @file list.php
 * @description Admin API - List Customers with Search, Filter & Pagination
 *
 * Endpoint untuk admin mengambil daftar customer (role='customer')
 * dengan fitur pencarian, filter status identitas, dan pagination.
 *
 * METHOD: GET
 * AUTH: Admin/Owner session
 * QUERY PARAMETERS:
 * - search: string (max 100 chars) - search full_name, email, phone
 * - identity_status: ''|'Missing'|'Pending'|'Verified'|'Rejected'
 * - page: integer >= 1 (default 1)
 *
 * RESPONSE (200):
 * {
 *   "success": true,
 *   "data": [
 *     {
 *       "user_id": 12,
 *       "full_name": "John Doe",
 *       "email": "john@example.com",
 *       "phone": "08123456789",
 *       "address": "Jl. Contoh No. 123",
 *       "identity_doc_type": "KTP",
 *       "identity_status": "Verified",
 *       "identity_reject_reason": null,
 *       "identity_verified_at": "2024-01-15T10:30:00+07:00",
 *       "identity_verified_by": 1,
 *       "has_identity_doc": true,
 *       "total_orders": 5,
 *       "completed_orders": 3
 *     }
 *   ],
 *   "meta": {
 *     "page": 1,
 *     "per_page": 20,
 *     "total": 45,
 *     "total_pages": 3
 *   }
 * }
 *
 * SEARCH LOGIC:
 * - ILIKE (case-insensitive) pada: full_name, email, phone
 * - COALESCE untuk handle NULL values
 * - Wildcard % di awal & akhir (substring match)
 * - Escape special chars: \, %, _ untuk prevent SQL injection via LIKE
 *
 * IDENTITY STATUS FILTER:
 * - '' (kosong) = all statuses
 * - 'Missing': belum upload dokumen
 * - 'Pending': menunggu verifikasi admin
 * - 'Verified': sudah diverifikasi
 * - 'Rejected': ditolak admin
 *
 * AGGREGATION:
 * - total_orders: COUNT(b.booking_id) - semua booking customer
 * - completed_orders: FILTER WHERE fulfillment_status = 'Complete'
 *
 * PAGINATION:
 * - per_page = 20 (fixed)
 * - OFFSET = (page - 1) * per_page
 * - ORDER BY user_id DESC (terbaru dulu)
 *
 * SECURITY:
 * - require_login(['admin', 'owner'])
 * - Cross-check admin role dengan database (prevent session tampering)
 * - Cache-Control: private, no-store
 *
 * ERROR CODES:
 * - 401 UNAUTHORIZED
 * - 403 FORBIDDEN (role/DB cross-check failed)
 * - 405 METHOD_NOT_ALLOWED
 * - 422 VALIDATION_ERROR (search, page, identity_status)
 * - 500 SERVER_ERROR
 *
 * @author NovaPS Team
 * @version 1.0.0
 */

declare(strict_types=1);

/**
 * BOOTSTRAP & CONFIGURATION
 * =========================
 * Memuat:
 * - Database connection ($pdo)
 * - Helper functions: require_login(), json_response(), json_error()
 * - Session start
 */
require_once __DIR__ . '/../../../../app/includes/bootstrap.php';

/**
 * HTTP RESPONSE HEADERS
 * =====================
 * Cache-Control: private, no-store
 * Mencegah caching data customer sensitif.
 */
header('Cache-Control: private, no-store');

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
 * require_login(['admin', 'owner']):
 * 1. Validasi session aktif
 * 2. Cek role dalam session
 * 3. Return $auth array
 *
 * TAMBAHAN: CROSS-CHECK ROLE DENGAN DATABASE
 * ==========================================
 * Query: SELECT 1 FROM users WHERE user_id = :id AND role = :role
 *
 * Alasan:
 * - Session bisa di-tamper (role diubah di client/browser)
 * - Cross-check memastikan role di DB masih admin/owner
 * - Jika mismatch -> 403 FORBIDDEN
 */
$auth = require_login(['admin', 'owner']);

$stmt = $pdo->prepare(
    "SELECT 1
     FROM users
     WHERE user_id = :id AND role = :role"
);

$stmt->execute([
    'id' => (int) $auth['user_id'],
    'role' => $auth['role']
]);

if (!$stmt->fetchColumn()) {
    json_error('FORBIDDEN', 'Akses admin ditolak', 403);
}

/**
 * VALIDASI SEARCH PARAMETER
 * =========================
 * - Optional, string
 * - Max 100 karakter (trimmed)
 * - Gunakan mb_strlen untuk UTF-8 safe
 */
$search = $_GET['search'] ?? '';

if (!is_string($search) || mb_strlen(trim($search)) > 100) {
    json_error('VALIDATION_ERROR', 'Pencarian tidak valid', 422);
}

/**
 * VALIDASI PAGE PARAMETER
 * =======================
 * - Optional integer >= 1
 * - Default: 1
 * - filter_var dengan FILTER_VALIDATE_INT + min_range
 */
$page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

if ($page === false) {
    json_error('VALIDATION_ERROR', 'Halaman tidak valid', 422);
}

/**
 * PAGINATION CONSTANTS
 * ====================
 * perPage: 20 items per halaman (fixed)
 * offset: calculated dari page
 */
$perPage = 20;
$offset = ($page - 1) * $perPage;

/**
 * VALIDASI IDENTITY_STATUS FILTER
 * ===============================
 * - Optional string
 * - Allowed values: '', 'Missing', 'Pending', 'Verified', 'Rejected'
 * - Empty string = no filter (all statuses)
 */
$identityStatus = $_GET['identity_status'] ?? '';

$allowedStatuses = [
    '',
    'Missing',
    'Pending',
    'Verified',
    'Rejected'
];

if (!is_string($identityStatus) || !in_array($identityStatus, $allowedStatuses, true)) {
    json_error('VALIDATION_ERROR', 'Status identitas tidak valid', 422);
}

/**
 * BUILD IDENTITY FILTER SQL FRAGMENT
 * ==================================
 * Jika identityStatus tidak kosong, tambahkan WHERE clause.
 * Parameter binding nanti di $params array.
 */
$identityFilter = $identityStatus !== '' ? ' AND u.identity_status = :identity_status' : '';

/**
 * PREPARE SEARCH PATTERN (LIKE ESCAPING)
 * ======================================
 * 1. trim() whitespace
 * 2. Escape LIKE special chars: \ -> \\, % -> \%, _ -> \_
 *    (menggunakan ESCAPE '\\' di query)
 * 3. Wrap dengan % untuk substring match: %search%
 *
 * Alasan escape:
 * - User input bisa mengandung % atau _
 * - Tanpa escape, % jadi wildcard, _ jadi single char wildcard
 * - Escape memastikan literal match
 */
$search = trim($search);
$escaped = str_replace(
    ['\\', '%', '_'],
    ['\\\\', '\\%', '\\_'],
    $search
);
$pattern = '%' . $escaped . '%';

/**
 * MAIN TRY-CATCH BLOCK
 * ====================
 * Handle database queries (count + select) dengan error handling.
 */
try {
    /* =========================================
       1. COUNT TOTAL CUSTOMERS (FOR PAGINATION)
       ========================================= */
    /**
     * COUNT QUERY
     * ===========
     * Hitung total customer yang match filter.
     * Digunakan untuk pagination meta (total, total_pages).
     *
     * WHERE conditions:
     * - u.role = 'customer'
     * - Search: full_name ILIKE :name OR email ILIKE :email OR phone ILIKE :phone
     * - COALESCE untuk handle NULL email/phone
     * - Identity status filter (optional)
     */
    $countStmt = $pdo->prepare(
        "SELECT COUNT(*)
         FROM users u
         WHERE u.role = 'customer'
           AND (
             u.full_name ILIKE :name
             OR COALESCE(u.email, '') ILIKE :email
             OR COALESCE(u.phone, '') ILIKE :phone
           )
        {$identityFilter}"
    );

    /**
     * BIND PARAMETERS
     * ===============
     * Gunakan named parameters untuk kejelasan.
     * Pattern sama untuk name, email, phone.
     */
    $params = [
        'name' => $pattern,
        'email' => $pattern,
        'phone' => $pattern
    ];

    if ($identityStatus !== '') {
        $params['identity_status'] = $identityStatus;
    }

    $countStmt->execute($params);
    $total = (int) $countStmt->fetchColumn();

    /* =========================================
       2. FETCH CUSTOMER LIST WITH AGGREGATION
       ========================================= */
    /**
     * MAIN SELECT QUERY
     * =================
     * Select customer fields + aggregations:
     * - Basic info: user_id, full_name, email, phone, address
     * - Identity: identity_doc_type, identity_status, identity_reject_reason, identity_verified_at, identity_verified_by
     * - has_identity_doc: boolean (identity_doc_url IS NOT NULL)
     * - total_orders: COUNT(b.booking_id) - semua booking
     * - completed_orders: COUNT FILTER WHERE fulfillment_status = 'Complete'
     *
     * JOIN: LEFT JOIN booking b ON b.customer_id = u.user_id
     * - LEFT JOIN: include customers tanpa booking (total_orders = 0)
     *
     * GROUP BY: u.user_id (required untuk agregat)
     * ORDER BY: u.user_id DESC (terbaru dulu)
     * LIMIT/OFFSET: pagination
     */
    $stmt = $pdo->prepare(
        "SELECT
            u.user_id,
            u.full_name,
            u.email,
            u.phone,
            u.address,
            u.identity_doc_type,
            u.identity_status,
            u.identity_reject_reason,
            u.identity_verified_at,
            u.identity_verified_by,
            (u.identity_doc_url IS NOT NULL) AS has_identity_doc,
            COUNT(b.booking_id) AS total_orders,
            COUNT(b.booking_id) FILTER (
                WHERE b.fulfillment_status = 'Complete'
            ) AS completed_orders
         FROM users u
         LEFT JOIN booking b
           ON b.customer_id = u.user_id
         WHERE u.role = 'customer'
           AND (
             u.full_name ILIKE :name
             OR COALESCE(u.email, '') ILIKE :email
             OR COALESCE(u.phone, '') ILIKE :phone
           )
        {$identityFilter}
         GROUP BY u.user_id
         ORDER BY u.user_id DESC
         LIMIT :limit OFFSET :offset"
    );

    /**
     * BIND SEARCH PARAMETERS
     * ======================
     * Loop $params array untuk bind value.
     */
    foreach ($params as $key => $value) {
        $stmt->bindValue(':' . $key, $value);
    }

    /**
     * BIND PAGINATION PARAMETERS
     * ==========================
     * PDO::PARAM_INT untuk integer binding yang aman.
     */
    $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();

    /**
     * TRUTHY HELPER FUNCTION
     * ======================
     * Convert database boolean-ish values ke PHP boolean.
     * PostgreSQL boolean bisa: true, false, 't', 'f', '1', '0', 1, 0
     *
     * Arrow function static untuk performa (no closure capture).
     */
    $truthy = static fn(mixed $value): bool =>
        in_array($value, [true, 1, '1', 't', 'true'], true);

    /**
     * BUILD RESPONSE DATA ARRAY
     * =========================
     * Loop result rows -> build structured array.
     */
    $data = [];

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $data[] = [
            'user_id' => (int) $row['user_id'],
            'full_name' => $row['full_name'],
            'email' => $row['email'],
            'phone' => $row['phone'],
            'address' => $row['address'],
            'identity_doc_type' => $row['identity_doc_type'],
            'identity_status' => $row['identity_status'],
            'identity_reject_reason' => $row['identity_reject_reason'],
            'identity_verified_at' => $row['identity_verified_at'],
            'identity_verified_by' => $row['identity_verified_by'] !== null
                ? (int) $row['identity_verified_by']
                : null,
            'has_identity_doc' => $truthy(
                $row['has_identity_doc']
            ),
            'total_orders' => (int) $row['total_orders'],
            'completed_orders' => (int) $row['completed_orders']
        ];
    }

    /* =========================================
       3. JSON RESPONSE
       ========================================= */
    json_response([
        'success' => true,
        'data' => $data,
        'meta' => [
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'total_pages' => max(1, (int) ceil($total / $perPage))
        ]
    ]);

} catch (Throwable $e) {

    /**
     * ERROR HANDLING
     * ==============
     * Log error detail untuk debugging.
     * Return generic 500 SERVER_ERROR.
     */
    error_log('Admin Users List Error: ' . $e->getMessage());
    json_error('SERVER_ERROR', 'Gagal mengambil daftar customer', 500);
}