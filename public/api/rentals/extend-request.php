<?php
/**
 * @file extend-request.php
 * @description Customer API - Request Rental Extension (Ajukan Perpanjangan Sewa)
 *
 * Endpoint untuk customer mengajukan perpanjangan rental (extend) yang sedang aktif.
 * Rental harus berstatus 'Rented', fulfillment 'Complete', payment 'Paid', dan belum overdue.
 * Hasil pengajuan: rental_extension record dengan status 'PendingPayment' (batas 5 menit).
 *
 * METHOD: POST
 * AUTH: Customer session (require_login)
 * CONTENT-TYPE: application/json
 *
 * REQUEST BODY:
 * {
 *   "rental_id": 12,
 *   "extra_days": 2
 * }
 *
 * RESPONSE (201 CREATED):
 * {
 *   "success": true,
 *   "data": {
 *     "extension_id": 45,
 *     "rental_id": 12,
 *     "extra_days": 2,
 *     "total_cost": 100000,
 *     "extension_status": "PendingPayment",
 *     "payment_expires_at": "2025-01-25T14:05:00+07:00"
 *   }
 * }
 *
 * BUSINESS LOGIC:
 *
 * 1. AUTHENTICATION:
 *    - require_login(['customer']) -> validasi session customer
 *    - $customerId dari auth['user_id']
 *
 * 2. INPUT VALIDATION:
 *    - rental_id: integer > 0 (wajib)
 *    - extra_days: integer 1-6 (wajib, max 6 hari tambahan)
 *    - Legacy: sistem lama pakai package_id, sekarang duration_days
 *
 * 3. RENTAL ELIGIBILITY CHECK (FOR UPDATE):
 *    - Lock rental row (FOR UPDATE OF r)
 *    - Verify ownership: rental -> booking -> customer_id match
 *    - rental_status MUST be 'Rented' (sedang disewa)
 *    - fulfillment_status MUST be 'Complete' (sudah dikirim + diterima)
 *    - payment_status MUST be 'Paid' (booking sudah lunas)
 *    - currentDays + extraDays <= 7 (max total 7 hari)
 *    - end_time > now() (belum overdue)
 *
 * 4. CLEANUP EXPIRED EXTENSION REQUESTS:
 *    - UPDATE rental_extension SET status='Expired'
 *    - WHERE status='PendingPayment' AND created_at + 5 min <= NOW()
 *    - Ini bersihkan pengajuan lama yang tidak dibayar
 *
 * 5. CHECK ACTIVE EXTENSION REQUEST:
 *    - SELECT extension_id FROM rental_extension
 *    - WHERE rental_id = :id AND status IN ('PendingPayment','AwaitingVerification')
 *    - FOR UPDATE (lock row)
 *    - Reject jika ada pengajuan aktif (EXTENSION_PENDING)
 *
 * 6. SCHEDULE CONFLICT CHECK:
 *    - Query v_rental view untuk rental lain device sama
 *    - Cek overlap: other.start_time < new_end AND other.end_time > old_end
 *    - Filter: rental_status IN ('Booked','Rented','Overdue')
 *    - AND payment_status IN ('Pending','AwaitingVerification','Paid')
 *    - AND (payment not Pending OR payment has expiry > NOW)
 *    - Reject jika SLOT_TAKEN (jadwal bentrok)
 *
 * 7. CREATE EXTENSION REQUEST:
 *    - INSERT rental_extension (rental_id, extra_days)
 *    - status default 'PendingPayment'
 *    - RETURNING extension_id, created_at
 *    - payment_expires_at = created_at + 5 minutes
 *    - total_cost = extra_days * price_per_day
 *
 * 8. TRANSACTION:
 *    - BEGIN TRANSACTION
 *    - Semua operasi di dalam transaction
 *    - COMMIT jika sukses
 *    - ROLLBACK + error handling jika gagal
 *
 * ERROR CODES:
 * - 405 METHOD_NOT_ALLOWED
 * - 401 UNAUTHORIZED
 * - 422 VALIDATION_ERROR (invalid rental_id, extra_days)
 * - 404 NOT_FOUND (rental not found)
 * - 409 INVALID_RENTAL_STATUS (not Rented/Complete/Paid)
 * - 422 MAX_DURATION_EXCEEDED (> 7 hari total)
 * - 409 RENTAL_OVERDUE (sudah lewat end_time)
 * - 409 EXTENSION_PENDING (masih ada pengajuan aktif)
 * - 409 SLOT_TAKEN (jadwal bentrok rental lain)
 * - 409 EXTENSION_PENDING (unique constraint violation 23505)
 * - 500 SERVER_ERROR
 *
 * CACHING:
 * - header('Cache-Control: private, no-store')
 * - Data transaksional, tidak di-cache
 *
 * @author NovaPS Team
 * @version 1.0.0
 */

declare(strict_types=1);

require_once __DIR__ . '/../../../app/includes/bootstrap.php';

// =========================================
// CACHING HEADER
// =========================================
// Private, no-store: data transaksional perpanjangan, jangan cache
header('Cache-Control: private, no-store');

