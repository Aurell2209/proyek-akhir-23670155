<?php
// =====================================================================
// index.php -- Front controller / router API Klub Sepak Bola
// =====================================================================

// Set timezone to Asia/Jakarta
date_default_timezone_set('Asia/Jakarta');

// konfirmasi pengaturan error reporting untuk produksi
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

// Terapkan handler error dan exception untuk mencatat log dan mengirim respons JSON
set_error_handler(function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    // Catat log error ke file log server
    error_log("[PHP:$severity] $message in $file:$line");
    return true; // Tahan agar tidak bocor ke respons JSON
});

// Tangani exception yang tidak tertangkap
set_exception_handler(function (Throwable $e): void {
    error_log('[UNCAUGHT] ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    if (ob_get_length()) {
        ob_clean();
    }
    // Kirim respons JSON dengan status error 500
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
    }
    // Kirim pesan kesalahan generik tanpa detail teknis
    echo json_encode([
        'status' => 'error',
        'pesan'  => 'Terjadi kesalahan internal pada server.',
    ], JSON_UNESCAPED_UNICODE);
    exit;
});

// Tangani shutdown untuk menangkap fatal error
register_shutdown_function(function (): void {
    $err = error_get_last();
    // Jika ada error fatal, catat log dan kirim respons JSON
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

// Catat waktu mulai request, user yang sedang aktif, dan status log
$GLOBALS['__req_start'] = microtime(true);
$GLOBALS['__req_user']  = null;
$GLOBALS['__log_saved'] = false;

// mengatur header CORS untuk mengizinkan akses dari semua origin dan metode HTTP yang umum digunakan
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, Accept');

// Jika metode HTTP adalah OPTIONS, kirim respons 204 No Content dan keluar
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// Memuat file konfigurasi lingkungan jika ada
$envLoader = __DIR__ . '/env.php';
if (file_exists($envLoader)) {
    require_once $envLoader;
}

// Memuat file JWT dan fungsi utilitas
require_once __DIR__ . '/jwt.php';
require_once __DIR__ . '/fungsi.php';

// Inisialisasi koneksi database dan simpan ke variabel global $db
try {
    require_once __DIR__ . '/koneksi.php';
    $GLOBALS['db'] = $db;
} catch (Throwable $e) { // Tangani kesalahan koneksi database
    error_log('DB init error: ' . $e->getMessage());
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['status' => 'error', 'pesan' => 'Koneksi database gagal'], JSON_UNESCAPED_UNICODE);
    exit;
}

// Memproses path dari URL untuk menentukan resource, id, dan aksi
$rawPath   = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/';
$scriptDir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/');

// Jika path mengandung direktori skrip, hapus bagian direktori skrip dari path
if ($scriptDir !== '' && $scriptDir !== '/' && strpos($rawPath, $scriptDir) === 0) {
    $rawPath = substr($rawPath, strlen($scriptDir));
}

// Normalisasi path agar selalu diawali dengan '/' dan tidak diakhiri dengan '/'
$path = '/' . ltrim($rawPath, '/');
if ($path !== '/') {
    $path = rtrim($path, '/');
}

// Memecah path menjadi bagian-bagian untuk menentukan resource, id, dan aksi
$bagian   = $path === '/' ? [''] : explode('/', trim($path, '/'));
$resource = $bagian[0] ?? '';
$id       = $bagian[1] ?? null;
$aksi     = $bagian[2] ?? null;
$method   = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// Membaca input mentah dari body request dan mendekode JSON jika ada
$rawInput = file_get_contents('php://input');
if ($rawInput !== '' && $rawInput !== false) {
    $input = json_decode($rawInput, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        kirim(['status' => 'error', 'pesan' => 'Format JSON tidak valid'], 400);
    }
} else {
    $input = null;
}
// Batasi jumlah request untuk mencegah penyalahgunaan API
batasi_request();

// Memuat file controller untuk menangani berbagai resource dan aksi
require_once __DIR__ . '/controllers/auth_controller.php';
require_once __DIR__ . '/controllers/klub_controller.php';
require_once __DIR__ . '/controllers/pertandingan_controller.php';
require_once __DIR__ . '/controllers/admin_controller.php';

// Menangani routing berdasarkan resource, id, aksi, dan metode HTTP
try {
    // Jika path adalah root dan metode GET, kirim respons sukses untuk menandakan API aktif
    if ($resource === '' && $method === 'GET') {
        kirim(['status' => 'sukses', 'pesan' => 'API Klub Sepak Bola aktif']);
    }

    // Tangani endpoint register dan login tanpa memerlukan JWT
    if ($method === 'POST' && ($path === '/auth/register' || $path === '/register')) {
        tangani_register($db, $input);
        exit;
    }

    // Tangani endpoint login tanpa memerlukan JWT
    if ($method === 'POST' && ($path === '/auth/login' || $path === '/login')) {
        tangani_login($db, $input);
        exit;
    }

    // Semua endpoint selain root, register, dan login wajib JWT valid
    // Verifikasi JWT dan simpan klaim pengguna ke variabel global
    $claims   = verifikasi_jwt_wajib();
    $pengguna = $claims;
    $GLOBALS['__req_user'] = $claims['username'] ?? null;

    // Tangani endpoint /auth/me untuk mendapatkan informasi pengguna saat ini
    if ($method === 'GET' && ($path === '/auth/me' || ($resource === 'me' && $id === null))) {
        tangani_me($db, $claims);
    } elseif ($resource === 'me' && $id === 'password' && $method === 'PUT') {
        tangani_ganti_password($db, $pengguna, $input); // Endpoint untuk mengganti password pengguna saat ini
    } elseif ($resource === 'users' && $id !== null && is_numeric($id) && $method === 'DELETE') {
        tangani_hapus_user($db, $pengguna, (int) $id); // Endpoint untuk menghapus pengguna tertentu (admin)
    } elseif ($resource === 'klub') {
        tangani_klub($db, $pengguna, $method, $id, $aksi, $input); // Endpoint untuk menangani resource klub sepak bola
    } elseif ($resource === 'pertandingan') {
        tangani_pertandingan($db, $pengguna, $method, $id, $aksi, $input); // Endpoint untuk menangani resource pertandingan sepak bola
    } elseif ($resource === 'users') {
        tangani_users($db, $pengguna, $method, $id, $aksi, $input); //  Endpoint untuk menangani resource pengguna (admin)
    } elseif (($resource === 'logs' || $resource === 'log') && $method === 'GET') {
        if (function_exists('tangani_logs')) {
            tangani_logs($db, $pengguna); // Endpoint untuk menangani resource log (admin)
        } else {
            tangani_log($db, $pengguna); // Endpoint untuk menangani resource log (admin)
        }
    } else {
        kirim(['status' => 'error', 'pesan' => 'Alamat tidak ditemukan'], 404); // Endpoint tidak ditemukan
    }
} catch (PDOException $e) {
    error_log('PDOException: ' . $e->getMessage());
    kirim(['status' => 'error', 'pesan' => 'Terjadi kesalahan pada database'], 500); // Tangani kesalahan database
} catch (Throwable $e) {
    error_log('Throwable: ' . $e->getMessage());
    kirim(['status' => 'error', 'pesan' => 'Terjadi kesalahan pada server'], 500); // Tangani kesalahan server
}
