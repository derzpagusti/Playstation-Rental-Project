<?php
declare(strict_types=1);
/**
 * Supabase Storage Helper untuk NovaPS
 *
 * Wrapper untuk Supabase Storage REST API (private buckets).
 * Digunakan untuk upload/download/delete dokumen identitas & bukti pembayaran.
 *
 * PRINSIP KEAMANAN:
 * - Semua bucket HARUS private (tidak public access)
 * - Secret key HANYA di server (tidak pernah dikirim ke frontend)
 * - Validasi ketat: bucket name, object path, MIME type, file size
 * - Hanya izinkan JPG/PNG max 2MB
 * - Semua operasi butuh otorisasi PHP session terlebih dahulu
 *
 * Flow typical:
 * 1. User upload file via form -> PHP terima $_FILES
 * 2. Validasi MIME/size di PHP
 * 3. storage_upload() -> POST ke Supabase Storage (server-to-server)
 * 4. Simpan objectPath ke database (booking.payment_proof_path, dll)
 * 5. Download: storage_download() -> GET authenticated URL -> stream ke user
 * 6. Delete: storage_delete() -> DELETE (setelah verifikasi ownership)
 *
 * Konfigurasi .env yang diperlukan:
 * - SUPABASE_URL=https://xxxxx.supabase.co
 * - SUPABASE_SECRET_KEY=eyJhbGciOiJIUzI1NiIs...
 * - SUPABASE_IDENTITY_BUCKET=identity-documents
 * - SUPABASE_PAYMENT_BUCKET=payment-proofs
 */

// Batas maksimal file size: 2 MB
const STORAGE_MAX_FILE_SIZE = 2 * 1024 * 1024;

/**
 * Baca konfigurasi storage dari environment (.env atau Railway)
 *
 * Wrapper untuk $_ENV/getenv dengan validasi non-empty string.
 * Melempar exception jika konfigurasi tidak ditemukan.
 *
 * @param string $name Nama variabel environment (misal: 'SUPABASE_URL')
 * @return string Nilai konfigurasi (trimmed)
 * @throws RuntimeException jika config tidak tersedia atau kosong
 */
function storage_config(string $name): string {
    // Prioritas: $_ENV (dari loadEnv) -> getenv (system env/Railway)
    $value = $_ENV[$name] ?? getenv($name);

    // Validasi: harus string non-kosong setelah trim
    if (!is_string($value) || trim($value) === '') {
        throw new RuntimeException("Konfigurasi Storage belum tersedia: {$name}");
    }

    return trim($value);
}

/**
 * Dapatkan nama bucket untuk dokumen identitas (KTP, SIM, dll)
 *
 * @return string Nama bucket dari SUPABASE_IDENTITY_BUCKET
 */
function storage_identity_bucket(): string {
    return storage_config('SUPABASE_IDENTITY_BUCKET');
}

/**
 * Dapatkan nama bucket untuk bukti pembayaran (QRIS, transfer, dll)
 *
 * @return string Nama bucket dari SUPABASE_PAYMENT_BUCKET
 */
function storage_payment_bucket(): string {
    return storage_config('SUPABASE_PAYMENT_BUCKET');
}

/**
 * Validasi dan dapatkan base URL Supabase project
 *
 * Memastikan URL:
 * - Scheme HTTPS (wajib keamanan)
 * - Host format: xxxxxx.supabase.co (validasi regex)
 * - Tidak ada user:pass, query, fragment, port, path
 *
 * @return string Base URL (contoh: https://abcdef.supabase.co)
 * @throws RuntimeException jika URL tidak valid
 */
function storage_base_url(): string {
    // 1. Ambil dan trim trailing slash
    $url = rtrim(storage_config('SUPABASE_URL'), '/');

    // 2. Parse komponen URL
    $parts = parse_url($url);

    $scheme = $parts['scheme'] ?? '';
    $host = $parts['host'] ?? '';

    // 3. Validasi ketat komponen URL
    if (
        $scheme !== 'https' ||                                                    // Harus HTTPS
        !preg_match('/^[a-z0-9-]+\.supabase\.co$/i', $host) ||                   // Host format Supabase
        isset($parts['user']) ||                                                   // Tidak ada user
        isset($parts['pass']) ||                                                   // Tidak ada password
        isset($parts['query']) ||                                                  // Tidak ada query string
        isset($parts['fragment']) ||                                               // Tidak ada fragment
        isset($parts['port']) ||                                                   // Tidak ada custom port
        !in_array($parts['path'] ?? '', ['', '/'], true)                          // Path root only
    ) {
        throw new RuntimeException('SUPABASE_URL tidak valid.');
    }

    return $url;
}

