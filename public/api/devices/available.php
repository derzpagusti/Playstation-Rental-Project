<?php
/**
 * @file available.php
 * @description Public API - Available Devices (Cek Ketersediaan Device)
 *
 * Endpoint untuk mengecek device mana yang tersedia untuk disewa
 * pada rentang waktu tertentu (start_time + duration_days).
 * Digunakan oleh customer saat browsing/booking.
 *
 * METHOD: GET
 * AUTH: None (public)
 * CONTENT-TYPE: application/json
 *
 * QUERY PARAMETERS:
 * - start_time: "2024-01-20T10:00:00" (wajib, format WIB ISO 8601 no timezone)
 * - duration_days: 3 (wajib, integer 1-7)
 * - category: "PS5" | "PS4" (optional, filter kategori)
 *
 * RESPONSE (200):
 * {
 *   "success": true,
 *   "data": [
 *     {
 *       "device_id": 1,
 *       "device_name": "PS5 Disc Edition",
 *       "category": "PS5",
 *       "price_per_day": 150000,
 *       "status": "Available",
 *       "image_url": "https://...",
 *       "description": "..."
 *     }
 *   ],
 *   "meta": {
 *     "start_time": "2024-01-20T10:00:00+07:00",
 *     "end_time": "2024-01-23T10:00:00+07:00",
 *     "duration_days": 3,
 *     "duration_hours": 72,
 *     "total": 5
 *   }
 * }
 *
 * BUSINESS LOGIC:
 *
 * 1. NO AUTH REQUIRED:
 *    - Public endpoint (customer browsing before login)
 *
 * 2. INPUT VALIDATION:
 *    - start_time: wajib, format YYYY-MM-DDTHH:MM:SS (WIB, no timezone offset)
 *    - duration_days: wajib, integer 1-7
 *    - category: optional, hanya 'PS3' atau 'PS4' (legacy, seharusnya PS5/PS4/PS3)
 *    - REJECT duration_hours (legacy field)
 *
 * 3. TIME VALIDATION (CONSISTENT WITH create.php):
 *    - Timezone: Asia/Jakarta (WIB)
 *    - Tolerance: ±5 menit dari now
 *    - Jika start_time < now - 5min -> 422 (terlalu di masa lalu)
 *    - Jika start_time > now + 5min -> pre-order (validate via validate_scheduled_at)
 *    - validate_scheduled_at() juga cek max advance booking (env BOOKING_MAX_ADVANCE_DAYS)
 *
 * 4. AVAILABILITY CHECK:
 *    - get_available_devices() dari app/functions/devices.php
 *    - Filter:
 *      a. Device status = 'Available'
 *      b. Tidak ada rental overlap di [start_time, end_time)
 *         - rental.start_time < query_end AND rental.end_time > query_start
 *         - rental status IN ('Booked', 'Rented', 'Overdue')
 *         - payment status NOT IN ('Expired', 'Cancelled', 'Rejected')
 *    - Optional category filter
 *
 * 5. CACHING:
 *    - header('Cache-Control: no-store')
 *    - Ketersediaan real-time, jangan cache
 *
 * ERROR CODES:
 * - 405 METHOD_NOT_ALLOWED
 * - 422 VALIDATION_ERROR (invalid format, duration, category)
 * - 500 SERVER_ERROR (PDO error)
 *
 * @author NovaPS Team
 * @version 1.0.0
 */

declare(strict_types=1);

/**
 * BOOTSTRAP & FUNCTIONS
 * =====================
 * Memuat:
 * - bootstrap.php: Database ($pdo), helpers (json_response, json_error)
 * - functions/devices.php: get_available_devices()
 * - functions/bookings.php: validate_scheduled_at() (untuk pre-order validation)
 */
require __DIR__ . '/../../../app/includes/bootstrap.php';
require_once __DIR__ . '/../../../app/functions/devices.php';

/**
 * CACHE CONTROL HEADER
 * ====================
 * no-store: ketersediaan device real-time, jangan cache browser/CDN.
 * Data bisa berubah setiap detik (booking baru, cancel, return).
 */
header('Cache-Control: no-store');

/**
 * VALIDASI HTTP METHOD
 * ====================
 * Hanya GET allowed untuk device availability.
 */
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    json_error('METHOD_NOT_ALLOWED', 'Gunakan method GET', 405);
}

/**
 * LEGACY FIELD REJECTION
 * ======================
 * duration_hours: deprecated, sistem pakai duration_days.
 * Return error eksplisit agar frontend update.
 */
if (array_key_exists('duration_hours', $_GET)) {
    json_error('VALIDATION_ERROR', 'Gunakan duration_days untuk durasi sewa harian', 422);
}

/**
 * VALIDASI START_TIME (WAJIB)
 * ===========================
 * Format: YYYY-MM-DDTHH:MM:SS (ISO 8601 tanpa timezone offset)
 * Timezone asumsi: WIB (Asia/Jakarta)
 *
 * CONTOH: "2024-01-20T10:00:00"
 */
$rawStartTime = $_GET['start_time'] ?? null;

if (!is_string($rawStartTime)) {
    json_error('VALIDATION_ERROR', 'start_time wajib diisi berupa teks', 422);
}

/**
 * PARSE & VALIDASI FORMAT START_TIME
 * ==================================
 * DateTimeImmutable::createFromFormat dengan format '!Y-m-d\TH:i:s'
 * - '!' = reset timezone ke UTC, lalu kita set timezone WIB manual
 * - Format ketat: tidak boleh ada timezone offset (Z, +07:00, dll)
 *
 * Validasi round-trip: format hasil parse harus sama dengan input.
 * Mencegah input seperti "2024-01-20T10:00" (tanpa detik) atau "2024-13-20..." (bulan invalid).
 */
