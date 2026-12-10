<?php
declare(strict_types=1);

/**
 * Recovery PIN System untuk NovaPS
 *
 * Sistem recovery PIN 6-digit untuk reset password/akses akun.
 * Menggunakan pepper (secret key) + HMAC-SHA256 + bcrypt untuk keamanan.
 *
 * Arsitektur keamanan:
 * 1. PIN 6 digit divalidasi kebijakan (tidak pola lemah)
 * 2. PIN + PEPPER -> HMAC-SHA256 -> secret 64 byte
 * 3. Secret -> password_hash (bcrypt) -> hash tersimpan di DB
 * 4. Verifikasi: PIN + PEPPER -> HMAC -> password_verify(hash)
 *
 * Keuntungan:
 * - Pepper terpisah dari database (bahkan jika DB bocor, PIN tidak bisa brute force)
 * - bcrypt melambatkan verifikasi (anti brute force)
 * - Rate limiting berbasis file (IP/identifier based)
 *
 * Konfigurasi .env:
 * - RECOVERY_PIN_PEPPER=base64_encoded_64_byte_random_string (min 64 char)
 * - RECOVERY_RATE_DIR=/path/to/writable/dir (default: BASE_PATH/novaps-private/recovery)
 */

/**
 * Validasi kebijakan PIN recovery (6 digit, tidak pola lemah)
 *
 * Aturan:
 * - Harus tepat 6 digit angka (0-9)
 * - Tidak boleh semua digit sama (111111, 222222, dll)
 * - Tidak boleh pola sequential/terkenal (123456, 654321, 121212, dll)
 *
 * @param string $pin PIN 6 digit sebagai string
 * @return bool True jika PIN lulus validasi, false jika lemah
 */
function valid_recovery_pin(string $pin): bool
{
    // 1. Regex: tepat 6 digit, hanya angka, tidak boleh kosong
    // /D modifier: $ hanya match akhir string (bukan sebelum newline)
    if (!preg_match('/^[0-9]{6}$/D', $pin)) {
        return false;
    }

    // 2. Tolak PIN yang seluruh angkanya sama (111111, 222222, ..., 999999)
    // str_split -> array digit, array_unique -> hapus duplikat, count === 1 = semua sama
    if (count(array_unique(str_split($pin))) === 1) {
        return false;
    }

    // 3. Tolak pola PIN yang mudah ditebak / commonly used
    // Daftar blocklist berbasis riset keamanan PIN lemah
    return !in_array($pin, [
        '123456',  // Sequential naik
        '654321',  // Sequential turun
        '012345',  // Sequential dari 0
        '543210',  // Sequential turun dari 5
        '121212',  // Pattern berulang 12
        '112233',  // Pattern berulang 11,22,33
        '123123',  // Pattern berulang 123
        '696969'   // Pattern berulang 69 (common)
    ], true); // strict comparison (string vs string)
}

/**
 * Menghasilkan secret key dari PIN + Pepper (HMAC-SHA256)
 *
 * Pepper adalah secret key 64+ karakter dari environment variable.
 * HMAC-SHA256 menghasilkan output 32 byte (256 bit).
 * Secret ini yang di-hash dengan bcrypt, BUKAN PIN langsung.
 *
 * Alasan pakai pepper:
 * - Jika database bocor, attacker tidak bisa brute force PIN
 * - Pepper tidak disimpan di DB, hanya di .env (server-only)
 * - HMAC memastikan output fixed-length & uniform distribution
 *
 * @param string $pin PIN 6 digit (sudah divalidasi valid_recovery_pin)
 * @return string Binary string 32 byte (raw HMAC-SHA256 output)
 * @throws RuntimeException jika pepper tidak dikonfigurasi atau < 64 char
 */
