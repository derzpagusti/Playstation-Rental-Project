<?php
/**
 * @file delivery.php
 * @description Fungsi-fungsi untuk perhitungan logistik, biaya pengiriman, dan geocoding.
 *
 * Catatan: Kode asli dipertahankan 100%, hanya ditambahkan dokumentasi komentar inline.
 * @author NovaPS Team
 * @version 1.0.0
 */

declare(strict_types=1);

/* ========================================
   Konfigurasi Pengiriman (Delivery Configuration)
   ======================================== */

/**
 * Mengecek apakah fitur pengiriman sedang diaktifkan melalui variabel environment.
 *
 * @return bool True jika pengiriman diaktifkan.
 */
function shipping_enabled(): bool
{
    return filter_var(
        env('SHIPPING_ENABLED', false),
        FILTER_VALIDATE_BOOLEAN
    );
}

/**
 * Memvalidasi apakah koordinat latitude dan longitude berada dalam rentang yang sah.
 * Latitude: -90 s/d 90, Longitude: -180 s/d 180.
 *
 * @param mixed $latitude Nilai garis lintang.
 * @param mixed $longitude Nilai garis bujur.
 * @return bool True jika koordinat valid secara matematis dan geografis.
 */
function delivery_coordinates_valid(
    mixed $latitude,
    mixed $longitude
): bool {
    return
        (is_int($latitude) || is_float($latitude)) &&
        (is_int($longitude) || is_float($longitude)) &&
        is_finite((float) $latitude) &&
        is_finite((float) $longitude) &&
        $latitude >= -90 &&
        $latitude <= 90 &&
        $longitude >= -180 &&
        $longitude <= 180;
}

/**
 * Mengambil seluruh konfigurasi pengiriman dari file .env.
 * Melakukan validasi tipe data dan batasan nilai untuk setiap parameter.
 *
 * @return array Berisi latitude/longitude toko, tarif, kecepatan rata-rata, dll.
 * @throws RuntimeException Jika konfigurasi tidak lengkap atau tidak valid.
 */
function delivery_config(): array
{
    // Mengambil titik lokasi toko (latitude)
    $latitude = filter_var(
        env('STORE_LATITUDE', ''),
        FILTER_VALIDATE_FLOAT
    );

    // Mengambil titik lokasi toko (longitude)
    $longitude = filter_var(
        env('STORE_LONGITUDE', ''),
        FILTER_VALIDATE_FLOAT
    );

    // Mengambil tarif pengiriman per kilometer
    $rate = filter_var(
        env('SHIPPING_RATE_PER_KM', 5000),
        FILTER_VALIDATE_INT,
        [
            'options' => [
                'min_range' => 1
            ]
        ]
    );

    // Mengambil kecepatan rata-rata pengiriman (km/jam)
    $averageSpeed = filter_var(
        env('DELIVERY_AVERAGE_SPEED_KMH', 20),
        FILTER_VALIDATE_FLOAT
    );

    // Mengambil faktor koreksi jarak (karena Haversine adalah garis lurus)
    $distanceFactor = filter_var(
        env('DELIVERY_DISTANCE_FACTOR', 1.2),
        FILTER_VALIDATE_FLOAT
    );

    // Mengambil kelipatan pembulatan biaya (misal: 500 perak)
    $roundingStep = filter_var(
    env('SHIPPING_ROUNDING_STEP', 500),
    FILTER_VALIDATE_INT,
        [
            'options' => [
                'min_range' => 1,
                'max_range' => 10000
            ]
        ]
    );

    // Mengambil estimasi waktu persiapan unit (menit)
    $preparationMinutes = filter_var(
        env('DELIVERY_PREPARATION_MINUTES', 15),
        FILTER_VALIDATE_INT,
        [
            'options' => [
                'min_range' => 0,
                'max_range' => 1440
            ]
        ]
    );

    // Validasi menyeluruh terhadap semua parameter konfigurasi
    if (
        !delivery_coordinates_valid(
            $latitude,
            $longitude
        ) ||
        $rate === false ||
        $averageSpeed === false ||
        !is_finite($averageSpeed) ||
        $averageSpeed < 1 ||
        $averageSpeed > 150 ||
        $distanceFactor === false ||
        !is_finite($distanceFactor) ||
        $distanceFactor < 1.0 ||
        $distanceFactor > 3.0 ||
        $roundingStep === false ||
        $preparationMinutes === false
    ) {
        throw new RuntimeException(
            'Konfigurasi pengiriman tidak lengkap atau tidak valid'
        );
    }

    return [
        'store_latitude' => (float) $latitude,
        'store_longitude' => (float) $longitude,
        'rate_per_km' => $rate,
        'average_speed_kmh' => $averageSpeed,
        'distance_factor' => $distanceFactor,
        'rounding_step' => $roundingStep,
        'preparation_minutes' => $preparationMinutes
    ];
}