/**
 * Validasi nama bucket dan object path keamanan
 *
 * Mencegah:
 * - Bucket traversal (bucket tidak diizinkan)
 * - Path traversal (../, .., .)
 * - Karakter berbahaya di URL
 * - Path terlalu panjang (>500 char)
 *
 * @param string $bucket Nama bucket (harus identity-documents atau payment-proofs)
 * @param string $objectPath Path object di dalam bucket (contoh: 'user123/abc123.jpg')
 * @return void
 * @throws InvalidArgumentException jika validasi gagal
 */
function storage_validate_path(string $bucket, string $objectPath): void {
    // 1. Daftar bucket yang diizinkan (hanya 2 bucket ini)
    $allowedBuckets = [
        storage_identity_bucket(),
        storage_payment_bucket()
    ];

    if (!in_array($bucket, $allowedBuckets, true)) {
        throw new InvalidArgumentException('Bucket Storage tidak diizinkan.');
    }

    // 2. Validasi object path:
    // - Max 500 karakter
    // - Hanya alnum, underscore, hyphen, dot, slash
    // - Tidak boleh diawali/akhiri slash (regex handle)
    // - Segment tidak boleh '.' atau '..' (path traversal)
    if (strlen($objectPath) > 500 || !preg_match('~^[a-zA-Z0-9_-]+(?:/[a-zA-Z0-9_.-]+)*$~D', $objectPath)) {
        throw new InvalidArgumentException('Object path tidak valid.');
    }

    // 3. Cek setiap segment untuk path traversal
    foreach (explode('/', $objectPath) as $segment) {
        if ($segment === '.' || $segment === '..') {
            throw new InvalidArgumentException('Object path tidak aman.');
        }
    }
}

/**
 * Bangun URL object Supabase Storage
 *
 * Format URL:
 * - Public:     https://xxx.supabase.co/storage/v1/object/{bucket}/{path}
 * - Authenticated: https://xxx.supabase.co/storage/v1/object/authenticated/{bucket}/{path}
 *
 * Authenticated URL butuh JWT token (Authorization header) untuk private bucket.
 *
 * @param string $bucket Nama bucket (sudah divalidasi)
 * @param string $objectPath Path object (sudah divalidasi)
 * @param bool $authenticated True untuk private bucket (default: false)
 * @return string Full URL object
 */
function storage_object_url(string $bucket, string $objectPath, bool $authenticated = false): string {
    // Validasi path (akan throw exception jika tidak valid)
    storage_validate_path($bucket, $objectPath);

    // Encode setiap segment path (rawurlencode untuk RFC 3986 compliance)
    $encodedPath = implode('/', array_map('rawurlencode', explode('/', $objectPath)));

    // Prefix beda untuk public vs authenticated
    $prefix = $authenticated ? '/storage/v1/object/authenticated/' : '/storage/v1/object/';

    // Gabungkan: base_url + prefix + encoded_bucket + encoded_path
    return storage_base_url()
        . $prefix
        . rawurlencode($bucket)
        . '/'
        . $encodedPath;
}

/**
 * Internal HTTP request ke Supabase Storage REST API
 *
 * Low-level function digunakan oleh upload/download/delete.
 * Menggunakan cURL dengan opsi security ketat.
 *
 * Keamanan:
 * - Secret key hanya di header 'apikey' (tidak di URL)
 * - SSL verify peer & host enabled
 * - Timeout koneksi 10s, total 30s
 * - Response body dibatasi max 2MB + 64KB header (anti memory exhaustion)
 * - No follow location (mencegah SSRF redirect)
 *
 * @param string $method HTTP method (GET, POST, DELETE)
 * @param string $url Full URL dari storage_object_url()
 * @param string|null $body Request body (untuk POST upload)
 * @param string|null $contentType Content-Type header (untuk POST)
 * @return array ['status' => int HTTP code, 'body' => string response]
 * @throws RuntimeException jika cURL gagal atau koneksi error
 */
