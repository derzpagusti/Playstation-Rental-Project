<?php
/**
 * @file detail.php
 * @description Admin Booking Detail API Endpoint
 *
 * Endpoint untuk mengambil detail lengkap satu booking (order) untuk admin.
 * Menggabungkan: booking info, customer info, payment info, rental items,
 * identity verification, dan action permissions (can_verify, can_ship, dll).
 * Digunakan oleh admin-order-detail.js modal.
 *
 * FEATURES:
 * - Single booking lookup by booking_id
 * - Auto-expire unpaid bookings & mark overdue before query
 * - Rich rental items dengan timeline per item (via build_timeline())
 * - Identity verification status (document upload + admin approval)
 * - Payment verification logic (QRIS: AwaitingVerification + proof, Cash: Pending + not expired)
 * - Fulfillment action permissions: can_verify, can_ship, can_deliver, can_reject, can_manage_refund
 * - Shipping/delivery timing rules (1 jam sebelum scheduled_at untuk ship, scheduled_at untuk deliver)
 * - Delivery location data (lat/lng, distance, duration) untuk map
 *
 * SECURITY:
 * - require_login(['admin', 'owner'])
 * - Input validation: booking_id integer >= 1
 * - Cache-Control: private, no-store
 * - Prepared statements untuk SQL injection prevention
 *
 * REQUEST:
 * GET /api/admin/bookings/detail.php?booking_id=123
 * Query params:
 * - booking_id: int >= 1 (required)
 *
 * SUCCESS RESPONSE (200):
 * {
 *   "success": true,
 *   "data": {
 *     "booking_id": int,
 *     "booking_code": "string",
 *     "created_at": "ISO8601",
 *     "address_snapshot": "string",
 *     "additional_notes": "string|null",
 *     "delivery_latitude": float|null,
 *     "delivery_longitude": float|null,
 *     "delivery_distance_meters": int|null,
 *     "delivery_duration_seconds": int|null,
 *     "fulfillment_status": "string",
 *     "scheduled_at": "ISO8601|null",
 *     "shipping_available_at": "ISO8601|null",
 *     "shipped_at": "ISO8601|null",
 *     "completed_at": "ISO8601|null",
 *     "cancel_reason": "string|null",
 *
 *     "customer": {
 *       "user_id": int,
 *       "full_name": "string",
 *       "phone": "string",
 *       "email": "string",
 *       "address": "string",
 *       "identity_doc_type": "string|null",
 *       "identity_doc_uploaded": bool,
 *       "identity_status": "Pending|Verified|Rejected"
 *     },
 *
 *     "payment": {
 *       "payment_id": int,
 *       "method": "QRIS|Cash",
 *       "status": "string",
 *       "expires_at": "ISO8601|null",
 *       "seconds_left": int|null,
 *       "proof_uploaded": bool,
 *       "verified": bool,
 *       "verified_at": "ISO8601|null",
 *       "paid_at": "ISO8601|null",
 *       "verified_by": "string|null",
 *       "refund_status": "string|null",
 *       "refund_amount": float|null,
 *       "refund_received_at": "ISO8601|null",
 *       "refunded_at": "ISO8601|null",
 *       "refunded_by": int|null,
 *       "refund_note": "string|null"
 *     },
 *
 *     "verification": {
 *       "identity_uploaded": bool,
 *       "identity_verified": bool,
 *       "payment_proof_uploaded": bool,
 *       "payment_verified": bool,
 *       "can_verify": bool,
 *       "can_ship": bool,
 *       "can_deliver": bool,
 *       "can_reject": bool,
 *       "can_manage_refund": bool
 *     },
 *
 *     "verified_by": "string|null",
 *     "staff_id": int|null,
 *     "items_count": int,
 *     "rental_subtotal": float,
 *     "shipping_cost": int,
 *     "total_cost": float,
 *     "items": [
 *       {
 *         "rental_id": int,
 *         "device_id": int,
 *         "device_name": "string",
 *         "category": "string",
 *         "start_time": "ISO8601",
 *         "end_time": "ISO8601",
 *         "duration_days": int,
 *         "duration_hours": int,
 *         "price_per_day": float|null,
 *         "total_cost": float,
 *         "rental_status": "string",
 *         "timeline": [...],  // dari build_timeline()
 *         "condition_at_return": "string|null"
 *       }
 *     ]
 *   }
 * }
 *
 * ERROR RESPONSES:
 * - 405: METHOD_NOT_ALLOWED
 * - 422: VALIDATION_ERROR (invalid booking_id)
 * - 404: NOT_FOUND (booking tidak exist)
 * - 401/403: UNAUTHENTICATED/FORBIDDEN
 * - 500: SERVER_ERROR
 *
 * BUSINESS LOGIC - ACTION PERMISSIONS:
 * =====================================
 * can_verify: fulfillment=Pending + identity_verified + payment_ready + all_booked
 *   - QRIS payment_ready: status=AwaitingVerification + proof_uploaded
 *   - Cash payment_ready: status=Pending + (expires_at=null OR seconds_left>0)
 * can_ship: fulfillment=Confirmed + payment=Paid + all_booked + shipping_time_ready
 *   - shipping_time_ready: scheduled_at null OR now >= scheduled_at - 1 hour
 * can_deliver: fulfillment=Shipped + payment=Paid + all_booked + delivery_time_ready
 *   - delivery_time_ready: scheduled_at null OR now >= scheduled_at
 * can_reject: fulfillment=Pending + payment pending/awaiting + all_booked
 * can_manage_refund: fulfillment=Cancelled + QRIS + payment in [Rejected,Expired,Cancelled]
 *
 * @author NovaPS Team
 * @version 1.0.0
 */

