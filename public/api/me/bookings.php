<?php
/**
 * @file bookings.php
 * @description Customer API - My Bookings (Riwayat Pesanan Saya)
 *
 * Endpoint untuk customer login melihat daftar booking mereka
 * (riwayat + aktif). Digunakan di halaman order-status atau account.
 *
 * METHOD: GET
 * AUTH: Customer session (require_login)
 * CONTENT-TYPE: application/json
 *
 * RESPONSE (200):
 * {
 *   "success": true,
 *   "data": [
 *     {
 *       "booking_id": 1,
 *       "booking_code": "BK20250120",
 *       "created_at": "2025-01-20T10:00:00+07:00",
 *       "fulfillment_status": "Delivered",
 *       "scheduled_at": "2025-01-25T14:00:00+07:00",
 *       "payment_status": "Verified",
 *       "payment_method": "QRIS",
 *       "total_cost": 115000,
 *       "items": [
 *         {
 *           "device_id": 12,
 *           "device_name": "PS5 Disc Edition",
 *           "category": "PS5",
 *           "rental_status": "Returned",
 *           "start_time": "2025-01-25T14:00:00+07:00",
 *           "end_time": "2025-01-27T14:00:00+07:00"
 *         }
 *       ]
 *     }
 *   ]
 * }
 *
 * BUSINESS LOGIC:
 *
 * 1. AUTHENTICATION:
 *    - require_login(['customer']) -> validasi session customer
 *    - $customerId dari auth['user_id']
 *
 * 2. DATA REFRESH (Before Query):
 *    - expire_unpaid_bookings(): cleanup booking expired
 *    - mark_overdue(): update rental status Overdue
 *
 * 3. DATA SOURCE:
 *    - get_customer_bookings($pdo, $customerId) dari app/functions/bookings.php
 *    - Return array booking dengan items (rental) per booking
 *    - Urutkan: terbaru dulu (created_at DESC)
 *    - Include: booking_code, fulfillment_status, payment_status, items
 *
 * 4. USE CASES:
 *    - Halaman "Riwayat Pesanan" / "Order Status"
 *    - Customer cek status booking aktif & riwayat
 *
 * ERROR CODES:
 * - 405 METHOD_NOT_ALLOWED
 * - 401 UNAUTHORIZED (no session / invalid)
 * - 500 SERVER_ERROR
 *
 * CACHING:
 * - header('Cache-Control: private, no-store')
 * - Data pribadi customer, tidak di-cache
 *
 * @author NovaPS Team
 * @version 1.0.0
 */

declare(strict_types=1);

/**
 * BOOTSTRAP & FUNCTIONS
 * =====================
 * Memuat:
 * - bootstrap.php: Database ($pdo), helpers (require_login, json_response, json_error)
 * - functions/bookings.php: expire_unpaid_bookings(), mark_overdue(), get_customer_bookings()
 */
require_once __DIR__ . '/../../../app/includes/bootstrap.php';
require_once __DIR__ . '/../../../app/functions/bookings.php';

/**
 * CACHE CONTROL HEADER
 * ====================
 * Private, no-store: data pribadi customer, jangan cache browser/CDN.
 * Riwayat booking sensitif, harus fresh setiap request.
 */
header('Cache-Control: private, no-store');

/**
 * VALIDASI HTTP METHOD
 * ====================
 * Hanya GET allowed untuk my bookings.
 */
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    json_error('METHOD_NOT_ALLOWED', 'Gunakan method GET', 405);
}

/**
 * AUTENTIKASI CUSTOMER
 * ====================
 * require_login(['customer']):
 * 1. Validasi session aktif
 * 2. Cek role = 'customer'
 * 3. Cross-check role dengan database (prevent session tampering)
 * 4. Return $auth array dengan user_id
 */
$auth = require_login(['customer']);
$customerId = (int) ($auth['user_id'] ?? 0);

/**
 * VALIDASI CUSTOMER_ID
 * ====================
 * Cast ke int, validasi >= 1.
 */
if ($customerId < 1) {
    json_error('UNAUTHORIZED', 'Sesi customer tidak valid', 401);
}

/**
 * DATABASE OPERATIONS
 * ===================
 */
try {

    /**
     * DATA REFRESH (CLEANUP) - SEBELUM QUERY UTAMA
     * ============================================
     * 1. expire_unpaid_bookings(): cleanup booking yang payment Expired
     *    - Update booking: payment Expired -> booking Cancelled
     *    - Release device slots (rental status -> Cancelled)
     *
     * 2. mark_overdue(): update rental status jadi Overdue
     *    - Cek rental dengan end_time < now DAN status Booked/Rented
     *    - Update status -> Overdue
     *
     * Jalankan SEBELUM query utama agar data yang dikembalikan up-to-date.
     * Ini memastikan status booking real-time dan akurat.
     */

    // 1. Expire unpaid bookings (cleanup pending payments)
    expire_unpaid_bookings($pdo);

    // 2. Mark overdue rentals (update status jadi Overdue)
    mark_overdue($pdo);

    /**
     * GET CUSTOMER BOOKINGS
     * =====================
     * get_customer_bookings() dari app/functions/bookings.php:
     *
     * QUERY LOGIC:
     * - SELECT booking.*, payment.*, rental.*, device.*
     * - FROM booking
     * - JOIN payment ON payment.booking_id = booking.booking_id
     * - JOIN rental ON rental.booking_id = booking.booking_id
     * - JOIN device ON device.device_id = rental.device_id
     * - WHERE booking.customer_id = :customerId
     * - ORDER BY booking.created_at DESC (terbaru dulu)
     *
     * RETURN STRUCTURE:
     * Array of booking objects, each with:
     * - booking_id, booking_code, created_at, fulfillment_status
     * - scheduled_at, payment_status, payment_method
     * - total_cost (rental_subtotal + shipping_cost)
     * - items: array of rental objects per device:
     *   - device_id, device_name, category
     *   - rental_status, start_time, end_time
     */
    $bookings = get_customer_bookings($pdo, $customerId);

    /**
     * SUCCESS RESPONSE
     * ================
     * Status 200 OK.
     * Return array bookings dengan items.
     */
    json_response([
        'success' => true,
        'data' => $bookings
    ]);

} catch (Throwable $e) {

    /**
     * ERROR HANDLING
     * ==============
     * Log error detail untuk debugging.
     * Return generic SERVER_ERROR ke client.
     */
    error_log('Customer Booking API Error: ' . $e->getMessage());
    json_error('SERVER_ERROR', 'Gagal mengambil riwayat booking', 500);
}