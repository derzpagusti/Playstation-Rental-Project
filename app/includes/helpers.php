<?php
declare(strict_types=1);

/**
 * Helper Utility Functions untuk NovaPS
 *
 * Berisi fungsi-fungsi utilitas yang digunakan di berbagai bagian aplikasi:
 * - Parsing JSON request body
 * - Normalisasi nomor telepon Indonesia
 * - Validasi jadwal rental (pre-order)
 * - Locking perangkat untuk transaksi (SELECT FOR UPDATE)
 * - Pengecekan status perangkat (held/overdue)
 * - Validasi ketersediaan slot waktu
 * - Penandaan rental overdue otomatis
 * - Build timeline status rental
 * - Expiry booking unpaid
 * - Perhitungan denda keterlambatan
 * - Validasi blokir order pelanggan
 * - Helper WhatsApp admin
 */

/**
 * Membaca dan mem-parsing JSON request body dari php://input
 *
 * Digunakan pada endpoint API yang menerima JSON payload.
 * Validasi: body harus berupa JSON object/array valid.
 *
 * @return array Data JSON yang sudah di-decode
 * @throws Exit via json_error() jika format tidak valid (400 Bad Request)
 */
function read_json_body(): array
{
    // 1. Membaca raw input stream dari PHP (POST/PUT body)
    $raw = file_get_contents('php://input');

    // 2. Decode JSON ke array asosiatif (true = associative array)
    $data = json_decode($raw, true);

    // 3. Validasi hasil decode: harus berupa array
    // Jika bukan array (misal: null, string, number), tolak request
    if (!is_array($data)) {
        json_error('BAD_REQUEST', 'Format request tidak valid. Body harus berupa JSON', 400);
    }

    return $data;
}

/**
 * Normalisasi nomor telepon Indonesia ke format lokal (08xx)
 *
 * Menerima berbagai format input (628xx, +628xx, 08xx, 8xx) dan
 * mengonversinya ke format standar Indonesia dimulai dengan '08'.
 *
 * @param string $phone Nomor telepon mentah dari input user
 * @return string Nomor terformat (contoh: "081234567890")
 */
function normalize_phone(string $phone): string
{
    // 1. Hapus semua karakter non-digit (spasi, tanda hubung, kurung, +)
    $cleaned = preg_replace('/\D+/', '', $phone);

    // 2. Jika sudah pakai kode negara 62, konversi ke format lokal 08
    // Contoh: 628123456789 -> 081234567890
    if (str_starts_with($cleaned, '62')) {
        $cleaned = '0' . substr($cleaned, 2);
    }

    return $cleaned;
}

/**
 * Validasi dan parsing jadwal rental (scheduled_at) untuk pre-order
 *
 * Aturan validasi:
 * - Null = rental sekarang (walk-in), tidak perlu validasi lanjut
 * - Format wajib: YYYY-MM-DDTHH:MM:SS (ISO 8601 tanpa timezone, diasumsikan WIB)
 * - Rentang: besok hingga maksimal 30 hari ke depan
 * - Jam operasional: 10:00 - 22:00 WIB
 * - Interval: kelipatan 30 menit (menit 00 atau 30), detik harus 00
 *
 * @param mixed $value Nilai scheduled_at dari request (string|null)
 * @return DateTimeImmutable|null Objek waktu terjadwal, atau null untuk "sekarang"
 * @throws Exit via json_error() jika validasi gagal (422 Unprocessable Entity)
 */
