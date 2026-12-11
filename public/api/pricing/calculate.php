<?php
/**
 * @file calculate.php
 * @description Public API - Price Calculation (Kalkulasi Harga Sewa)
 *
 * Endpoint publik untuk menghitung estimasi total biaya sewa PlayStation.
 * Digunakan di halaman booking untuk preview harga sebelum submit.
 *
 * METHOD: GET
 * AUTH: None (public)
 * QUERY PARAMS:
 * - device_id: int (wajib) - ID device yang akan disewa
 * - start_date: string (YYYY-MM-DD) (wajib) - Tanggal mulai sewa
 * - end_date: string (YYYY-MM-DD) (wajib) - Tanggal selesai sewa
 * - delivery_type: string (optional) - "pickup" | "delivery" (default: "pickup")
 * - lat: float (optional) - Latitude tujuan (wajib jika delivery)
 * - lng: float (optional) - Longitude tujuan (wajib jika delivery)
 *
 * RESPONSE (200):
 * {
 *   "success": true,
 *   "data": {
 *     "device_id": 1,
 *     "device_name": "PS5 Disc Edition",
 *     "start_date": "2025-01-15",
 *     "end_date": "2025-01-17",
 *     "duration_days": 2,
 *     "device_price_per_day": 150000,
 *     "device_subtotal": 300000,
 *     "delivery_type": "delivery",
 *     "delivery_address": "Jl. Sudirman No. 123, Jakarta",
 *     "delivery_lat": -6.2088,
 *     "delivery_lng": 106.8456,
 *     "distance_km": 5.2,
 *     "shipping_cost": 25000,
 *     "total_price": 325000,
 *     "estimated_delivery_hours": 2
 *   }
 * }
 *
 * BUSINESS LOGIC:
 *
 * 1. INPUT VALIDATION:
 *    - device_id: required, integer > 0
 *    - start_date: required, format YYYY-MM-DD, valid date
 *    - end_date: required, format YYYY-MM-DD, valid date
 *    - start_date >= today
 *    - end_date > start_date (minimal 1 hari)
 *    - delivery_type: "pickup" | "delivery" (default: "pickup")
 *    - Jika delivery: lat & lng required, valid coordinates
 *
 * 2. DEVICE PRICING:
 *    - get_device_pricing($pdo, $deviceId) dari app/functions/devices.php
 *    - Return: device_price_per_day, min_days, max_days
 *    - Validasi: duration_days >= min_days && duration_days <= max_days
 *
 * 3. DURATION CALCULATION:
 *    - duration_days = ceil((end_date - start_date) / 86400) + 1
 *    - Contoh: 15 Jan - 17 Jan = 3 hari
 *
 * 4. DEVICE SUBTOTAL:
 *    - device_subtotal = device_price_per_day * duration_days
 *
 * 5. DELIVERY COST (IF delivery_type = "delivery"):
 *    - get_delivery_quote($pdo, $deviceId, $lat, $lng, $start_date, $end_date)
 *    - Menggunakan Haversine formula dari app/functions/delivery.php
 *    - Return: distance_km, shipping_cost, estimated_delivery_hours
 *    - Jika di luar radius: shipping_cost = null, error
 *
 * 6. TOTAL PRICE:
 *    - total_price = device_subtotal + (shipping_cost ?? 0)
 *
 * 7. REVERSE GEOCODE (OPTIONAL):
 *    - reverse_geocode_delivery($pdo, $lat, $lng) untuk alamat readable
 *    - Jika gagal: address = "Koordinat tidak dikenali"
 *
 * ERROR CODES:
 * - 400 VALIDATION_ERROR (invalid params, date range, duration)
 * - 404 NOT_FOUND (device not found / tidak tersedia)
 * - 422 VALIDATION_ERROR (delivery out of radius)
 * - 500 SERVER_ERROR (db error, delivery config missing)
 *
 * @author NovaPS Team
 * @version 1.0.0
 */

require_once __DIR__ . '/../../../app/functions/devices.php';
require_once __DIR__ . '/../../../app/functions/delivery.php';
require __DIR__ . '/../../../app/includes/bootstrap.php';

// =========================================
// CACHING
// =========================================
// Public API, cache 5 menit untuk performa kalkulasi
header('Cache-Control: public, max-age=300');

// =========================================
// INPUT VALIDATION
// =========================================
$deviceId = isset($_GET['device_id'])
    ? (int) $_GET['device_id']
    : 0;

$startDateStr = trim($_GET['start_date'] ?? '');
$endDateStr = trim($_GET['end_date'] ?? '');
$deliveryType = $_GET['delivery_type'] ?? 'pickup';

// Validasi device_id
if ($deviceId < 1) {
    json_error('VALIDATION_ERROR', 'Device ID wajib diisi', 400);
}

// Validasi format tanggal (YYYY-MM-DD)
$dateRegex = '/^\d{4}-\d{2}-\d{2}$/';

if (!preg_match($dateRegex, $startDateStr)) {
    json_error('VALIDATION_ERROR', 'Format start_date harus YYYY-MM-DD', 400);
}

if (!preg_match($dateRegex, $endDateStr)) {
    json_error('VALIDATION_ERROR', 'Format end_date harus YYYY-MM-DD', 400);
}

// Parse tanggal
$startDate = DateTime::createFromFormat('Y-m-d', $startDateStr);
$endDate = DateTime::createFromFormat('Y-m-d', $endDateStr);