function recovery_pin_secret(string $pin): string
{
    // 1. Ambil pepper dari .env (RECOVERY_PIN_PEPPER)
    $pepper = (string) env('RECOVERY_PIN_PEPPER', '');

    // 2. Validasi pepper: minimal 64 karakter (512 bit entropy)
    // Pepper pendek = lemah, bisa brute force
    if (strlen($pepper) < 64) {
        throw new RuntimeException(
            'Recovery PIN pepper is not configured.'
        );
    }

    // 3. HMAC-SHA256: hash_hmac(algo, data, key, raw_output=true)
    // raw_output=true -> binary string 32 byte, bukan hex string 64 char
    return hash_hmac('sha256', $pin, $pepper, true);
}

/**
 * Hash PIN recovery untuk disimpan di database (bcrypt)
 *
 * Menggunakan password_hash() dengan PASSWORD_DEFAULT (saat ini bcrypt).
 * Cost factor default (10) -> ~100ms per verifikasi di hardware modern.
 *
 * Flow:
 * PIN -> recovery_pin_secret() -> HMAC-SHA256 (32 byte) -> password_hash() -> bcrypt hash
 *
 * @param string $pin PIN 6 digit
 * @return string Bcrypt hash (format: $2y$10$...)
 * @throws RuntimeException jika pepper tidak dikonfigurasi
 */
function hash_recovery_pin(string $pin): string
{
    // 1. Dapatkan secret dari PIN + pepper (HMAC-SHA256)
    $secret = recovery_pin_secret($pin);

    // 2. Hash dengan bcrypt (PASSWORD_DEFAULT)
    // password_hash otomatis generate salt & cost factor
    return password_hash(
        $secret,
        PASSWORD_DEFAULT
    );
}

/**
 * Verifikasi PIN recovery terhadap hash tersimpan
 *
 * Menggunakan password_verify() yang timing-safe.
 * Bandingkan: PIN input -> recovery_pin_secret() -> HMAC -> password_verify(stored_hash)
 *
 * @param string $pin PIN 6 digit dari user input
 * @param string $hash Bcrypt hash dari database
 * @return bool True jika PIN benar, false jika salah
 */
function verify_recovery_pin(string $pin, string $hash): bool
{
    // 1. Regenerasi secret dari PIN input + pepper
    $secret = recovery_pin_secret($pin);

    // 2. Verifikasi dengan password_verify (timing-safe, handle bcrypt cost)
    return password_verify(
        $secret,
        $hash
    );
}

/**
 * Rate limiter berbasis file untuk percobaan recovery PIN
 *
 * Mencegah brute force dengan melacak percobaan per identifier (IP, email, phone).
 * Menggunakan file locking (flock) untuk keamanan konkurensi.
 *
 * Mekanisme:
 * - State disimpan di file JSON: {hash_id: {count: int, until: timestamp}}
 * - Setiap percobaan: increment count, cek limit
 * - Expired entries (until < now) dibersihkan otomatis
 * - Max 10.000 entries (prevent disk exhaustion)
 * - Window default: 30 menit (1800 detik)
 * - Atomic write: temp file -> chmod 600 -> rename (POSIX atomic)
 *
 * @param string $key Identifier unik (contoh: IP address, email hash, phone)
 * @param int $limit Maksimal percobaan per window (default rekomendasi: 5)
 * @return bool True jika diizinkan (count < limit), false jika rate limited
 * @throws RuntimeException jika direktori tidak writable, lock gagal, dll
 */