$timeZone = new DateTimeZone('Asia/Jakarta');

$startTime = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s', $rawStartTime, $timeZone);

if ($startTime === false || $startTime->format('Y-m-d\TH:i:s') !== $rawStartTime) {
    json_error('VALIDATION_ERROR', 'Format start_time harus YYYY-MM-DDTHH:MM:SS dalam WIB', 422);
}

/**
 * TIME TOLERANCE VALIDATION (KONSISTEN DENGAN create.php)
 * =======================================================
 * Toleransi ±5 menit dari waktu sekarang (now).
 * Alasan: clock drift antara client & server, network latency.
 *
 * - Jika start_time < now - 5 min -> 422 (terlalu di masa lalu, bukan instant booking)
 * - Jika start_time > now + 5 min -> pre-order (validasi via validate_scheduled_at)
 * - Jika dalam range ±5 min -> instant booking ("Rent Now")
 */
$now = new DateTimeImmutable('now', $timeZone);

$earlierStart = $now->modify('-5 minutes');
$laterStart = $now->modify('+5 minutes');

if ($startTime < $earlierStart) {
    json_error('VALIDATION_ERROR', 'Waktu mulai tidak boleh lebih dari 5 menit di masa lalu', 422);
}

/**
 * PRE-ORDER VALIDATION
 * ====================
 * Jika start_time > now + 5 min -> dianggap pre-order.
 * Panggil validate_scheduled_at() untuk validasi tambahan:
 * - Tidak melebihi max advance booking days (env BOOKING_MAX_ADVANCE_DAYS, default 30 hari)
 * - Format valid (sudah divalidasi di atas)
 *
 * Catatan: validate_scheduled_at() return DateTimeImmutable atau throw/error.
 * Kita tidak pakai return value karena $startTime sudah valid.
 */
if ($startTime > $laterStart) {
    validate_scheduled_at($rawStartTime);
}

/**
 * VALIDASI DURATION_DAYS (WAJIB)
 * ==============================
 * Integer 1-7 hari (max 7 hari per rental).
 * filter_var dengan FILTER_VALIDATE_INT + min_range=1, max_range=7.
 */
$rawDuration = $_GET['duration_days'] ?? null;

$durationDays = is_string($rawDuration)
    ? filter_var($rawDuration, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 7]])
    : false;

if ($durationDays === false) {
    json_error('VALIDATION_ERROR', 'duration_days harus berupa bilangan bulat antara 1 sampai 7', 422);
}

/**
 * VALIDASI CATEGORY (OPTIONAL)
 * ============================
 * Filter kategori device.
 * Allowed: 'PS3', 'PS4' (legacy values, seharusnya include 'PS5')
 * Catatan: frontend mungkin kirim 'PS5' tapi backend hanya cek PS3/PS4.
 * Perlu update jika menambah kategori baru.
 */
$category = $_GET['category'] ?? null;

if ($category !== null && (!is_string($category) || !in_array($category, ['PS3', 'PS4'], true))) {
    json_error('VALIDATION_ERROR', 'category harus PS3 atau PS4', 422);
}

/**
 * CALCULATE END TIME
 * ==================
 * duration_hours = duration_days * 24 (konversi ke jam untuk query DB)
 * endTime = startTime + durationHours hours
 */
$durationHours = $durationDays * 24;
$endTime = $startTime->modify("+{$durationHours} hours");

/**
 * GET AVAILABLE DEVICES & RESPONSE
 * ================================
 */
try {

    /**
     * GET AVAILABLE DEVICES
     * =====================
     * get_available_devices() dari app/functions/devices.php:
     *
     * PARAMETERS:
     * - $pdo: database connection
     * - $startTime: DateTimeImmutable (start rental)
     * - $endTime: DateTimeImmutable (end rental)
     * - $category: string|null (filter kategori, optional)
     *
     * LOGIC:
     * 1. Base query: device WHERE status = 'Available'
     * 2. Exclude device yang punya rental overlap di [startTime, endTime):
     *    - rental.start_time < endTime AND rental.end_time > startTime
     *    - rental.rental_status IN ('Booked', 'Rented', 'Overdue')
     *    - payment.payment_status NOT IN ('Expired', 'Cancelled', 'Rejected')
     * 3. Optional category filter
     * 4. ORDER BY category, device_name
     *
     * RETURN: array of device objects (hanya yang benar-benar available)
     */
    $devices = get_available_devices($pdo, $startTime, $endTime, $category);

    /**
     * SUCCESS RESPONSE
     * ================
     * Status 200 OK.
     * data: array devices yang available
     * meta: info query untuk debugging/frontend (start_time, end_time, duration, total)
     *
     * Format timestamp di meta: ISO 8601 dengan timezone offset (P)
     * Contoh: 2024-01-20T10:00:00+07:00
     */
    json_response([
        'success' => true,
        'data' => $devices,
        'meta' => [
            'start_time' => $startTime->format('Y-m-d\TH:i:sP'),
            'end_time' => $endTime->format('Y-m-d\TH:i:sP'),
            'duration_days' => $durationDays,
            'duration_hours' => $durationHours,
            'total' => count($devices),
        ],
    ]);

} catch (PDOException $e) {

    /**
     * ERROR HANDLING
     * ==============
     * Log error detail untuk debugging.
     * Return generic SERVER_ERROR ke client.
     */
    error_log('Device Availability API Error: ' . $e->getMessage());
    json_error('SERVER_ERROR', 'Ketersediaan device gagal diambil', 500);
}