/* ========================================
   Perhitungan Jarak Haversine (Haversine Distance Calculation)
   ======================================== */

/**
 * Menghitung jarak garis lurus (orthodromic distance) antara dua titik koordinat
 * di permukaan bumi menggunakan formula Haversine.
 *
 * @param float $lat1 Latitude titik awal.
 * @param float $lon1 Longitude titik awal.
 * @param float $lat2 Latitude titik tujuan.
 * @param float $lon2 Longitude titik tujuan.
 * @return float Jarak dalam satuan meter.
 */
function haversine_distance_meters(float $lat1, float $lon1, float $lat2, float $lon2): float {

    // Pastikan koordinat yang diinput valid
    if (!delivery_coordinates_valid($lat1, $lon1) || !delivery_coordinates_valid($lat2, $lon2)) {
        throw new InvalidArgumentException('Koordinat pengiriman tidak valid');
    }

    // Radius rata-rata bumi dalam meter
    $earthRadius = 6371000.0;

    // Konversi derajat ke radian
    $deltaLat = deg2rad(
        $lat2 - $lat1
    );

    $deltaLon = deg2rad(
        $lon2 - $lon1
    );

    // Rumus inti Haversine
    $a =
        sin($deltaLat / 2) ** 2 +
        cos(deg2rad($lat1)) *
        cos(deg2rad($lat2)) *
        sin($deltaLon / 2) ** 2;

    // Batasan keamanan untuk menghindari error pada fungsi asin/sqrt
    $a = min(
        1.0,
        max(0.0, $a)
    );

    $c = 2 * asin(
        sqrt($a)
    );

    // Hasil akhir dalam meter
    return $earthRadius * $c;
}


/* ========================================
   Perhitungan Biaya Pengiriman (Shipping Cost Calculation)
   ======================================== */

/**
 * Menghitung biaya pengiriman berdasarkan jarak dan tarif per KM.
 * Hasil akhir dibulatkan ke atas sesuai dengan roundingStep yang dikonfigurasi.
 *
 * @param float $distanceMeters Jarak tempuh dalam meter.
 * @param int $ratePerKm Tarif per 1 KM.
 * @param int $roundingStep Langkah pembulatan (default: 500).
 * @return int Biaya pengiriman final yang sudah dibulatkan.
 */
function calculate_shipping_cost(
    float $distanceMeters,
    int $ratePerKm,
    int $roundingStep = 500
): int {
    // Validasi parameter perhitungan
    if (
        !is_finite($distanceMeters) ||
        $distanceMeters < 0 ||
        $ratePerKm < 1 ||
        $roundingStep < 1
    ) {
        throw new InvalidArgumentException(
            'Parameter perhitungan pengiriman tidak valid'
        );
    }

    // Hitung biaya mentah (proposional jarak).
    $rawCost =
        ($distanceMeters / 1000) * $ratePerKm;

    // Bulatkan ke atas ke kenaikan moneter yang dikonfigurasi (misal kelipatan 500).
    $cost =
        ceil($rawCost / $roundingStep) *
        $roundingStep;

    // Pastikan hasil tidak melebihi batas integer database
    if (
        !is_finite($cost) ||
        $cost > 2147483647
    ) {
        throw new RuntimeException(
            'Biaya pengiriman melebihi nilai yang didukung'
        );
    }

    return (int) $cost;
}

