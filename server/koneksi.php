<?php

// server/jwt.php
function muat_env(string $path): void
{
    if (!is_file($path)) {
        return;
    }

    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        return;
    }

    // Iterasi melalui setiap baris untuk memuat variabel lingkungan
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        [$key, $val] = array_pad(explode('=', $line, 2), 2, '');
        $key = trim($key);
        $val = trim(trim($val), "\"'");

        // Jika variabel lingkungan belum ada, setel nilainya menggunakan putenv dan $_ENV
        if (getenv($key) === false && !array_key_exists($key, $_ENV)) {
            putenv("$key=$val");
            $_ENV[$key] = $val;
        }
    }
}

// Fungsi untuk mengambil nilai variabel lingkungan dengan fallback ke default jika tidak ditemukan
function env_ambil(string $key, string $default = ''): string
{
    $val = $_ENV[$key] ?? getenv($key);
    if ($val === false || $val === null || $val === '') {
        return $default;
    }
    return (string) $val;
}

// Fungsi untuk mendekode base64 URL-safe
muat_env(dirname(__DIR__) . '/.env');

// Inisialisasi koneksi database menggunakan PDO
$dbHost = env_ambil('DB_HOST', '127.0.0.1');
$dbPort = env_ambil('DB_PORT', '3306');
$dbName = env_ambil('DB_NAME', 'klub_sepakbola');
$dbUser = env_ambil('DB_USER', 'root');
$dbPass = env_ambil('DB_PASS', '');

// Buat DSN untuk koneksi PDO dan inisialisasi objek PDO dengan pengaturan yang sesuai
$dsn = "mysql:host={$dbHost};port={$dbPort};dbname={$dbName};charset=utf8mb4";
$db = new PDO($dsn, $dbUser, $dbPass, [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
]);