function storage_request(string $method, string $url, ?string $body = null, ?string $contentType = null): array {
    // 1. Ambil secret key (hanya di server, tidak pernah ke client)
    $secret = storage_config('SUPABASE_SECRET_KEY');

    // 2. Header wajib: apikey (Supabase menggunakan apikey header untuk auth)
    $headers = [
        'apikey: ' . $secret,
    ];

    // 3. Content-Type untuk upload (POST)
    if ($contentType !== null) {
        $headers[] = 'Content-Type: ' . $contentType;
    }

    // 4. x-upsert: false untuk POST (mencegah overwrite existing file)
    if ($method === 'POST') {
        $headers[] = 'x-upsert: false';
    }

    // 5. Buffer response body dengan limit ukuran
    $responseBody = '';
    $maxResponseBytes = STORAGE_MAX_FILE_SIZE + 65536; // 2MB + 64KB buffer

    // 6. Inisialisasi cURL
    $curl = curl_init($url);

    if ($curl === false) {
        throw new RuntimeException('Gagal membuat koneksi Storage.');
    }

    // 7. Konfigurasi cURL security-hardened
    curl_setopt_array($curl, [
        CURLOPT_CUSTOMREQUEST => $method,           // GET, POST, DELETE
        CURLOPT_HTTPHEADER => $headers,             // Headers array
        CURLOPT_RETURNTRANSFER => false,            // Gunakan WRITEFUNCTION untuk streaming
        CURLOPT_FOLLOWLOCATION => false,            // NO redirect (SSRF protection)
        CURLOPT_CONNECTTIMEOUT => 10,               // Koneksi max 10 detik
        CURLOPT_TIMEOUT => 30,                      // Total max 30 detik
        CURLOPT_SSL_VERIFYPEER => true,             // Verifikasi sertifikat SSL
        CURLOPT_SSL_VERIFYHOST => 2,                // Verifikasi hostname di sertifikat
        // Streaming write function dengan limit ukuran
        CURLOPT_WRITEFUNCTION => function ($handle, string $chunk) use (&$responseBody, $maxResponseBytes): int {
            // Jika akan melebihi limit, hentikan transfer (return 0)
            if (strlen($responseBody) + strlen($chunk) > $maxResponseBytes) {
                return 0;
            }
            $responseBody .= $chunk;
            return strlen($chunk);
        },
    ]);

    // 8. Set body untuk POST
    if ($body !== null) {
        curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
    }

    // 9. Eksekusi request
    $success = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $error = curl_error($curl);

    // 10. Handle error cURL (koneksi, timeout, SSL, dll)
    if ($success === false) {
        throw new RuntimeException('Koneksi Supabase Storage gagal: ' . $error);
    }

    // 11. Cleanup
    curl_close($curl);

    return [
        'status' => $status,
        'body' => $responseBody
    ];
}

/**
 * Upload file JPG/PNG ke private bucket Supabase Storage
 *
 * Validasi ketat sebelum upload:
 * - File exists & readable
 * - Size 1 byte - 2MB
 * - MIME type match (image/jpeg atau image/png) via finfo (magic bytes)
 * - Extension match MIME (.jpg untuk jpeg, .png untuk png)
 * - Object path valid (storage_validate_path)
 *
 * @param string $bucket Nama bucket (identity-documents / payment-proofs)
 * @param string $objectPath Path unik di bucket (contoh: 'customer/42/ktp_abc123.jpg')
 * @param string $sourcePath Path file temporary PHP ($_FILES['file']['tmp_name'])
 * @param string $mime MIME type expected (image/jpeg atau image/png)
 * @return void
 * @throws RuntimeException jika validasi gagal atau upload error
 */
function storage_upload(string $bucket, string $objectPath, string $sourcePath, string $mime): void {
    // 1. Validasi path (bucket & objectPath)
    storage_validate_path($bucket, $objectPath);

    // 2. Validasi file source
    if (!is_file($sourcePath) || !is_readable($sourcePath)) {
        throw new RuntimeException('File upload tidak ditemukan.');
    }

    // 3. Validasi ukuran file
    $size = filesize($sourcePath);
    if ($size === false || $size < 1 || $size > STORAGE_MAX_FILE_SIZE) {
        throw new RuntimeException('Ukuran file tidak valid atau melebihi 2 MB.');
    }

    // 4. Deteksi MIME type aktual dari magic bytes (finfo)
    // Lebih aman daripada $_FILES['file']['type'] yang bisa dimanipulasi client
    $detectedMime = (new finfo(FILEINFO_MIME_TYPE))->file($sourcePath);

    // 5. Mapping MIME -> extension yang diharapkan
    $extensions = [
        'image/jpeg' => '.jpg',
        'image/png' => '.png'
    ];

    // 6. Validasi: MIME diizinkan, detected match expected, extension match
    if (!isset($extensions[$mime]) || $detectedMime !== $mime || !str_ends_with(strtolower($objectPath), $extensions[$mime])) {
        throw new RuntimeException('File harus JPG atau PNG yang valid.');
    }

    // 7. Baca file ke memory (max 2MB, aman untuk memory_limit default 128MB)
    $bytes = file_get_contents($sourcePath);
    if ($bytes === false) {
        throw new RuntimeException('Gagal membaca file upload.');
    }

    // 8. Upload via storage_request (POST ke authenticated/object URL)
    $response = storage_request(
        'POST',
        storage_object_url($bucket, $objectPath),
        $bytes,
        $mime
    );

    // 9. Cek response status (200 OK, 201 Created)
    if (!in_array($response['status'], [200, 201], true)) {
        error_log('Storage upload failed. HTTP ' . $response['status']);
        throw new RuntimeException('Gagal menyimpan file ke Supabase Storage.');
    }
}

