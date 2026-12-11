/**
 * NovaPS - Shared Image Helper (image.js)
 *
 * Konversi File gambar ke Data URL (base64) dengan resize otomatis.
 * Digunakan di: Sign Up (upload KTP), My Profile (update foto).
 * Tujuan: Perkecil ukuran agar muat di localStorage/demo.
 *
 * @module shared/image
 * @version 1.0.0
 * @requires NovaPS namespace
 * @exposes NovaPS.imageToDataUrl(file, maxSize) → Promise<string>
 *
 * ============================================================
 * ALGORITMA RESIZE
 * ============================================================
 * 1. Buat Object URL dari File
 * 2. Load ke <Image> element (async)
 * 3. Hitung scale = min(1, maxSize / max(width, height))
 *    - Jika gambar lebih kecil dari maxSize → scale = 1 (no upscale)
 * 4. Buat <canvas> dengan dimensi baru (Math.round)
 * 5. drawImage dengan skala
 * 6. Revoke Object URL (bebaskan memori)
 * 7. canvas.toDataURL("image/jpeg", 0.8) → base64 JPEG 80% quality
 *
 * ============================================================
 * PARAMETER
 * ============================================================
 * - file: File object (dari input[type=file].files[0])
 * - maxSize: number (max width/height dalam pixel, default biasanya 800)
 *
 * ============================================================
 * RETURN
 * ============================================================
 * Promise resolve: string data URL (data:image/jpeg;base64,....)
 * Promise reject: Error jika gagal load image
 *
 * ============================================================
 * CATATAN
 * ==================================================----------
 * - Output selalu JPEG (non-alpha), meskipun input PNG/WebP
 * - Quality 0.8 = balance ukuran/kejelasan
 * - Untuk production: pertimbangkan kompresi di server, bukan client
 * - Data URL besar (base64 ~33% overhead) - hanya untuk demo/localStorage
 */

NovaPS.imageToDataUrl = function (file, maxSize) {
    return new Promise(function (resolve, reject) {
        // 1. Buat Object URL temporary
        var url = URL.createObjectURL(file);
        var img = new Image();

        // 2. Onload: gambar termuat, siap diresize
        img.onload = function () {
            // Hitung scale factor (max 1.0 = tidak upscale)
            var scale = Math.min(1, maxSize / Math.max(img.width, img.height));

            // 3. Buat canvas dengan dimensi target
            var canvas = document.createElement("canvas");
            canvas.width = Math.round(img.width * scale);
            canvas.height = Math.round(img.height * scale);

            // 4. Draw image ke canvas dengan skala
            canvas.getContext("2d").drawImage(img, 0, 0, canvas.width, canvas.height);

            // 5. Bebaskan Object URL (penting untuk memori)
            URL.revokeObjectURL(url);

            // 6. Export ke base64 JPEG quality 0.8
            resolve(canvas.toDataURL("image/jpeg", 0.8));
        };

        // Error handling: gagal load image
        img.onerror = function () {
            URL.revokeObjectURL(url);
            reject(new Error("Could not read the image."));
        };

        // 7. Mulai load
        img.src = url;
    });
};