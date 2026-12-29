<?php
// =====================================================================
// index.php -- Front controller / router API Klub Sepak Bola
// =====================================================================

date_default_timezone_set('Asia/Jakarta');

ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

set_error_handler(function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    error_log("[PHP:$severity] $message in $file:$line");
    return true; // Tahan agar tidak bocor ke respons JSON
});

set_exception_handler(function (Throwable $e): void {
    error_log('[UNCAUGHT] ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    if (ob_get_length()) {
        ob_clean();
    }
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode([
        'status' => 'error',
        'pesan'  => 'Terjadi kesalahan internal pada server.',
    ], JSON_UNESCAPED_UNICODE);
    exit;
});

register_shutdown_function(function (): void {
    $err = error_get_last();
    if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        error_log("[FATAL] {$err['message']} in {$err['file']}:{$err['line']}");
        if (ob_get_length()) {
            ob_clean();
        }
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode([
            'status' => 'error',
            'pesan'  => 'Terjadi kesalahan internal pada server.',
        ], JSON_UNESCAPED_UNICODE);
    }
});

$GLOBALS['__req_start'] = microtime(true);
$GLOBALS['__req_user']  = null;
$GLOBALS['__log_saved'] = false;

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, Accept');

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$envLoader = __DIR__ . '/env.php';
if (file_exists($envLoader)) {
    require_once $envLoader;
}

require_once __DIR__ . '/jwt.php';
require_once __DIR__ . '/fungsi.php';

try {
    require_once __DIR__ . '/koneksi.php';
    $GLOBALS['db'] = $db;
} catch (Throwable $e) {
    error_log('DB init error: ' . $e->getMessage());
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['status' => 'error', 'pesan' => 'Koneksi database gagal'], JSON_UNESCAPED_UNICODE);
    exit;
}

$rawPath   = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/';
$scriptDir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/');

if ($scriptDir !== '' && $scriptDir !== '/' && strpos($rawPath, $scriptDir) === 0) {
    $rawPath = substr($rawPath, strlen($scriptDir));
}

$path = '/' . ltrim($rawPath, '/');
if ($path !== '/') {
    $path = rtrim($path, '/');
}

$bagian   = $path === '/' ? [''] : explode('/', trim($path, '/'));
$resource = $bagian[0] ?? '';
$id       = $bagian[1] ?? null;
$aksi     = $bagian[2] ?? null;
$method   = $_SERVER['REQUEST_METHOD'] ?? 'GET';

$rawInput = file_get_contents('php://input');
if ($rawInput !== '' && $rawInput !== false) {
    $input = json_decode($rawInput, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        kirim(['status' => 'error', 'pesan' => 'Format JSON tidak valid'], 400);
    }
} else {
    $input = null;
}

batasi_request();

require_once __DIR__ . '/controllers/auth_controller.php';
require_once __DIR__ . '/controllers/klub_controller.php';
require_once __DIR__ . '/controllers/pertandingan_controller.php';
require_once __DIR__ . '/controllers/admin_controller.php';

try {
    if ($resource === '' && $method === 'GET') {
        kirim(['status' => 'sukses', 'pesan' => 'API Klub Sepak Bola aktif']);
    }

    if ($method === 'POST' && ($path === '/auth/register' || $path === '/register')) {
        tangani_register($db, $input);
        exit;
    }

    if ($method === 'POST' && ($path === '/auth/login' || $path === '/login')) {
        tangani_login($db, $input);
        exit;
    }

    // Semua endpoint selain root, register, dan login wajib JWT valid
    $claims   = verifikasi_jwt_wajib();
    $pengguna = $claims;
    $GLOBALS['__req_user'] = $claims['username'] ?? null;

    if ($method === 'GET' && ($path === '/auth/me' || ($resource === 'me' && $id === null))) {
        tangani_me($db, $claims);
    } elseif ($resource === 'me' && $id === 'password' && $method === 'PUT') {
        tangani_ganti_password($db, $pengguna, $input);
    } elseif ($resource === 'users' && $id !== null && is_numeric($id) && $method === 'DELETE') {
        tangani_hapus_user($db, $pengguna, (int) $id);
    } elseif ($resource === 'klub') {
        tangani_klub($db, $pengguna, $method, $id, $aksi, $input);
    } elseif ($resource === 'pertandingan') {
        tangani_pertandingan($db, $pengguna, $method, $id, $aksi, $input);
    } elseif ($resource === 'users') {
        tangani_users($db, $pengguna, $method, $id, $aksi, $input);
    } elseif (($resource === 'logs' || $resource === 'log') && $method === 'GET') {
        if (function_exists('tangani_logs')) {
            tangani_logs($db, $pengguna);
        } else {
            tangani_log($db, $pengguna);
        }
    } else {
        kirim(['status' => 'error', 'pesan' => 'Alamat tidak ditemukan'], 404);
    }
} catch (PDOException $e) {
    error_log('PDOException: ' . $e->getMessage());
    kirim(['status' => 'error', 'pesan' => 'Terjadi kesalahan pada database'], 500);
} catch (Throwable $e) {
    error_log('Throwable: ' . $e->getMessage());
    kirim(['status' => 'error', 'pesan' => 'Terjadi kesalahan pada server'], 500);
}
