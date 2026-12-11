<?php
/**
 * @file unpaid-booking.php
 * @description Customer API - Unpaid Booking (Booking Belum Dibayar)
 *
 * Endpoint untuk customer login melihat booking yang masih menunggu pembayaran.
 * Menggunakan get_unpaid_booking() dari app/functions/bookings.php.
 *
 * METHOD: GET
 * AUTH: Customer session (require_login)
 * RESPONSE (200):
 * {
 *   "success": true,
 *   "data": {
 *     "booking_id": 123,
 *     "device_id": 1,
 *     "device_name": "PS5 Disc Edition",
 *     "start_date": "2025-01-15",
 *     "end_date": "2025-01-17",
 *     "duration_days": 2,
 *     "delivery_type": "pickup",
 *     "delivery_address": null,
 *     "delivery_lat": null,
 *     "delivery_lng": null,
 *     "shipping_cost": 0,
 *     "device_price": 150000,
 *     "total_price": 300000,
 *     "status": "Pending",
 *     "payment_proof_url": null,
 *     "payment_proof_uploaded_at": null,
 *     "created_at": "2025-01-10T10:00:00+07:00",
 *     "expires_at": "2025-01-11T10:00:00+07:00"
 *   }
 * }
 *
 * RESPONSE (200 - NO UNPAID BOOKING):
 * {
 *   "success": true,
 *   "data": null
 * }
 *
 * BUSINESS LOGIC:
 *
 * 1. AUTHENTICATION:
 *    - require_login(['customer']) -> validasi session customer
 *    - $customerId = (int) $auth['user_id']
 *
 * 2. GET UNPAID BOOKING:
 *    - get_unpaid_booking($pdo, $customerId) dari app/functions/bookings.php
 *    - Query: booking dengan status 'Pending' DAN payment_proof_url IS NULL
 *    - Urutkan: created_at DESC (terbaru dulu)
 *    - LIMIT 1 (hanya satu booking unpaid sekaligus per customer)
 *
 * 3. RESPONSE:
 *    - Jika ditemukan: return data booking
 *    - Jika tidak ditemukan: return { "success": true, "data": null }
 *
 * ERROR CODES:
 * - 401 UNAUTHORIZED
 * - 405 METHOD_NOT_ALLOWED (not GET)
 * - 500 SERVER_ERROR (db error)
 *
 * @author NovaPS Team
 * @version 1.0.0
 */

require_once __DIR__ . '/../../../app/functions/bookings.php';
require __DIR__ . '/../../../app/includes/bootstrap.php';

// =========================================
// AUTHORIZATION
// =========================================
$auth = require_login(['customer']);
$customerId = (int) ($auth['user_id'] ?? 0);

if ($customerId < 1) {
    json_error('UNAUTHORIZED', 'Sesi tidak valid', 401);
}

// =========================================
// METHOD CHECK
// =========================================
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    json_error('METHOD_NOT_ALLOWED', 'Gunakan GET', 405);
}

// =========================================
// GET UNPAID BOOKING
// =========================================
try {
    // get_unpaid_booking() dari app/functions/bookings.php
    // Mencari booking dengan status 'Pending' dan belum upload bukti bayar
    $booking = get_unpaid_booking($pdo, $customerId);

    json_response([
        'success' => true,
        'data' => $booking, // null jika tidak ada
    ]);

} catch (PDOException $e) {
    error_log('Unpaid Booking Error: ' . $e->getMessage());
    json_error('SERVER_ERROR', 'Gagal memuat booking belum bayar', 500);
}