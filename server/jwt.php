<?php
function b64url_encode(string $data): string
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function b64url_decode(string $data): string|false
{
    $pad = strlen($data) % 4;
    if ($pad > 0) {
        $data .= str_repeat('=', 4 - $pad);
    }
    return base64_decode(strtr($data, '-_', '+/'), true);
}

function baca_dotenv_fallback(string $key): string
{
    $kandidat = [
        __DIR__ . '/../.env',
        __DIR__ . '/../../.env',
        dirname(__DIR__) . '/.env',
    ];

    foreach ($kandidat as $path) {
        if (!is_file($path) || !is_readable($path)) {
            continue;
        }
        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($lines)) {
            continue;
        }
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                continue;
            }
            [$k, $v] = explode('=', $line, 2);
            if (trim($k) === $key) {
                return trim(trim($v), "\"'");
            }
        }
    }

    return '';
}

function jwt_secret(): string
{
    $secret = '';

    if (function_exists('env_ambil')) {
        $secret = (string) env_ambil('JWT_SECRET', '');
    }
    if ($secret === '') {
        $secret = (string) ($_ENV['JWT_SECRET'] ?? $_SERVER['JWT_SECRET'] ?? getenv('JWT_SECRET') ?: '');
    }
    if ($secret === '') {
        $secret = baca_dotenv_fallback('JWT_SECRET');
    }

    $secret = trim($secret);
    if ($secret === '' || strlen($secret) < 16) {
        error_log('[JWT_SECRET] Kosong atau < 16 karakter (len=' . strlen($secret) . ')');
        kirim(['status' => 'error', 'pesan' => 'JWT_SECRET belum dikonfigurasi dengan benar'], 500);
    }

    return $secret;
}

function buat_jwt(array $user): string
{
    $now = time();
    $ttlRaw = function_exists('env_ambil')
        ? env_ambil('JWT_TTL_SECONDS', '3600')
        : ($_ENV['JWT_TTL_SECONDS'] ?? getenv('JWT_TTL_SECONDS') ?: '3600');
    $ttl = max(60, min(3600, (int) $ttlRaw));

    $header  = b64url_encode(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
    $payload = b64url_encode(json_encode([
        'sub'      => (int) $user['id'],
        'username' => (string) $user['username'],
        'role'     => (string) $user['role'],
        'iat'      => $now,
        'exp'      => $now + $ttl,
    ]));

    $sig = hash_hmac('sha256', "{$header}.{$payload}", jwt_secret(), true);
    return "{$header}.{$payload}." . b64url_encode($sig);
}

function verifikasi_jwt_wajib(): array
{
    $auth = $_SERVER['HTTP_AUTHORIZATION']
        ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
        ?? '';

    if (!preg_match('/^Bearer\s+(.+)$/i', trim($auth), $m)) {
        kirim(['status' => 'error', 'pesan' => 'Token tidak valid atau tidak ada'], 401);
    }

    $parts = explode('.', trim($m[1]));
    if (count($parts) !== 3) {
        kirim(['status' => 'error', 'pesan' => 'Token tidak valid atau tidak ada'], 401);
    }

    [$h, $p, $s] = $parts;
    $headerJson  = b64url_decode($h);
    $payloadJson = b64url_decode($p);
    $sigBin      = b64url_decode($s);

    if ($headerJson === false || $payloadJson === false || $sigBin === false) {
        kirim(['status' => 'error', 'pesan' => 'Token tidak valid atau tidak ada'], 401);
    }

    $expected = hash_hmac('sha256', "{$h}.{$p}", jwt_secret(), true);
    if (!hash_equals($expected, $sigBin)) {
        kirim(['status' => 'error', 'pesan' => 'Token tidak valid atau tidak ada'], 401);
    }

    $payload = json_decode($payloadJson, true);
    if (!is_array($payload) || empty($payload['sub']) || empty($payload['exp'])) {
        kirim(['status' => 'error', 'pesan' => 'Token tidak valid atau tidak ada'], 401);
    }

    if (time() >= (int) $payload['exp']) {
        kirim(['status' => 'error', 'pesan' => 'Token sudah kedaluwarsa'], 401);
    }

    return $payload;
}