require __DIR__ . '/../../../../app/includes/bootstrap.php';

// Prevent caching of sensitive order data
header('Cache-Control: private, no-store');

/**
 * VALIDASI HTTP METHOD
 * ====================
 * Hanya GET allowed untuk read endpoint.
 */
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    json_error(
        'METHOD_NOT_ALLOWED',
        'Gunakan metode GET',
        405
    );
}

/**
 * AUTENTIKASI & AUTHORIZATION
 * ===========================
 * require_login(['admin', 'owner']) validasi session & role.
 */
require_login(['admin', 'owner']);

/**
 * VALIDASI BOOKING_ID PARAMETER
 * =============================
 * - Harus present di query string
 * - Harus string (bukan array)
 * - filter_var dengan FILTER_VALIDATE_INT + min_range=1
 * - Return 422 jika invalid
 */
$rawBookingId = $_GET['booking_id'] ?? null;

$bookingId = is_string($rawBookingId)
    ? filter_var(
        $rawBookingId,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    )
    : false;

if ($bookingId === false) {
    json_error(
        'VALIDATION_ERROR',
        'booking_id harus berupa bilangan bulat minimal 1',
        422
    );
}

/**
 * HELPER: BOOLEAN NORMALIZATION
 * =============================
 * PostgreSQL return boolean sebagai 't'/'f' string atau true/false PHP.
 * Fungsi ini normalize ke PHP bool konsisten.
 * Digunakan untuk: payment_proof_uploaded, payment_verified, dll.
 */