/* ========================================
   Estimasi Durasi Perjalanan (Estimated Travel Duration)
   ======================================== */

/**
 * Menghitung estimasi waktu perjalanan berdasarkan jarak dan kecepatan rata-rata.
 *
 * @param float $distanceMeters Jarak dalam meter.
 * @param float $averageSpeedKmh Kecepatan dalam KM/Jam.
 * @return int Durasi perjalanan dalam satuan detik.
 */
function estimate_delivery_duration(
    float $distanceMeters,
    float $averageSpeedKmh
): int {
    if (
        !is_finite($distanceMeters) ||
        !is_finite($averageSpeedKmh) ||
        $distanceMeters < 0 ||
        $averageSpeedKmh <= 0
    ) {
        throw new InvalidArgumentException(
            'Parameter durasi pengiriman tidak valid'
        );
    }

    // Konversi jarak ke KM
    $distanceKm = $distanceMeters / 1000;

    // Waktu dalam jam
    $durationHours =
        $distanceKm / $averageSpeedKmh;

    // Konversi ke detik dan bulatkan ke atas
    $durationSeconds = ceil(
        $durationHours * 3600
    );

    if ($durationSeconds > 2147483647) {
        throw new RuntimeException(
            'Durasi pengiriman melebihi nilai yang didukung'
        );
    }

    return (int) $durationSeconds;
}


/* ========================================
   Kutipan Pengiriman (Delivery Quote)
   ======================================== */

/**
 * Menghasilkan penawaran (quote) pengiriman lengkap mencakup biaya, jarak, dan estimasi waktu.
 * Menggunakan faktor koreksi jarak untuk menyesuaikan jarak garis lurus menjadi estimasi jarak jalan.
 *
 * @param float $latitude Latitude tujuan pelanggan.
 * @param float $longitude Longitude tujuan pelanggan.
 * @return array Data quote pengiriman lengkap.
 */
function get_delivery_quote(
    float $latitude,
    float $longitude
): array {
    if (!delivery_coordinates_valid(
        $latitude,
        $longitude
    )) {
        throw new InvalidArgumentException(
            'Koordinat pengiriman tidak valid'
        );
    }

    // Ambil konfigurasi sistem
    $config = delivery_config();

    // Hitung jarak garis lurus murni (Haversine).
    $straightLineDistance = haversine_distance_meters(
        $config['store_latitude'],
        $config['store_longitude'],
        $latitude,
        $longitude
    );

    // Terapkan faktor koreksi jarak (karena jalan raya tidak pernah lurus sempurna).
    $estimatedDistance =
        $straightLineDistance *
        $config['distance_factor'];

    // Hitung biaya kirim menggunakan jarak terkoreksi.
    $shippingCost = calculate_shipping_cost(
        $estimatedDistance,
        $config['rate_per_km'],
        $config['rounding_step']
    );

    // Estimasi durasi perjalanan menggunakan jarak terkoreksi.
    $durationSeconds = estimate_delivery_duration(
        $estimatedDistance,
        $config['average_speed_kmh']
    );

    // Konversi ke menit untuk kemudahan baca
    $travelMinutes = (int) ceil(
        $durationSeconds / 60
    );

    // Mengembalikan array hasil perhitungan komprehensif
    return [
        'delivery_latitude' => $latitude,
        'delivery_longitude' => $longitude,

        'store_latitude' => $config['store_latitude'],
        'store_longitude' => $config['store_longitude'],

        'distance_method' => 'haversine_corrected',

        'distance_factor' => $config['distance_factor'],

        'straight_line_distance_meters' =>
            (int) round($straightLineDistance),

        'straight_line_distance_km' =>
            round($straightLineDistance / 1000, 3),

        'distance_meters' =>
            (int) round($estimatedDistance),

        'distance_km' =>
            round($estimatedDistance / 1000, 3),

        'duration_seconds' => $durationSeconds,

        'travel_minutes' => $travelMinutes,

        'average_speed_kmh' => $config['average_speed_kmh'],

        'preparation_minutes' => $config['preparation_minutes'],

        // Estimasi kedatangan (waktu perjalanan + waktu persiapan)
        'estimated_arrival_minutes' =>
            $travelMinutes + $config['preparation_minutes'],

        'rate_per_km' => $config['rate_per_km'],

        'rounding_step' => $config['rounding_step'],

        'shipping_cost' => $shippingCost
    ];
}