/**
 * Download file dari private bucket Supabase Storage
 *
 * PRASYARAT: Pemanggil WAJIB memverifikasi:
 * - PHP session valid (user login)
 * - User memiliki akses ke file ini (ownership check via database)
 * - Tidak pernah mengirim file ke user tanpa otorisasi
 *
 * @param string $bucket Nama bucket
 * @param string $objectPath Path object
 * @return array ['bytes' => string binary, 'mime' => string MIME type]
 * @throws RuntimeException jika download gagal atau file tidak valid
 */
function storage_download(string $bucket, string $objectPath): array {
    // 1. Request ke authenticated URL (butuh Authorization header via apikey)
    $response = storage_request(
        'GET',
        storage_object_url($bucket, $objectPath, true)  // authenticated = true
    );

    // 2. Cek status HTTP
    if ($response['status'] !== 200) {
        error_log('Storage download failed. HTTP ' . $response['status']);
        throw new RuntimeException('File Storage tidak dapat dibaca.');
    }

    // 3. Validasi ukuran response
    $bytes = $response['body'];
    if (strlen($bytes) < 1 || strlen($bytes) > STORAGE_MAX_FILE_SIZE) {
        throw new RuntimeException('Ukuran file Storage tidak valid.');
    }

    // 4. Verifikasi MIME type dari content (magic bytes)
    $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);

    // 5. Hanya izinkan JPG/PNG
    if (!in_array($mime, ['image/jpeg', 'image/png'], true)) {
        throw new RuntimeException('Format file Storage tidak didukung.');
    }

    return [
        'bytes' => $bytes,
        'mime' => $mime
    ];
}

/**
 * Hapus file dari private bucket Supabase Storage
 *
 * PRASYARAT: Hanya panggil setelah otorisasi berhasil (verifikasi ownership).
 * Status 404 dianggap sukses (idempotent: file sudah tidak ada).
 *
 * @param string $bucket Nama bucket
 * @param string $objectPath Path object
 * @return void
 * @throws RuntimeException jika delete gagal (selain 404)
 */
function storage_delete(string $bucket, string $objectPath): void {
    $response = storage_request(
        'DELETE',
        storage_object_url($bucket, $objectPath)
    );

    // 200 OK, 204 No Content, 404 Not Found = sukses (idempotent)
    if (!in_array($response['status'], [200, 204, 404], true)) {
        error_log('Storage delete failed. HTTP ' . $response['status']);
        throw new RuntimeException('Gagal menghapus file dari Supabase Storage.');
    }
}

/**
 * Generate nama object path unik untuk mencegah tabrakan
 *
 * Format: {folder}/{random_32_hex_chars}.{extension}
 * Contoh: customer/42/a1b2c3d4e5f678901234567890abcdef.jpg
 *
 * Keamanan:
 * - Random bytes 16 (128 bit entropy) -> virtually no collision
 * - Folder divalidasi regex (alphanum, underscore, hyphen, slash)
 * - Extension whitelist: hanya jpg atau png
 *
 * @param string $folder Folder prefix (contoh: 'customer/42', 'payment/123')
 * @param string $extension Ekstensi file: 'jpg' atau 'png'
 * @return string Object path unik
 * @throws InvalidArgumentException jika folder/extension tidak valid
 */
function storage_new_object_path(string $folder, string $extension): string {
    // Validasi folder: alnum, underscore, hyphen, slash (tidak diawali/akhiri slash)
    // Validasi extension: hanya jpg atau png
    if (!preg_match('~^[a-zA-Z0-9_-]+(?:/[a-zA-Z0-9_-]+)*$~D', $folder) || !in_array($extension, ['jpg', 'png'], true)) {
        throw new InvalidArgumentException('Folder atau ekstensi tidak valid.');
    }

    // Generate: folder + '/' + 32 hex chars (16 random bytes) + '.' + extension
    return $folder
        . '/'
        . bin2hex(random_bytes(16))  // 16 bytes = 128 bit entropy
        . '.'
        . $extension;
}