function recovery_rate_allow(string $key, int $limit): bool
{
    // 1. Tentukan direktori penyimpanan rate limit state
    // Default: BASE_PATH/novaps-private/recovery (di luar public/)
    // Bisa di-override via RECOVERY_RATE_DIR di .env
    $dir = rtrim(
        (string) env('RECOVERY_RATE_DIR', BASE_PATH . '/novaps-private/recovery'),
        '/\\'
    );

    // 2. Validasi direktori
    if ($dir === '') {
        throw new RuntimeException(
            'Recovery rate directory is not configured.'
        );
    }

    // 3. Buat direktori jika belum ada (recursive, mode 0700 = owner only)
    // @mkdir suppress error, cek is_dir setelahnya
    if (
        !is_dir($dir) &&
        !@mkdir($dir, 0700, true) &&
        !is_dir($dir)
    ) {
        throw new RuntimeException(
            'Unable to create recovery directory.'
        );
    }

    // 4. Buka file lock (rate.lock) untuk sinkronisasi multi-process
    // Mode 'c' = buka untuk read/write, buat jika tidak ada, tidak truncate
    $lock = fopen($dir . '/rate.lock', 'c');

    if ($lock === false) {
        throw new RuntimeException(
            'Unable to open recovery lock.'
        );
    }

    // 5. Variabel untuk temp file cleanup di finally block
    $temp = null;

    try {
        // 6. Eksklusif lock (blocking sampai dapat lock)
        if (!flock($lock, LOCK_EX)) {
            throw new RuntimeException(
                'Unable to lock recovery state.'
            );
        }

        // 7. Path file state JSON
        $path = $dir . '/attempts.json';
        $state = [];

        // 8. Load state existing jika file ada
        if (is_file($path)) {
            $raw = file_get_contents($path);

            if ($raw === false) {
                throw new RuntimeException(
                    'Unable to read recovery state.'
                );
            }

            // Decode JSON dengan opsi ketat:
            // - true = associative array
            // - 512 = depth limit (prevent stack overflow)
            // - JSON_THROW_ON_ERROR = throw exception jika malformed
            $state = json_decode(
                $raw,
                true,
                512,
                JSON_THROW_ON_ERROR
            );

            // Validasi struktur: harus array
            if (!is_array($state)) {
                throw new RuntimeException(
                    'Invalid recovery state.'
                );
            }
        }

        // 9. Timestamp sekarang untuk cleanup & window
        $now = time();

        // 10. Bersihkan entry expired (until <= now)
        // Mengurangi ukuran file & mencegah stale data
        foreach ($state as $id => $entry) {
            if ($entry['until'] <= $now) {
                unset($state[$id]);
            }
        }

        // 11. Hash identifier key untuk privacy (tidak simpan IP/email mentah)
        // SHA256 -> 64 hex char
        $id = hash('sha256', $key);

        // 12. Inisialisasi entry baru jika belum ada
        if (!isset($state[$id])) {
            // Capacity limit: max 10.000 unique identifiers
            if (count($state) >= 10000) {
                throw new RuntimeException(
                    'Recovery state capacity exceeded.'
                );
            }

            // Entry baru: count=0, until=now+1800 (30 menit window)
            $state[$id] = [
                'count' => 0,
                'until' => $now + 1800
            ];
        }

        // 13. Cek apakah sudah melewati limit
        if ($state[$id]['count'] >= $limit) {
            return false; // Rate limited
        }

        // 14. Increment counter
        $state[$id]['count']++;

        // 15. Encode JSON untuk disimpan
        $json = json_encode(
            $state,
            JSON_THROW_ON_ERROR
        );

        // 16. Atomic write: temp file -> chmod 600 -> rename
        // rename() di POSIX atomic (tidak ada partial write)
        $temp = tempnam($dir, 'rate-');

        if ($temp === false) {
            throw new RuntimeException(
                'Unable to create recovery state.'
            );
        }

        // File permission 600 (owner read/write only)
        chmod($temp, 0600);

        // Tulis ke temp, lalu rename ke file utama
        if (
            file_put_contents($temp, $json) !== strlen($json) ||
            !rename($temp, $path)
        ) {
            throw new RuntimeException(
                'Unable to save recovery state.'
            );
        }

        // 17. Berhasil: diizinkan
        return true;

    } finally {
        // 18. Cleanup temp file jika ada (error di tengah proses)
        if (is_string($temp) && is_file($temp)) {
            @unlink($temp);
        }

        // 19. Release lock & tutup file handle
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}