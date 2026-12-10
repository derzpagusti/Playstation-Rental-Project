<?php
/**
 * JSON Response Helpers untuk NovaPS API
 *
 * Menyediakan fungsi standar untuk mengirim response JSON ke client.
 * Semua endpoint API harus menggunakan fungsi ini untuk konsistensi format.
 */

/**
 * Kirim response JSON standar dan hentikan eksekusi script
 *
 * Format response sukses:
 *   { "success": true, "data": ..., "message": "..." }
 * Format response error (via json_error):
 *   { "success": false, "code": "ERROR_CODE", "message": "Pesan user-friendly" }
 *
 * @param mixed $data Data payload (array, object, string, number, bool)
 * @param int $status HTTP status code (default: 200 OK)
 * @return void (exit setelah echo)
 */
function json_response($data, $status = 200)
{
    // 1. Set HTTP response code (200, 201, 400, 401, 403, 404, 422, 500, dll)
    http_response_code($status);

    // 2. Set header Content-Type JSON dengan charset UTF-8
    // Penting untuk karakter Unicode (emoji, bahasa Indonesia, dll)
    header('Content-Type: application/json; charset=utf-8');

    // 3. Encode data ke JSON
    // JSON_UNESCAPED_UNICODE: biarkan karakter Unicode asli (tidak di-escape ke \uXXXX)
    // Ini menghemat bandwidth dan memudahkan debugging di browser devtools
    $json = json_encode($data, JSON_UNESCAPED_UNICODE);

    // 4. Handle kegagalan encoding (seharusnya jarang terjadi dengan UNESCAPED_UNICODE)
    if ($json === false) {
        // Fallback: kirim error 500 dengan pesan generic
        http_response_code(500);
        $json = '{"success":false,"code":"SERVER_ERROR","message":"Failed to encode response"}';
    }

    // 5. Output JSON dan hentikan script (tidak ada output lain setelah ini)
    echo $json;
    exit;
}

/**
 * Shortcut untuk mengirim error response JSON standar
 *
 * Wrapper di atas json_response() dengan format error konsisten.
 * Otomatis exit setelah mengirim response.
 *
 * @param string $code Kode error mesin (misal: 'VALIDATION_ERROR', 'UNAUTHORIZED', 'NOT_FOUND')
 * @param string $message Pesan human-readable untuk user (bahasa Indonesia)
 * @param int $status HTTP status code (400, 401, 403, 404, 422, 500, dll)
 * @return void (exit via json_response)
 */
function json_error($code, $message, $status)
{
    // Struktur error standar NovaPS
    $error_data = [
        'success' => false,        // Selalu false untuk error
        'code' => $code,           // Kode untuk client-side handling (switch case)
        'message' => $message,     // Pesan user-friendly
    ];

    // Kirim via json_response (exit di dalamnya)
    json_response($error_data, $status);
}