// =========================================
// METHOD VALIDATION
// =========================================
// Hanya terima POST (JSON body)
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('METHOD_NOT_ALLOWED', 'Gunakan POST', 405);
}

// =========================================
// AUTHENTICATION
// =========================================
$auth = require_login(['customer']);

// =========================================
// INPUT VALIDATION
// =========================================
$input = read_json_body();

$rentalId = $input['rental_id'] ?? null;
$extraDays = $input['extra_days'] ?? null;

// rental_id: integer > 0
if (!is_int($rentalId) || $rentalId < 1) {
    json_error('VALIDATION_ERROR', 'Rental ID tidak valid', 422);
}

// extra_days: integer 1-6 (max 6 hari tambahan)
if (!is_int($extraDays) || $extraDays < 1 || $extraDays > 6) {
    json_error('VALIDATION_ERROR', 'Tambahan hari tidak valid', 422);
}

$customerId = (int) $auth['user_id'];

try {
    // =========================================
    // DATABASE TRANSACTION
    // =========================================
    $pdo->beginTransaction();

    // -----------------------------------------
    // LOCK RENTAL & VALIDATE OWNERSHIP + ELIGIBILITY
    // -----------------------------------------
    // Kunci rental row (FOR UPDATE OF r) untuk mencegah race condition
    // saat customer ajukan extend bersamaan dengan return/overdue check
    // Join booking + payment untuk validasi status lengkap
    $stmt = $pdo->prepare(
        "SELECT
            r.rental_id,
            r.booking_id,
            r.device_id,
            r.rental_status,
            r.duration_hours,
            (
                r.start_time + r.duration_hours * INTERVAL '1 hour'
            ) AS end_time,
            r.price_per_day,
            b.fulfillment_status,
            p.payment_status
         FROM rental r
         JOIN booking b ON b.booking_id = r.booking_id
         JOIN payment p ON p.booking_id = b.booking_id
         WHERE r.rental_id = :rental_id
           AND b.customer_id = :customer_id
         FOR UPDATE OF r"
    );

    $stmt->execute([
        'rental_id' => $rentalId,
        'customer_id' => $customerId
    ]);

    $rental = $stmt->fetch(PDO::FETCH_ASSOC);

    // Rental tidak ditemukan atau bukan milik customer ini
    if (!$rental) {
        $pdo->rollBack();
        json_error('NOT_FOUND', 'Rental tidak ditemukan', 404);
    }

    // -----------------------------------------
    // VALIDASI STATUS RENTAL (BUSINESS RULES)
    // -----------------------------------------
    // Hanya rental aktif yang memenuhi semua syarat:
    // - rental_status = 'Rented' (sedang disewa, bukan Booked/Returned/Overdue)
    // - fulfillment_status = 'Complete' (sudah delivered & received)
    // - payment_status = 'Paid' (booking sudah lunas)
    if ($rental['rental_status'] !== 'Rented' || $rental['fulfillment_status'] !== 'Complete' || $rental['payment_status'] !== 'Paid') {
        $pdo->rollBack();
        json_error('INVALID_RENTAL_STATUS', 'Hanya rental aktif yang belum overdue dapat diperpanjang', 409);
    }

    // -----------------------------------------
    // VALIDASI DURASI MAKSIMAL (MAX 7 HARI TOTAL)
    // -----------------------------------------
    // Hitung hari saat ini dari duration_hours (selalu kelipatan 24)
    $currentDays = intdiv((int) $rental['duration_hours'], 24);

    // Total tidak boleh melebihi 7 hari
    if ($currentDays + $extraDays > 7) {
        $pdo->rollBack();
        json_error('MAX_DURATION_EXCEEDED', 'Total sewa maksimal 7 hari', 422);
    }

    // -----------------------------------------
    // VALIDASI OVERDUE CHECK
    // -----------------------------------------
    // end_time = start_time + duration_hours hours
    // Pastikan rental belum lewat batas pengembalian
    $oldEnd = new DateTimeImmutable(
        $rental['end_time']
    );

    if ($oldEnd->getTimestamp() <= time()) {
        $pdo->rollBack();
        json_error('RENTAL_OVERDUE', 'Rental sudah melewati batas pengembalian', 409);
    }

    // -----------------------------------------
    // HITUNG NEW END TIME
    // -----------------------------------------
    // new_end = old_end + extraDays hari
    $newEnd = $oldEnd->modify("+{$extraDays} days");

    // -----------------------------------------
    // CLEANUP EXPIRED EXTENSION REQUESTS
    // -----------------------------------------
    // Bersihkan pengajuan lama yang status PendingPayment tapi sudah > 5 menit
    // Ini mencegah akumulasi record expired di database
    $expireStmt = $pdo->prepare(
        "UPDATE rental_extension
         SET status = 'Expired'
         WHERE rental_id = :rental_id
            AND status = 'PendingPayment'
            AND created_at + INTERVAL '5 minutes' <= NOW()"
    );

    $expireStmt->execute(['rental_id' => $rentalId]);

    // -----------------------------------------
    // CHECK ACTIVE EXTENSION REQUEST
    // -----------------------------------------
    // Cek apakah sudah ada pengajuan perpanjangan yang masih aktif
    // (PendingPayment = menunggu bayar, AwaitingVerification = bukti diupload menunggu admin)
    // FOR UPDATE untuk lock row agar tidak race condition
    $stmt = $pdo->prepare(
        "SELECT extension_id
         FROM rental_extension
         WHERE rental_id = :rental_id
           AND status IN (
               'PendingPayment',
               'AwaitingVerification'
           )
         FOR UPDATE"
    );

    $stmt->execute(['rental_id' => $rentalId]);

    if ($stmt->fetchColumn()) {
        $pdo->rollBack();
        json_error('EXTENSION_PENDING', 'Masih ada pengajuan perpanjangan aktif', 409);
    }

    // -----------------------------------------
    // SCHEDULE CONFLICT CHECK (DEVICE AVAILABILITY)
    // -----------------------------------------
    // Periksa jadwal rental lain untuk perangkat yang sama (device_id)
    // Menggunakan view v_rental (sudah join booking + payment)
    // Cek overlap: other.start_time < new_end AND other.end_time > old_end
    // Filter status rental & payment yang "mengambil slot"
    $stmt = $pdo->prepare(
        "SELECT EXISTS (
            SELECT 1
            FROM v_rental other_r
            JOIN booking other_b
              ON other_b.booking_id = other_r.booking_id
            JOIN payment other_p
              ON other_p.booking_id = other_b.booking_id
            WHERE other_r.device_id = :device_id
              AND other_r.rental_id <> :rental_id
              AND other_r.rental_status IN (
                  'Booked', 'Rented', 'Overdue'
              )
              AND other_p.payment_status IN (
                  'Pending',
                  'AwaitingVerification',
                  'Paid'
              )
              AND (
                  other_p.payment_status <> 'Pending'
                  OR other_p.payment_expires_at IS NULL
                  OR other_p.payment_expires_at > NOW()
              )
              AND other_r.start_time < :new_end
              AND other_r.end_time > :old_end
        )"
    );

    $stmt->execute([
        'device_id' => (int) $rental['device_id'],
        'rental_id' => $rentalId,
        'old_end' => $oldEnd->format(DATE_ATOM),
        'new_end' => $newEnd->format(DATE_ATOM)
    ]);

    if ($stmt->fetchColumn()) {
        $pdo->rollBack();
        json_error('SLOT_TAKEN', 'Jadwal perpanjangan berbenturan dengan rental lain', 409);
    }

    // -----------------------------------------
    // CALCULATE PRICE & CREATE EXTENSION REQUEST
    // -----------------------------------------
    $price = (float) $rental['price_per_day'];
    $total = $price * $extraDays;

    // Insert rental_extension record
    // status default 'PendingPayment' (di DB)
    // RETURNING extension_id, created_at untuk response
    $stmt = $pdo->prepare(
        "INSERT INTO rental_extension (
            rental_id,
            extra_days
        ) VALUES (
            :rental_id,
            :extra_days
        ) RETURNING extension_id, created_at"
    );

    $stmt->execute([
        'rental_id' => $rentalId,
        'extra_days' => $extraDays
    ]);

    $extension = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$extension) {
        throw new RuntimeException('Gagal membuat pengajuan perpanjangan');
    }

    // Commit transaction
    $pdo->commit();

    // =========================================
    // SUCCESS RESPONSE (201 CREATED)
    // =========================================
    // payment_expires_at = created_at + 5 minutes (window pembayaran)
    json_response([
        'success' => true,
        'data' => [
            'extension_id' => (int) $extension['extension_id'],
            'rental_id' => $rentalId,
            'extra_days' => $extraDays,
            'total_cost' => $total,
            'extension_status' => 'PendingPayment',
            'payment_expires_at' => (new DateTimeImmutable($extension['created_at']))->modify('+5 minutes')->format(DATE_ATOM)
        ]
    ], 201);

} catch (PDOException $e) {
    // -----------------------------------------
    // ERROR HANDLING: PDO EXCEPTION
    // -----------------------------------------
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log('Extend Request Error: ' . $e->getMessage());

    // Unique constraint violation (23505) = duplicate extension request
    // Bisa terjadi race condition meski sudah cek di atas
    if ((string) $e->getCode() === '23505') {
        json_error('EXTENSION_PENDING', 'Masih ada pengajuan perpanjangan aktif', 409);
    } else {
        json_error('SERVER_ERROR', 'Gagal mengajukan perpanjangan', 500);
    }

} catch (Throwable $e) {
    // -----------------------------------------
    // ERROR HANDLING: GENERIC THROWABLE
    // -----------------------------------------
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log('Extend Request Error: ' . $e->getMessage());
    json_error('SERVER_ERROR', 'Gagal mengajukan perpanjangan', 500);
}