/* ========================================
   Geoapify Reverse Geocoding
   ======================================== */

/**
 * Mengubah koordinat (lat, lon) menjadi alamat teks yang dapat dibaca manusia menggunakan API Geoapify.
 *
 * @param float $latitude Garis lintang.
 * @param float $longitude Garis bujur.
 * @return string|null Alamat yang diformat atau null jika gagal/tidak ditemukan.
 * @throws RuntimeException Jika API Key tidak ada atau cURL tidak aktif.
 */
function reverse_geocode_delivery(
    float $latitude,
    float $longitude
): ?string {
    if (!delivery_coordinates_valid(
        $latitude,
        $longitude
    )) {
        throw new InvalidArgumentException(
            'Koordinat pengiriman tidak valid'
        );
    }

    // Pastikan API Key sudah terpasang
    $apiKey = trim(
        (string) env('GEOAPIFY_API_KEY', '')
    );

    if ($apiKey === '') {
        throw new RuntimeException(
            'Geoapify API key tidak dikonfigurasi'
        );
    }

    // Pastikan extension cURL tersedia di PHP
    if (!function_exists('curl_init')) {
        throw new RuntimeException(
            'Extension PHP cURL diperlukan'
        );
    }

    // Bangun query string API
    $query = http_build_query([
        'lat' => $latitude,
        'lon' => $longitude,
        'lang' => 'id', // Bahasa Indonesia
        'limit' => 1,
        'format' => 'json',
        'apiKey' => $apiKey
    ], '', '&', PHP_QUERY_RFC3986);

    $url =
        'https://api.geoapify.com/v1/geocode/reverse?' .
        $query;

    $curl = curl_init($url);

    if ($curl === false) {
        throw new RuntimeException(
            'Tidak dapat menginisialisasi request geocoding'
        );
    }

    try {
        // Konfigurasi opsi cURL
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,

            CURLOPT_HTTPHEADER => [
                'Accept: application/json'
            ]
        ]);

        $response = curl_exec($curl);

        $statusCode = (int) curl_getinfo(
            $curl,
            CURLINFO_HTTP_CODE
        );

        // Cek error koneksi
        if ($response === false) {
            throw new RuntimeException(
                'Koneksi geocoding gagal: ' .
                curl_errno($curl)
            );
        }

        // Cek status HTTP (200 OK)
        if (
            $statusCode < 200 ||
            $statusCode >= 300
        ) {
            throw new RuntimeException(
                'Geoapify HTTP status: ' .
                $statusCode
            );
        }

        // Decode JSON respons
        $data = json_decode(
            $response,
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        $address =
            $data['results'][0]['formatted']
            ?? null;

        if (!is_string($address)) {
            return null;
        }

        $address = trim($address);

        // Batasi panjang alamat agar aman di database
        return $address !== ''
            ? mb_substr($address, 0, 1000)
            : null;

    } finally {
        // Tutup koneksi cURL
        curl_close($curl);
    }
}