if (!$startDate || !$endDate) {
    json_error('VALIDATION_ERROR', 'Tanggal tidak valid', 400);
}

// Normalisasi ke 00:00:00 untuk perhitungan
$startDate->setTime(0, 0, 0);
$endDate->setTime(0, 0, 0);

// Validasi start_date >= today
$today = new DateTime('today');
if ($startDate < $today) {
    json_error('VALIDATION_ERROR', 'Tanggal mulai tidak boleh di masa lalu', 400);
}

// Validasi end_date > start_date (minimal 1 hari)
if ($endDate <= $startDate) {
    json_error('VALIDATION_ERROR', 'Tanggal selesai harus setelah tanggal mulai', 400);
}

// Validasi delivery_type
if (!in_array($deliveryType, ['pickup', 'delivery'], true)) {
    json_error('VALIDATION_ERROR', 'Jenis pengiriman tidak valid', 400);
}

// =========================================
// GET DEVICE PRICING
// =========================================
try {
    // get_device_pricing() dari app/functions/devices.php
    // Return: device_price_per_day, min_days, max_days
    $pricing = get_device_pricing($pdo, $deviceId);

    if ($pricing === null) {
        json_error('NOT_FOUND', 'Device tidak ditemukan', 404);
    }

    $devicePricePerDay = (int) $pricing['device_price_per_day'];
    $minDays = (int) $pricing['min_days'];
    $maxDays = (int) $pricing['max_days'];

    // Hitung durasi hari
    $diff = $startDate->diff($endDate);
    $durationDays = $diff->days + 1; // +1 karena inclusive

    // Validasi durasi dalam range min/max
    if ($durationDays < $minDays) {
        json_error('VALIDATION_ERROR', "Minimal sewa {$minDays} hari", 400);
    }

    if ($durationDays > $maxDays) {
        json_error('VALIDATION_ERROR', "Maksimal sewa {$maxDays} hari", 400);
    }

    // Device subtotal
    $deviceSubtotal = $devicePricePerDay * $durationDays;

} catch (PDOException $e) {
    error_log('Pricing Device Error: ' . $e->getMessage());
    json_error('SERVER_ERROR', 'Gagal memuat harga device', 500);
}

// =========================================
// DELIVERY COST CALCULATION
// =========================================
$deliveryAddress = null;
$deliveryLat = null;
$deliveryLng = null;
$distanceKm = null;
$shippingCost = 0;
$estimatedDeliveryHours = null;

if ($deliveryType === 'delivery') {
    // Validasi koordinat wajib untuk delivery
    $lat = isset($_GET['lat']) ? (float) $_GET['lat'] : null;
    $lng = isset($_GET['lng']) ? (float) $_GET['lng'] : null;

    if ($lat === null || $lng === null) {
        json_error('VALIDATION_ERROR', 'Koordinat (lat, lng) wajib untuk delivery', 400);
    }

    // Validasi range koordinat
    if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
        json_error('VALIDATION_ERROR', 'Koordinat tidak valid', 400);
    }

    $deliveryLat = $lat;
    $deliveryLng = $lng;

    try {
        // get_delivery_quote() dari app/functions/delivery.php
        // Menggunakan Haversine formula + OSRM routing
        $quote = get_delivery_quote(
            $pdo,
            $deviceId,
            $lat,
            $lng,
            $startDateStr,
            $endDateStr
        );

        if ($quote === null) {
            // Di luar radius pengiriman
            json_error('VALIDATION_ERROR', 'Lokasi di luar jangkauan pengiriman', 422);
        }

        $distanceKm = $quote['distance_km'];
        $shippingCost = (int) $quote['shipping_cost'];
        $estimatedDeliveryHours = $quote['estimated_delivery_hours'];

        // Reverse geocode untuk alamat readable (optional)
        try {
            $addressResult = reverse_geocode_delivery($pdo, $lat, $lng);
            if ($addressResult && !empty($addressResult['formatted_address'])) {
                $deliveryAddress = $addressResult['formatted_address'];
            }
        } catch (Throwable $e) {
            // Reverse geocode gagal tidak menghentikan kalkulasi
            error_log('Reverse Geocode Error: ' . $e->getMessage());
            $deliveryAddress = 'Koordinat tidak dikenali';
        }

    } catch (PDOException $e) {
        error_log('Delivery Quote Error: ' . $e->getMessage());
        json_error('SERVER_ERROR', 'Gagal menghitung biaya pengiriman', 500);
    }
}

// =========================================
// TOTAL PRICE
// =========================================
$totalPrice = $deviceSubtotal + $shippingCost;

// =========================================
// RESPONSE
// =========================================
json_response([
    'success' => true,
    'data' => [
        'device_id' => $deviceId,
        'device_name' => $pricing['device_name'] ?? 'Unknown Device',
        'start_date' => $startDateStr,
        'end_date' => $endDateStr,
        'duration_days' => $durationDays,
        'device_price_per_day' => $devicePricePerDay,
        'device_subtotal' => $deviceSubtotal,
        'delivery_type' => $deliveryType,
        'delivery_address' => $deliveryAddress,
        'delivery_lat' => $deliveryLat,
        'delivery_lng' => $deliveryLng,
        'distance_km' => $distanceKm,
        'shipping_cost' => $shippingCost,
        'total_price' => $totalPrice,
        'estimated_delivery_hours' => $estimatedDeliveryHours,
    ]
]);