function validate_scheduled_at(mixed $value): ?DateTimeImmutable
{
    // Null berarti Rent Now (walk-in), langsung kembalikan null
    if ($value === null) {
        return null;
    }

    // Validasi tipe data harus string
    if (!is_string($value)) {
        json_error('VALIDATION_ERROR', 'Jadwal rental harus berupa teks', 422);
    }

    // Zona waktu aplikasi: Asia/Jakarta (WIB)
    $timezone = new DateTimeZone('Asia/Jakarta');

    // Parsing format ketat: Y-m-d\TH:i:s (contoh: 2025-12-25T14:30:00)
    // '!' di depan mencegak default ke waktu sekarang jika bagian tidak lengkap
    $scheduledAt = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s', $value, $timezone);

    // Validasi parsing berhasil DAN format round-trip cocok (menolak overflow seperti 2025-02-30)
    if ($scheduledAt === false || $scheduledAt->format('Y-m-d\TH:i:s') !== $value) {
        json_error('INVALID_SCHEDULE', 'Format jadwal harus YYYY-MM-DDTHH:MM:SS dalam WIB', 422);
    }

    // Waktu sekarang di WIB untuk perbandingan batas
    $now = new DateTimeImmutable('now', $timezone);

    // Batas minimum: besok pukul 00:00:00
    $minimumDate = $now->modify('tomorrow')->setTime(0, 0, 0);

    // Batas maksimum: 30 hari ke depan pukul 23:59:59
    $maximumDate = $now->modify('+30 days')->setTime(23, 59, 59);

    // Validasi rentang tanggal
    if ($scheduledAt < $minimumDate || $scheduledAt > $maximumDate) {
        json_error('INVALID_SCHEDULE', 'Pre-order hanya dapat dilakukan mulai besok hingga 30 hari ke depan', 422);
    }

    // Ekstrak komponen jam, menit, detik untuk validasi jam operasional
    $hour = (int) $scheduledAt->format('H');
    $minute = (int) $scheduledAt->format('i');
    $second = (int) $scheduledAt->format('s');

    // Validasi jam operasional & interval 30 menit:
    // - Jam 10-21: menit 00 atau 30, detik 00
    // - Jam 22: hanya 22:00:00 (menit 00, detik 00)
    // - Di luar jam 10-22: ditolak
    if ($hour < 10 || $hour > 22 || ($hour === 22 && $minute !== 0) || !in_array($minute, [0, 30], true) || $second !== 0) {
        json_error('INVALID_DELIVERY_TIME', 'Pilih jadwal pengiriman antara pukul 10.00 dan 22.00 WIB dengan interval 30 menit', 422);
    }

    return $scheduledAt;
}

/**
 * Lock device row untuk transaksi (SELECT ... FOR UPDATE)
 *
 * Menggunakan row-level lock PostgreSQL untuk mencegah race condition
 * saat memeriksa dan memperbarui status perangkat dalam transaksi.
 * Harus dipanggil di dalam transaksi database (BEGIN/COMMIT).
 *
 * @param PDO $pdo Koneksi database aktif (harus dalam transaksi)
 * @param int $deviceId ID perangkat yang akan di-lock
 * @return array|false Data perangkat (device_id, price_per_day, status) atau false jika tidak ditemukan
 */
function lock_device(PDO $pdo, int $deviceId): array|false
{
    // Query dengan FOR UPDATE: mengunci baris sampai transaksi selesai
    $query = $pdo->prepare(
        "SELECT device_id, price_per_day, status
         FROM device
         WHERE device_id = :device_id
         FOR UPDATE"
    );

    $query->execute([
        'device_id' => $deviceId
    ]);

    // fetch() mengembalikan array atau false jika tidak ada baris
    return $query->fetch();
}

/**
 * Cek apakah perangkat sedang dipegang (overdue atau rental melewati end_time)
 *
 * Digunakan untuk mencegah booking baru pada perangkat yang seharusnya
 * sudah dikembalikan tapi belum (overdue) atau rental yang sudah lewat
 * waktu pengembalian tapi status masih 'Rented'.
 *
 * @param PDO $pdo Koneksi database
 * @param int $deviceId ID perangkat yang dicek
 * @return bool True jika perangkat dipegang (overdue/late return), false jika bebas
 */
function device_is_held(PDO $pdo, int $deviceId): bool
{
    // Subquery EXISTS: lebih efisien daripada COUNT(*)
    // Cek v_rental (view rental dengan join booking/payment)
    $stmt = $pdo->prepare(
        "SELECT EXISTS (
            SELECT 1
            FROM v_rental
            WHERE device_id = :device_id
              AND (
                  rental_status = 'Overdue'
                  OR (
                      rental_status = 'Rented'
                      AND end_time < NOW()
                  )
              )
        )"
    );

    $stmt->execute([
        'device_id' => $deviceId
    ]);

    // fetchColumn() mengembalikan nilai kolom pertama (true/false dari EXISTS)
    return (bool)$stmt->fetchColumn();
}

