<?php

// server/jwt.php
function b64url_encode(string $data): string
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

// Fungsi untuk mendekode base64 URL-safe
function b64url_decode(string $data): string|false
{
    $pad = strlen($data) % 4;
    if ($pad > 0) {
        $data .= str_repeat('=', 4 - $pad);
    }
    return base64_decode(strtr($data, '-_', '+/'), true);
}

// Fungsi untuk membaca nilai dari file .env jika tidak ditemukan di env_ambil atau $_ENV
function baca_dotenv_fallback(string $key): string
{
    // Daftar kandidat lokasi file .env yang mungkin ada
    $kandidat = [
        __DIR__ . '/../.env',
        __DIR__ . '/../../.env',
        dirname(__DIR__) . '/.env',
    ];

    // Iterasi melalui kandidat lokasi file .env untuk mencari nilai kunci yang diminta
    foreach ($kandidat as $path) {
        if (!is_file($path) || !is_readable($path)) {
            continue;
        }
        // Baca file .env baris demi baris
        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($lines)) {
            continue;
        }
        // Iterasi melalui setiap baris untuk mencari kunci yang sesuai
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                continue;
            }
            // Pisahkan baris menjadi kunci dan nilai berdasarkan tanda '='
            [$k, $v] = explode('=', $line, 2);
            if (trim($k) === $key) {
                return trim(trim($v), "\"'");
            }
        }
    }

    return '';
}

// Fungsi untuk mendapatkan secret JWT dari berbagai sumber konfigurasi
function jwt_secret(): string
{
    $secret = '';

    // Coba ambil secret dari env_ambil jika tersedia
    if (function_exists('env_ambil')) {
        $secret = (string) env_ambil('JWT_SECRET', '');
    }
    // Jika tidak ditemukan, coba ambil dari $_ENV atau $_SERVER
    if ($secret === '') {
        $secret = (string) ($_ENV['JWT_SECRET'] ?? $_SERVER['JWT_SECRET'] ?? getenv('JWT_SECRET') ?: '');
    }
    // Jika masih tidak ditemukan, coba baca dari file .env sebagai fallback
    if ($secret === '') {
        $secret = baca_dotenv_fallback('JWT_SECRET');
    }

    // Validasi panjang secret JWT, harus minimal 16 karakter
    $secret = trim($secret);
    if ($secret === '' || strlen($secret) < 16) {
        error_log('[JWT_SECRET] Kosong atau < 16 karakter (len=' . strlen($secret) . ')');
        kirim(['status' => 'error', 'pesan' => 'JWT_SECRET belum dikonfigurasi dengan benar'], 500);
    }

    return $secret;
}

// Fungsi untuk membuat JWT dari data pengguna
function buat_jwt(array $user): string
{
    // Ambil waktu saat ini dan TTL (Time To Live) dari konfigurasi atau default
    $now = time();
    $ttlRaw = function_exists('env_ambil')
        ? env_ambil('JWT_TTL_SECONDS', '3600')
        : ($_ENV['JWT_TTL_SECONDS'] ?? getenv('JWT_TTL_SECONDS') ?: '3600');
    $ttl = max(60, min(3600, (int) $ttlRaw));

    // Buat header dan payload JWT dengan algoritma HS256 dan tipe JWT
    $header  = b64url_encode(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
    // Buat payload JWT dengan klaim sub (user ID), username, role, issued at (iat), dan expiration (exp)
    $payload = b64url_encode(json_encode([
        'sub'      => (int) $user['id'],
        'username' => (string) $user['username'],
        'role'     => (string) $user['role'],
        'iat'      => $now,
        'exp'      => $now + $ttl,
    ]));

    // Buat signature JWT menggunakan HMAC-SHA256 dengan secret JWT
    $sig = hash_hmac('sha256', "{$header}.{$payload}", jwt_secret(), true);
    return "{$header}.{$payload}." . b64url_encode($sig);
}

// Fungsi untuk memverifikasi JWT yang wajib ada dalam header Authorization
function verifikasi_jwt_wajib(): array
{
    // Ambil header Authorization dari request, baik dari $_SERVER maupun dari redirect
    $auth = $_SERVER['HTTP_AUTHORIZATION']
        ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
        ?? '';

    // Validasi format header Authorization, harus berupa "Bearer <token
    if (!preg_match('/^Bearer\s+(.+)$/i', trim($auth), $m)) {
        kirim(['status' => 'error', 'pesan' => 'Token tidak valid atau tidak ada'], 401);
    }

    // Pisahkan token menjadi header, payload, dan signature
    $parts = explode('.', trim($m[1]));
    if (count($parts) !== 3) {
        kirim(['status' => 'error', 'pesan' => 'Token tidak valid atau tidak ada'], 401);
    }

    // Ambil bagian header, payload, dan signature dari token
    [$h, $p, $s] = $parts;
    $headerJson  = b64url_decode($h);
    $payloadJson = b64url_decode($p);
    $sigBin      = b64url_decode($s);

    // Validasi hasil decode, jika salah satu bagian tidak valid, kirim respons error
    if ($headerJson === false || $payloadJson === false || $sigBin === false) {
        kirim(['status' => 'error', 'pesan' => 'Token tidak valid atau tidak ada'], 401);
    }

    // Validasi signature JWT dengan membandingkan signature yang diterima dengan signature yang dihitung ulang menggunakan secret JWT
    $expected = hash_hmac('sha256', "{$h}.{$p}", jwt_secret(), true);
    if (!hash_equals($expected, $sigBin)) {
        kirim(['status' => 'error', 'pesan' => 'Token tidak valid atau tidak ada'], 401);
    }

    // Dekode payload JWT menjadi array asosiatif dan validasi klaim sub dan exp
    $payload = json_decode($payloadJson, true);
    if (!is_array($payload) || empty($payload['sub']) || empty($payload['exp'])) {
        kirim(['status' => 'error', 'pesan' => 'Token tidak valid atau tidak ada'], 401);
    }

    // Validasi apakah token sudah kedaluwarsa berdasarkan klaim exp, jika sudah kedaluwarsa kirim respons error
    if (time() >= (int) $payload['exp']) {
        kirim(['status' => 'error', 'pesan' => 'Token sudah kedaluwarsa'], 401);
    }

    return $payload;
}