function detailBoolean(mixed $value): bool
{
    return in_array(
        $value,
        [true, 1, '1', 't', 'true'],
        true
    );
}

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
     * QUERY 1: BOOKING + CUSTOMER + PAYMENT + STAFF
     * =============================================
     * Single query join 4 tabel:
     * - booking (b): core booking data
     * - users as c (customer): customer info + identity doc
     * - payment (p): payment info + refund info
     * - users as s (staff): verified_by name (LEFT JOIN - optional)
     *
     * Fields: semua booking fields, customer fields, payment fields, timestamps
     * Calculated: seconds_left untuk QRIS countdown (GREATEST 0, CEIL epoch diff)
     * Timestamps di-format ISO8601 via to_char() PostgreSQL
     */
    $stmt = $pdo->prepare(
        "SELECT
            b.booking_id,
            b.booking_code,
            b.address_snapshot,
            b.delivery_latitude,
            b.delivery_longitude,
            b.shipping_cost,
            b.delivery_distance_meters,
            b.delivery_duration_seconds,
            b.fulfillment_status,
            b.additional_notes,
            b.cancel_reason,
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

            c.user_id AS customer_id,
            c.full_name AS customer_name,
            c.phone AS customer_phone,
            c.email AS customer_email,
            c.address AS customer_address,
            c.identity_doc_type,
            c.identity_doc_url,
            c.identity_status,

            p.payment_id,
            p.payment_method,
            p.payment_status,
            p.payment_proof_url,
            p.refund_status,
            p.refund_amount,
            p.refund_received_at,
            p.refunded_at,
            p.refunded_by,
            p.refund_note,
            to_char(
                p.payment_expires_at,
                'YYYY-MM-DD\"T\"HH24:MI:SSTZH:TZM'
            ) AS payment_expires_at,
            to_char(
                p.payment_verified_at,
                'YYYY-MM-DD\"T\"HH24:MI:SSTZH:TZM'
            ) AS payment_verified_at,
            to_char(
                p.paid_at,
                'YYYY-MM-DD\"T\"HH24:MI:SSTZH:TZM'
            ) AS paid_at,

            CASE
                WHEN p.payment_expires_at IS NULL THEN NULL
                WHEN p.payment_status = 'Pending' THEN
                    GREATEST(
                        0,
                        CEIL(EXTRACT(EPOCH FROM (
                            p.payment_expires_at -
                            statement_timestamp()
                        )))
                    )::INTEGER
                ELSE 0
            END AS seconds_left,

            s.user_id AS staff_id,
            s.full_name AS verified_by

         FROM booking b
         JOIN users c
            ON c.user_id = b.customer_id
         JOIN payment p
            ON p.booking_id = b.booking_id
         LEFT JOIN users s
            ON s.user_id = b.staff_id

         WHERE b.booking_id = :booking_id"
    );

    $stmt->execute([
        'booking_id' => $bookingId
    ]);

    $booking = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$booking) {
        json_error(
            'NOT_FOUND',
            'Booking tidak ditemukan',
            404
        );
    }

    /**
     * QUERY 2: RENTAL ITEMS
     * =====================
     * Ambil semua rental items untuk booking ini.
     * Join v_rental view (sudah include device) + device table untuk category.
     * Fields: rental_id, device_id, device_name, category, timestamps, duration, pricing, status
     * ORDER BY rental_id ASC untuk konsistensi.
     */
    $stmt = $pdo->prepare(
        "SELECT
            r.rental_id,
            r.device_id,
            d.device_name,
            d.category,

            to_char(
                r.start_time,
                'YYYY-MM-DD\"T\"HH24:MI:SSTZH:TZM'
            ) AS start_time,
            to_char(
                r.end_time,
                'YYYY-MM-DD\"T\"HH24:MI:SSTZH:TZM'
            ) AS end_time,

            r.duration_hours,
            r.price_per_day,
            r.total_cost,
            r.rental_status,

            to_char(
                r.rented_at,
                'YYYY-MM-DD\"T\"HH24:MI:SSTZH:TZM'
            ) AS rented_at,
            to_char(
                r.overdue_at,
                'YYYY-MM-DD\"T\"HH24:MI:SSTZH:TZM'
            ) AS overdue_at,
            to_char(
                r.returned_at,
                'YYYY-MM-DD\"T\"HH24:MI:SSTZH:TZM'
            ) AS returned_at,

            r.condition_at_return

         FROM v_rental r
         JOIN device d
            ON d.device_id = r.device_id

         WHERE r.booking_id = :booking_id
         ORDER BY r.rental_id ASC"
    );

    $stmt->execute([
        'booking_id' => $bookingId
    ]);

    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $items = [];
    $grandTotal = 0.0;

    foreach ($rows as $row) {
        $durationHours = (int) $row['duration_hours'];
        $itemTotal = (float) $row['total_cost'];

        $grandTotal += $itemTotal;

        /**
         * BUILD ITEM OBJECT
         * =================
         * duration_days = intdiv(duration_hours, 24) - pembagian bulat
         * timeline = build_timeline() dari app/functions/rental.php
         *   - Merged row data + booking created_at untuk timeline lengkap
         *   - Return array of timeline events (status changes dengan timestamp)
         */
        $items[] = [
            'rental_id' => (int) $row['rental_id'],
            'device_id' => (int) $row['device_id'],
            'device_name' => $row['device_name'],
            'category' => $row['category'],

            'start_time' => $row['start_time'],
            'end_time' => $row['end_time'],

            'duration_days' => intdiv($durationHours, 24),
            'duration_hours' => $durationHours,

            'price_per_day' => $row['price_per_day'] !== null
                ? (float) $row['price_per_day']
                : null,

            'total_cost' => $itemTotal,
            'rental_status' => $row['rental_status'],

            'timeline' => build_timeline(array_merge($row, ['created_at' => $booking['created_at']])),
            'condition_at_return' => $row['condition_at_return']
        ];
    }

    /**
     * IDENTITY VERIFICATION STATUS
     * ============================
     * identity_uploaded: identity_doc_url tidak kosong
     * identity_status: dari users.identity_status (Pending|Verified|Rejected)
     * identity_verified: status=Verified + uploaded + doc_type not empty
     *   - Semua 3 harus true untuk dianggap verified
     */
    $identityUploaded = trim((string) ($booking['identity_doc_url'] ?? '')) !== '';

    $identityStatus = $booking['identity_status'];

    $identityVerified =
        $identityStatus === 'Verified' &&
        $identityUploaded &&
        !empty($booking['identity_doc_type']);

    /**
     * PAYMENT VERIFICATION STATUS
     * ===========================
     * proof_uploaded: payment_proof_url not empty
     * payment_verified: payment_verified_at not null (admin sudah verify)
     */
    $proofUploaded = !empty($booking['payment_proof_url']);
    $paymentVerified = $booking['payment_verified_at'] !== null;

    /**
     * PAYMENT READY CHECK (untuk can_verify)
     * ======================================
     * QRIS: status=AwaitingVerification (customer upload proof) + proof_uploaded
     * Cash: status=Pending + (expires_at null OR seconds_left > 0 - belum expired)
     * Default: false
     */
    $paymentReady = match ($booking['payment_method']) {
        'QRIS' => (
            $booking['payment_status'] === 'AwaitingVerification'
            && $proofUploaded
        ),
        'Cash' => $booking['payment_status'] === 'Pending'
            && (
                $booking['payment_expires_at'] === null
                || (int) $booking['seconds_left'] > 0
            ),
        default => false
    };

    /**
     * ALL BOOKED CHECK
     * ================
     * Semua rental items harus status='Booked' untuk bisa verify/ship.
     * Jika ada yang sudah Rented/Overdue/Returned -> tidak bisa verify.
     */
    $allBooked = count($items) > 0;

    foreach ($items as $item) {
        if ($item['rental_status'] !== 'Booked') {
            $allBooked = false;
            break;
        }
    }

    /**
     * CAN VERIFY LOGIC
     * ================
     * Admin bisa verify (approve order) jika:
     * - fulfillment_status = 'Pending' (belum dikonfirmasi)
     * - identity_verified = true (customer identity approved)
     * - payment_ready = true (payment siap diverifikasi)
     * - all_booked = true (semua item status Booked)
     */
    $canVerify = $booking['fulfillment_status'] === 'Pending'
        && $identityVerified
        && $paymentReady
        && $allBooked;

    /**
     * SHIPPING / DELIVERY TIMING
     * ==========================
     * scheduled_at: waktu delivery yang customer pilih (bisa null = immediate)
     * shipping_available_at: scheduled_at - 1 hour (admin bisa ship 1 jam sebelum)
     * delivery_time_ready: now >= scheduled_at (atau scheduled_at null = immediate)
     *
     * Timezone: Asia/Jakarta (konsisten dengan DB)
     */
    $scheduledAt = $booking['scheduled_at'] !== null
        ? new DateTimeImmutable($booking['scheduled_at'])
        : null;

    $now = new DateTimeImmutable(
        'now',
        new DateTimeZone('Asia/Jakarta')
    );

    $shippingAvailableAt = $scheduledAt?->modify('-1 hour');

    $shippingTimeReady =
        $shippingAvailableAt === null ||
        $now >= $shippingAvailableAt;

    $deliveryTimeReady =
        $scheduledAt === null ||
        $now >= $scheduledAt;

    /**
     * CAN SHIP LOGIC
     * ==============
     * Admin bisa ship (mark as shipped) jika:
     * - fulfillment_status = 'Confirmed' (sudah diverifikasi)
     * - payment_status = 'Paid' (payment verified/confirmed)
     * - all_booked = true (semua item ready)
     * - shipping_time_ready = true (waktu shipping sudah tiba)
     */
    $canShip = $booking['fulfillment_status'] === 'Confirmed'
        && $booking['payment_status'] === 'Paid'
        && $allBooked
        && $shippingTimeReady;

    /**
     * CAN DELIVER LOGIC
     * =================
     * Admin bisa deliver (mark as complete) jika:
     * - fulfillment_status = 'Shipped' (sudah dikirim)
     * - payment_status = 'Paid'
     * - all_booked = true
     * - delivery_time_ready = true (waktu delivery sudah tiba)
     */
    $canDeliver = $booking['fulfillment_status'] === 'Shipped'
        && $booking['payment_status'] === 'Paid'
        && $allBooked
        && $deliveryTimeReady;

    /**
     * CAN REJECT LOGIC
     * ================
     * Admin bisa reject (batalkan order) jika:
     * - fulfillment_status = 'Pending' (belum diverifikasi)
     * - Payment masih pending/awaiting:
     *   - QRIS: payment_status = AwaitingVerification
     *   - Cash: payment_status = Pending
     * - all_booked = true
     */
    $canReject = $booking['fulfillment_status'] === 'Pending'
        &&  (($booking['payment_method'] === 'QRIS' && $booking['payment_status'] === 'AwaitingVerification') ||
            ($booking['payment_method'] === 'Cash' && $booking['payment_status'] === 'Pending')) && $allBooked;

    /**
     * CAN MANAGE REFUND LOGIC
     * =======================
     * Admin bisa manage refund (review/process) jika:
     * - fulfillment_status = 'Cancelled' (order dibatalkan)
     * - payment_method = 'QRIS' (hanya QRIS yang perlu refund)
     * - payment_status IN (Rejected, Expired, Cancelled) - payment gagal/expired
     */
    $canManageRefund =
        $booking['fulfillment_status'] === 'Cancelled'
        && $booking['payment_method'] === 'QRIS'
        && in_array(
            $booking['payment_status'],
            ['Rejected', 'Expired', 'Cancelled'],
            true
        );

    /**
     * SUCCESS RESPONSE
     * ================
     * Structured response dengan nested objects:
     * - booking core fields
     * - customer object
     * - payment object (include refund fields)
     * - verification object (action permissions)
     * - items array dengan timeline per item
     * - totals: rental_subtotal, shipping_cost, total_cost
     */
    json_response([
        'success' => true,
        'data' => [
            'booking_id' => (int) $booking['booking_id'],
            'booking_code' => $booking['booking_code'],
            'created_at' => $booking['created_at'],
            'address_snapshot' => $booking['address_snapshot'],
            'additional_notes' => $booking['additional_notes'],
            'delivery_latitude' => $booking['delivery_latitude'] !== null
                    ? (float) $booking['delivery_latitude']
                    : null,
            'delivery_longitude' => $booking['delivery_longitude'] !== null
                    ? (float) $booking['delivery_longitude']
                    : null,
            'delivery_distance_meters' =>
                $booking['delivery_distance_meters'] !== null
                    ? (int) $booking['delivery_distance_meters']
                    : null,
            'delivery_duration_seconds' =>
                $booking['delivery_duration_seconds'] !== null
                    ? (int) $booking['delivery_duration_seconds']
                    : null,
            'fulfillment_status' => $booking['fulfillment_status'],
            'scheduled_at' => $booking['scheduled_at'],
            'shipping_available_at' => $shippingAvailableAt?->format(DATE_ATOM),
            'shipped_at' => $booking['shipped_at'],
            'completed_at' => $booking['completed_at'],
            'cancel_reason' => $booking['cancel_reason'],

            'customer' => [
                'user_id' => (int) $booking['customer_id'],
                'full_name' => $booking['customer_name'],
                'phone' => $booking['customer_phone'],
                'email' => $booking['customer_email'],
                'address' => $booking['customer_address'],

                'identity_doc_type' => $booking['identity_doc_type'],
                'identity_doc_uploaded' => $identityUploaded,
                'identity_status' => $identityStatus,
            ],

            'payment' => [
                'payment_id' => (int) $booking['payment_id'],
                'method' => $booking['payment_method'],
                'status' => $booking['payment_status'],

                'expires_at' => $booking['payment_expires_at'],
                'seconds_left' => $booking['seconds_left'] !== null
                    ? (int) $booking['seconds_left']
                    : null,

                'proof_uploaded' => $proofUploaded,
                'verified' => $paymentVerified,
                'verified_at' => $booking['payment_verified_at'],
                'paid_at' => $booking['paid_at'],

                'verified_by' => $booking['verified_by'],

                'refund_status' => $booking['refund_status'],

                'refund_amount' => $booking['refund_amount'] !== null
                    ? (float) $booking['refund_amount']
                    : null,

                'refund_received_at' => $booking['refund_received_at'],

                'refunded_at' => $booking['refunded_at'],

                'refunded_by' => $booking['refunded_by'] !== null
                    ? (int) $booking['refunded_by']
                    : null,

                'refund_note' => $booking['refund_note'],
            ],

            'verification' => [
                'identity_uploaded' => $identityUploaded,
                'identity_verified' => $identityVerified,
                'payment_proof_uploaded' => $proofUploaded,
                'payment_verified' => $paymentVerified,
                'can_verify' => $canVerify,
                'can_ship' => $canShip,
                'can_deliver' => $canDeliver,
                'can_reject' => $canReject,
                'can_manage_refund' => $canManageRefund,
            ],

            'verified_by' => $booking['verified_by'],
            'staff_id' => $booking['staff_id'] !== null
                ? (int) $booking['staff_id']
                : null,
            'items_count' => count($items),
            'rental_subtotal' => $grandTotal,
            'shipping_cost' => (int) $booking['shipping_cost'],
            'total_cost' => $grandTotal + (int) $booking['shipping_cost'],
            'items' => $items
        ]
    ]);

} catch (Throwable $e) {
    /**
     * ERROR HANDLING
     * ==============
     * Log error detail untuk debugging.
     * Return generic SERVER_ERROR ke client.
     */
    error_log(
        'Admin Booking Detail API Error: ' . $e->getMessage()
    );

    json_error(
        'SERVER_ERROR',
        'Gagal mengambil detail booking', 500
    );
}