/**
 * Cek ketersediaan slot waktu untuk perangkat pada rentang tertentu
 *
 * Validasi kompleks mempertimbangkan:
 * - Rental status: Booked, Rented, Overdue
 * - Payment status: Pending, AwaitingVerification, Paid (dengan cek expiry)
 * - Fulfillment status: Shipped, Confirmed (dengan scheduled_at)
 * - Overlap interval waktu: [start_time, end_time) tumpang tindih dengan range request
 *
 * @param PDO $pdo Koneksi database
 * @param int $deviceId ID perangkat
 * @param string $startDb Waktu mulai format DB (Y-m-d H:i:sP)
 * @param string $endDb Waktu akhir format DB (Y-m-d H:i:sP)
 * @return bool True jika slot bebas (tidak ada konflik), false jika bentrok
 */
function slot_is_free(PDO $pdo, int $deviceId, string $startDb, string $endDb): bool
{
    // Query NOT EXISTS: true jika TIDAK ada rental yang konflik
    $stmt = $pdo->prepare(
        "SELECT NOT EXISTS (
            SELECT 1
            FROM v_rental r

            JOIN booking b
                ON b.booking_id = r.booking_id

            JOIN payment p
                ON p.booking_id = b.booking_id

            WHERE r.device_id = :device_id

              AND b.fulfillment_status <> 'Cancelled'

              AND r.rental_status IN (
                  'Booked',
                  'Rented',
                  'Overdue'
              )

              AND p.payment_status IN (
                  'Pending',
                  'AwaitingVerification',
                  'Paid'
              )

              AND (
                  p.payment_status <> 'Pending'
                  OR p.payment_expires_at IS NULL
                  OR p.payment_expires_at >
                     statement_timestamp()
              )

              AND (

                  -- Device currently being delivered.
                  (
                      b.fulfillment_status = 'Shipped'
                      AND p.payment_status = 'Paid'
                  )

                  OR

                  -- Confirmed pre-order with delayed delivery.
                  (
                      r.rental_status = 'Booked'
                      AND b.fulfillment_status = 'Confirmed'
                      AND p.payment_status = 'Paid'
                      AND b.scheduled_at IS NOT NULL
                      AND b.scheduled_at <
                          statement_timestamp()
                  )

                  OR

                  -- Device has not been returned.
                  r.rental_status = 'Overdue'

                  OR

                  (
                      r.rental_status = 'Rented'
                      AND r.end_time <
                          statement_timestamp()
                  )

                  OR

                  -- Normal rental interval overlap.
                  (
                      r.start_time <
                          CAST(:end_db AS TIMESTAMPTZ)

                      AND r.end_time >
                          CAST(:start_db AS TIMESTAMPTZ)
                  )
              )
        )"
    );

    $stmt->execute([
        'device_id' => $deviceId,
        'start_db' => $startDb,
        'end_db' => $endDb
    ]);

    // fetchColumn mengembalikan boolean dari NOT EXISTS
    // Normalisasi ke boolean PHP (PostgreSQL bisa kembalikan 't'/'f' atau 1/0)
    return in_array(
        $stmt->fetchColumn(),
        [true, 1, '1', 't', 'true'],
        true
    );
}

/**
 * Tandai rental yang melewati batas waktu sebagai Overdue (batch update)
 *
 * Dijalankan oleh cron job atau trigger manual.
 * Mengupdate rental dengan status 'Rented' yang sudah lewat
 * (start_time + duration_hours < NOW()).
 *
 * @param PDO $pdo Koneksi database
 * @return void
 */
function mark_overdue(PDO $pdo): void
{
    // UPDATE dengan ekspresi interval PostgreSQL
    // duration_hours disimpan sebagai integer jam
    $pdo->exec(
        "UPDATE rental
         SET rental_status = 'Overdue',
             overdue_at = NOW()
         WHERE rental_status = 'Rented'
           AND (
               start_time + duration_hours * INTERVAL '1 hour') < NOW()"
    );
}

/**
 * Bangun timeline status rental dari row database
 *
 * Membuat array berurutan chronologis berdasarkan timestamp:
 * Booked -> Rented -> Overdue (jika ada) -> Returned (jika ada)
 *
 * @param array $row Row dari v_rental dengan kolom created_at, rented_at, overdue_at, returned_at
 * @return array Timeline: [['status' => string, 'at' => string], ...]
 */
