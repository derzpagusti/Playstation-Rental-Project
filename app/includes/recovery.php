<?php
/**
 * @file recovery.php
 * @description Dokumentasi inline untuk file recovery.php
 * 
 * Catatan: Kode asli dipertahankan 100%, hanya ditambahkan dokumentasi komentar inline.
 * @author NovaPS Team
 * @version 1.0.0
 */

declare(strict_types=1);

function valid_recovery_pin(string $pin): bool
{
    if (!preg_match('/^[0-9]{6}$/D', $pin)) {
        return false;
    }

    // Tolak PIN yang seluruh angkanya sama.
    if (count(array_unique(str_split($pin))) === 1) {
        return false;
    }

    // Tolak beberapa pola PIN yang mudah ditebak.
    return !in_array($pin, [
        '123456',
        '654321',
        '012345',
        '543210',
        '121212',
        '112233',
        '123123',
        '696969'
    ], true);
}

function recovery_pin_secret(string $pin): string
{
    $pepper = (string) env('RECOVERY_PIN_PEPPER', '');

    if (strlen($pepper) < 64) {
        throw new RuntimeException(
            'Recovery PIN pepper is not configured.'
        );
    }

    return hash_hmac('sha256', $pin, $pepper);
}

function hash_recovery_pin(string $pin): string
{
    return password_hash(
        recovery_pin_secret($pin),
        PASSWORD_DEFAULT
    );
}

function verify_recovery_pin(string $pin, string $hash): bool {
    return password_verify(
        recovery_pin_secret($pin),
        $hash
    );
}

function recovery_rate_allow(string $key, int $limit): bool
{
    $dir = rtrim(
        (string) env('RECOVERY_RATE_DIR', BASE_PATH . '/novaps-private/recovery'),
        '/\\'
    );

    if ($dir === '') {
        throw new RuntimeException(
            'Recovery rate directory is not configured.'
        );
    }

    if (
        !is_dir($dir) &&
        !@mkdir($dir, 0700, true) &&
        !is_dir($dir)
    ) {
        throw new RuntimeException(
            'Unable to create recovery directory.'
        );
    }

    $lock = fopen($dir . '/rate.lock', 'c');

    if ($lock === false) {
        throw new RuntimeException(
            'Unable to open recovery lock.'
        );
    }

    $temp = null;

    try {
        if (!flock($lock, LOCK_EX)) {
            throw new RuntimeException(
                'Unable to lock recovery state.'
            );
        }

        $path = $dir . '/attempts.json';
        $state = [];

        if (is_file($path)) {
            $raw = file_get_contents($path);

            if ($raw === false) {
                throw new RuntimeException(
                    'Unable to read recovery state.'
                );
            }

            $state = json_decode(
                $raw,
                true,
                512,
                JSON_THROW_ON_ERROR
            );

            if (!is_array($state)) {
                throw new RuntimeException(
                    'Invalid recovery state.'
                );
            }
        }

        $now = time();

        // Bersihkan periode percobaan yang sudah berakhir.
        foreach ($state as $id => $entry) {
            if ($entry['until'] <= $now) {
                unset($state[$id]);
            }
        }

        $id = hash('sha256', $key);

        if (!isset($state[$id])) {
            if (count($state) >= 10000) {
                throw new RuntimeException(
                    'Recovery state capacity exceeded.'
                );
            }

            $state[$id] = [
                'count' => 0,
                'until' => $now + 1800
            ];
        }

        if ($state[$id]['count'] >= $limit) {
            return false;
        }

        $state[$id]['count']++;

        $json = json_encode(
            $state,
            JSON_THROW_ON_ERROR
        );

        $temp = tempnam($dir, 'rate-');

        if ($temp === false) {
            throw new RuntimeException(
                'Unable to create recovery state.'
            );
        }

        chmod($temp, 0600);

        if (
            file_put_contents($temp, $json) !== strlen($json) ||
            !rename($temp, $path)
        ) {
            throw new RuntimeException(
                'Unable to save recovery state.'
            );
        }

        return true;

    } finally {
        if (is_string($temp) && is_file($temp)) {
            @unlink($temp);
        }

        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