function build_timeline(array $row): array
{
    // Mulai selalu dari status Booked saat booking dibuat
    $timeline = [
        [
            'status' => 'Booked',
            'at' => $row['created_at']
        ]
    ];

    // Tambahkan Rented jika sudah diambil/diserahkan
    if ($row['rented_at'] !== null) {
        $timeline[] = [
            'status' => 'Rented',
            'at' => $row['rented_at']
        ];
    }

    // Tambahkan Overdue jika terlambat dikembalikan
    if ($row['overdue_at'] !== null) {
        $timeline[] = [
            'status' => 'Overdue',
            'at' => $row['overdue_at']
        ];
    }

    // Tambahkan Returned jika sudah dikembalikan
    if ($row['returned_at'] !== null) {
        $timeline[] = [
            'status' => 'Returned',
            'at' => $row['returned_at']
        ];
    }

    return $timeline;
}

/**
 * Expire booking yang pembayarannya pending melewati batas waktu (batch)
 *
 * Logika transaksional (CTE bertingkat):
 * 1. expired: Update payment Pending -> Expired, set refund_status
 * 2. cancelled_rentals: Update rental Booked -> Cancelled untuk booking expired
 * 3. Final: Update booking fulfillment_status -> Cancelled
 *
 * @param PDO $pdo Koneksi database
 * @return void
 */
function expire_unpaid_bookings(PDO $pdo): void
{
    $pdo->exec(
        "WITH expired AS (
            UPDATE payment
            SET payment_status = 'Expired',
                refund_status = CASE
                    WHEN payment_method = 'QRIS'
                        THEN 'UnderReview'
                    ELSE 'NotRequired'
                END
            WHERE payment_status = 'Pending'
              AND payment_expires_at IS NOT NULL
              AND payment_expires_at <= statement_timestamp()
            RETURNING booking_id
        ),
        cancelled_rentals AS (
            UPDATE rental
            SET rental_status = 'Cancelled'
            WHERE booking_id IN (
                SELECT booking_id FROM expired
            )
              AND rental_status = 'Booked'
            RETURNING booking_id
        )
        UPDATE booking
        SET fulfillment_status = 'Cancelled',
            cancel_reason = 'Payment time expired',
            cancelled_at = statement_timestamp()
        WHERE booking_id IN (
            SELECT booking_id FROM expired
        )
          AND fulfillment_status = 'Pending'"
    );
}

/**
 * Hitung denda keterlambatan per jam penuh
 *
 * Aturan: Rp 10.000 per jam penuh keterlambatan.
 * Pembulatan ke bawah (floor) menggunakan intdiv.
 *
 * @param string $endTime Waktu seharusnya dikembalikan (dari DB)
 * @param string|null $returnedAt Waktu aktual dikembalikan (null = sekarang)
 * @param DateTimeImmutable|null $now Override waktu sekarang (untuk testing)
 * @return int Total denda dalam rupiah
 */
function calculate_late_fee(string $endTime, ?string $returnedAt = null, ?DateTimeImmutable $now = null): int
{
    // Deadline pengembalian dari database
    $deadline = new DateTimeImmutable($endTime);

    // Waktu aktual: returnedAt jika ada, atau $now (default: sekarang)
    $actualTime = $returnedAt !== null
        ? new DateTimeImmutable($returnedAt)
        : ($now ?? new DateTimeImmutable('now'));

    // Selisih detik (tidak negatif, min 0)
    $lateSeconds = max(
        0,
        $actualTime->getTimestamp() - $deadline->getTimestamp()
    );

    // Denda hanya berlaku untuk setiap jam penuh (pembulatan ke bawah)
    // intdiv = integer division (floor untuk bilangan positif)
    $lateHours = intdiv($lateSeconds, 3600);

    // Rp 10.000 per jam
    return $lateHours * 10000;
}

/**
 * Cek alasan pelanggan diblokir membuat order baru
 *
 * Mengembalikan alasan blokir pertama yang ditemukan:
 * - 'overdue': Memiliki rental Overdue atau Rented tapi end_time < NOW()
 * - 'unpaid_late_fee': Memiliki rental Returned terlambat (>1 jam) tapi late_fee_paid_at NULL
 * - null: Tidak diblokir
 *
 * @param PDO $pdo Koneksi database
 * @param int $customerId ID pelanggan
 * @return string|null Alasan blokir atau null jika bebas
 */
function customer_order_block_reason(PDO $pdo, int $customerId): ?string
{
    // Query tunggal dengan dua subquery EXISTS untuk efisiensi
    $stmt = $pdo->prepare(
        "SELECT
            EXISTS (
                SELECT 1
                FROM v_rental r
                JOIN booking b ON b.booking_id = r.booking_id
                WHERE b.customer_id = :customer_overdue
                  AND (
                      r.rental_status = 'Overdue'
                      OR (
                          r.rental_status = 'Rented'
                          AND r.end_time < statement_timestamp()
                      )
                  )
            ) AS has_overdue,
            EXISTS (
                SELECT 1
                FROM v_rental r
                JOIN booking b ON b.booking_id = r.booking_id
                WHERE b.customer_id = :customer_unpaid
                  AND r.rental_status = 'Returned'
                  AND r.returned_at IS NOT NULL
                  AND r.returned_at >= r.end_time + INTERVAL '1 hour'
                  AND r.late_fee_paid_at IS NULL
            ) AS has_unpaid_fee"
    );

    $stmt->execute([
        'customer_overdue' => $customerId,
        'customer_unpaid' => $customerId
    ]);

    $result = $stmt->fetch(PDO::FETCH_ASSOC);

    // Helper normalisasi boolean dari PostgreSQL (t/f, 1/0, true/false)
    $isTrue = static fn($value): bool => in_array(
        $value,
        [true, 1, '1', 't', 'true'],
        true
    );

    // Prioritas: overdue dicek duluan
    if ($isTrue($result['has_overdue'] ?? false)) {
        return 'overdue';
    }

    // Kedua: unpaid late fee
    if ($isTrue($result['has_unpaid_fee'] ?? false)) {
        return 'unpaid_late_fee';
    }

    return null;
}

/**
 * Cek cepat apakah pelanggan memiliki rental overdue/unpaid fee
 *
 * Wrapper sederhana ke customer_order_block_reason.
 *
 * @param PDO $pdo Koneksi database
 * @param int $customerId ID pelanggan
 * @return bool True jika diblokir, false jika bebas
 */
function customer_has_overdue_rental(PDO $pdo, int $customerId): bool
{
    return customer_order_block_reason(
        $pdo,
        $customerId
    ) !== null;
}

/**
 * Ambil nomor WhatsApp admin dari konfigurasi (.env)
 *
 * Normalisasi: hapus non-digit, konversi 08xx -> 628xx (format wa.me)
 * Validasi: harus match pola 628xxxxxxxxxx (8-12 digit setelah 628)
 *
 * @return string|null Nomor format internasional (628xxxxxxxxxx) atau null jika tidak valid
 */
function admin_whatsapp_number(): ?string
{
    // Ambil dari .env, default kosong
    $number = trim(
        (string) env('ADMIN_WHATSAPP_NUMBER', '')
    );

    // Hapus semua non-digit
    $number = preg_replace('/\D+/', '', $number);

    // Konversi format lokal 08xx -> internasional 628xx
    if (str_starts_with($number, '08')) {
        $number = '62' . substr($number, 1);
    }

    // Validasi pola Indonesia mobile: 628 + 8-12 digit
    if (!preg_match('/^628[0-9]{8,12}$/D', $number)) {
        return null;
    }

    return $number;
}

/**
 * Generate URL wa.me untuk menghubungi admin via WhatsApp
 *
 * @param string $message Pesan otomatis (opsional), akan di-URL-encode
 * @return string|null URL lengkap https://wa.me/... atau null jika nomor admin tidak dikonfigurasi
 */
function admin_whatsapp_url(string $message = ''): ?string
{
    $number = admin_whatsapp_number();

    if ($number === null) {
        return null;
    }

    $url = 'https://wa.me/' . $number;

    if ($message !== '') {
        $url .= '?text=' . rawurlencode($message);
    }

    return $url;
}