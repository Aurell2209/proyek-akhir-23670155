<?php
// =====================================================================
// fungsi.php -- Fungsi bantu: log, kirim jawaban, auth, cache, query
// =====================================================================

$username_log = null;
$waktu_mulai  = $GLOBALS['__req_start'] ?? microtime(true);

// Fungsi untuk mengambil IP klien dari header HTTP_X_FORWARDED_FOR atau REMOTE_ADDR
function ambil_ip_klien(): string
{
    $ip = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    if (str_contains($ip, ',')) {
        $ip = trim(explode(',', $ip)[0]);
    }
    return substr($ip, 0, 45);
}

// Fungsi untuk membersihkan teks log dari informasi sensitif seperti password, token, dan API key
function bersihkan_teks_log(string $teks): string
{
    // Menghapus informasi sensitif dari URL dan query string
    $parsed = parse_url($teks);
    if (is_array($parsed) && isset($parsed['path'])) {
        $path = $parsed['path'];
        if (!empty($parsed['query'])) {
            parse_str($parsed['query'], $qs);
            foreach (['password', 'pass', 'token', 'access_token', 'authorization', 'api_key', 'apikey'] as $k) {
                if (isset($qs[$k])) {
                    $qs[$k] = '[REDACTED]';
                }
            }
            $queryStr = http_build_query($qs);
            if ($queryStr !== '') {
                $path .= '?' . $queryStr;
            }
        }
        $teks = $path;
    }

    // Menghapus informasi sensitif dari header Authorization dan query string
    $teks = preg_replace('/(Bearer\s+\S+|token=[^\s&"]+|password=[^\s&"]+|api_key=[^\s&"]+)/i', '[REDACTED]', $teks);
    return substr((string) $teks, 0, 255);
}

// Fungsi untuk mencatat log API ke database
function catat_log_api(
    PDO $db,
    string $method,
    string $path,
    int $status,
    int $durationMs,
    ?string $username = null,
    string $sumber = 'api',
    ?string $pesan = null
): void {
    try {
        $stmt = $db->prepare(
            'INSERT INTO log_api (waktu, method, path, status, ip, username, duration_ms, sumber, pesan)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        // Menjalankan query dengan parameter yang telah dibersihkan dan dibatasi panjangnya
        $stmt->execute([
            date('Y-m-d H:i:s'),
            strtoupper(substr($method, 0, 16)),
            bersihkan_teks_log($path),
            max(0, $status),
            ambil_ip_klien(),
            $username ? substr($username, 0, 60) : null,
            max(0, $durationMs),
            substr($sumber, 0, 32),
            $pesan !== null ? bersihkan_teks_log($pesan) : null,
        ]);
    } catch (Throwable $e) {
        error_log('Gagal mencatat log_api: ' . $e->getMessage());
    }
}

// Fungsi untuk mencatat log API eksternal ke database
function catat_log_eksternal(
    PDO $db,
    string $provider,
    string $endpoint,
    bool $berhasil,
    int $httpStatus,
    float $startTime,
    ?string $username = null,
    ?string $detail = null
): void {
    global $username_log;

    // Menghitung durasi eksekusi dalam milidetik
    $durationMs  = (int) round((microtime(true) - $startTime) * 1000);
    $statusCatat = $berhasil
        ? ($httpStatus > 0 ? $httpStatus : 200)
        : ($httpStatus >= 400 ? $httpStatus : 503);
    $pesan = ($berhasil ? 'OK' : 'FAIL') . ($detail ? ": {$detail}" : '');

    // Mencatat log API eksternal ke database
    catat_log_api(
        $db,
        'EXTERNAL',
        "[{$provider}] {$endpoint}",
        $statusCatat,
        $durationMs,
        $username ?? $username_log,
        'external_api',
        $pesan
    );
}

// Fungsi untuk mengirimkan respons JSON ke klien dan mencatat log API
function kirim(array $data, int $status = 200): void
{
    global $db, $username_log, $waktu_mulai;

    // Mencegah pencatatan log ganda jika fungsi ini dipanggil beberapa kali
    if (empty($GLOBALS['__log_saved']) && isset($db) && $db instanceof PDO) {
        $GLOBALS['__log_saved'] = true;
        $start      = $GLOBALS['__req_start'] ?? $waktu_mulai;
        $durationMs = (int) round((microtime(true) - $start) * 1000);
        $method     = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $path       = $_SERVER['REQUEST_URI'] ?? '/';
        $user       = $GLOBALS['__req_user'] ?? $username_log;
        $pesan      = (string) ($data['pesan'] ?? ($status < 400 ? 'OK' : 'Error'));

        catat_log_api($db, $method, $path, $status, $durationMs, $user, 'api', $pesan);
    }

    // Mengirimkan respons JSON ke klien
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    exit;
}

// Fungsi untuk mengambil token Bearer dari header Authorization
function ambil_token(): ?string
{
    $header = $_SERVER['HTTP_AUTHORIZATION']
        ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
        ?? '';

    // Memeriksa apakah header Authorization memiliki format "Bearer <token
    if (preg_match('/^Bearer\s+(\S+)$/i', trim($header), $cocok)) {
        return $cocok[1];
    }
    return null;
}

// Fungsi untuk memverifikasi JWT dan mengembalikan payload jika valid
function wajib_login(): array
{
    global $jwt_secret, $username_log;

    // Mengambil token dari header Authorization
    $token = ambil_token();
    if (!$token) {
        header('WWW-Authenticate: Bearer');
        kirim(['status' => 'error', 'pesan' => 'Token tidak ada, tidak valid, atau sudah kedaluwarsa'], 401);
    }

    // Memverifikasi token JWT dan mengembalikan payload jika valid
    $payload = verifikasi_jwt_wajib();
    if (!is_array($payload) || empty($payload['sub'])) {
        header('WWW-Authenticate: Bearer');
        kirim(['status' => 'error', 'pesan' => 'Token tidak ada, tidak valid, atau sudah kedaluwarsa'], 401);
    }

    // Menyimpan username dari payload ke variabel global untuk digunakan di log API
    $username_log = $payload['username'] ?? null;
    $GLOBALS['__req_user'] = $username_log;
    return $payload;
}

// Fungsi untuk memeriksa apakah pengguna memiliki salah satu dari peran yang diizinkan
function wajib_role(array $pengguna, array $roles): void
{
    if (!in_array($pengguna['role'] ?? '', $roles, true)) {
        kirim(['status' => 'error', 'pesan' => 'Anda tidak memiliki izin untuk melakukan tindakan ini'], 403);
    }
}

// Fungsi untuk memeriksa apakah pengguna memiliki peran admin
function wajib_admin(array $pengguna): void
{
    wajib_role($pengguna, ['admin']);
}

// Fungsi untuk membatasi jumlah request dari satu IP dalam satu menit
function batasi_request(): void
{
    global $db, $batas_umum;

    $batas = (int) ($batas_umum ?? 120);
    if ($batas <= 0) {
        return;
    }

    // Menghitung waktu satu menit yang lalu untuk membatasi jumlah request
    $semenitLalu = date('Y-m-d H:i:s', time() - 60);
    $stmt = $db->prepare('SELECT COUNT(*) FROM log_api WHERE ip = ? AND waktu >= ? AND sumber = ?');
    $stmt->execute([ambil_ip_klien(), $semenitLalu, 'api']);

    // Jika jumlah request melebihi batas, kirimkan respons 429 Too Many Requests
    if ((int) $stmt->fetchColumn() >= $batas) {
        header('Retry-After: 60');
        kirim(['status' => 'error', 'pesan' => 'Terlalu banyak request. Coba lagi 1 menit lagi'], 429);
    }
}

// Fungsi untuk mengambil data JSON dari API eksternal dengan caching di database (jika terjadi kegagalan, fallback ke cache lama jika ada)
function ambil_json_dengan_cache(
    PDO $db,
    string $cacheKey,
    string $sourceName,
    string $url,
    int $ttl = 900,
    int $timeout = 5
): array {
    $ttl       = max(60, $ttl);
    $timeout   = max(1, min(10, $timeout));
    $cacheLama = null;

    // 1. Cek cache di DB (bedakan cache segar vs cache lama untuk fallback offline)
    try {
        $stmt = $db->prepare(
            'SELECT payload_json, expires_at FROM api_cache WHERE cache_key = ? LIMIT 1'
        );
        $stmt->execute([$cacheKey]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row) {
            $decoded = json_decode((string) $row['payload_json'], true);
            if (is_array($decoded)) {
                if (strtotime((string) $row['expires_at']) >= time()) {
                    return [
                        'ok'     => true,
                        'sumber' => 'cache',
                        'stale'  => false,
                        'data'   => $decoded,
                    ];
                }
                $cacheLama = [
                    'data'       => $decoded,
                    'expires_at' => (string) $row['expires_at'],
                ];
            }
        }
    } catch (PDOException $e) {
        error_log('[API_CACHE_READ] ' . $e->getMessage());
    }

    // 2. Panggil API eksternal dengan timeout ketat
    $rawBody  = false;
    $httpCode = 0;
    $errMsg   = '';

    // Gunakan cURL jika tersedia, jika tidak gunakan file_get_contents dengan stream context
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => min(3, $timeout),
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 2,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_HTTPHEADER     => ['Accept: application/json'],
            CURLOPT_USERAGENT      => 'KlubSepakBolaAPI/1.0',
        ]);
        // Eksekusi request cURL dan ambil respons serta kode HTTP
        $rawBody  = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($rawBody === false) {
            $errMsg = curl_error($ch);
        }
        if (is_resource($ch)) {
            curl_close($ch);
        }
    } else {
        // Gunakan file_get_contents dengan stream context jika cURL tidak tersedia
        $ctx = stream_context_create([
            'http' => [
                'method'        => 'GET',
                'timeout'       => $timeout,
                'ignore_errors' => true,
                'header'        => "Accept: application/json\r\nUser-Agent: KlubSepakBolaAPI/1.0\r\n",
            ],
        ]);
        // Eksekusi request dan ambil respons serta kode HTTP
        $rawBody = @file_get_contents($url, false, $ctx);
        if ($rawBody === false) {
            $errMsg = 'file_get_contents gagal menghubungi API eksternal';
        } elseif (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
            $httpCode = (int) $m[1];
        }
    }

    // 3. Jika sukses dan JSON valid, simpan/perbarui cache
    if ($rawBody !== false && $httpCode >= 200 && $httpCode < 300) {
        $decoded = json_decode((string) $rawBody, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
            $expiresAt = date('Y-m-d H:i:s', time() + $ttl);
            try {
                $up = $db->prepare(
                    // Gunakan INSERT ... ON DUPLICATE KEY UPDATE untuk menyimpan atau memperbarui cache di database
                    'INSERT INTO api_cache (cache_key, source_name, payload_json, expires_at)
                     VALUES (?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE
                       source_name = VALUES(source_name),
                       payload_json = VALUES(payload_json),
                       expires_at = VALUES(expires_at),
                       updated_at = CURRENT_TIMESTAMP'
                );
                // Eksekusi query dengan parameter yang telah dibersihkan dan dibatasi panjangnya
                $up->execute([
                    $cacheKey,
                    $sourceName,
                    json_encode($decoded, JSON_UNESCAPED_UNICODE),
                    $expiresAt,
                ]);
                // Catat log sukses penyimpanan cache
            } catch (PDOException $e) {
                error_log('[API_CACHE_WRITE] ' . $e->getMessage());
            }

            return [
                'ok'     => true,
                'sumber' => 'live',
                'stale'  => false,
                'data'   => $decoded,
            ];
        }
        // Jika JSON tidak valid, catat pesan kesalahan
        $errMsg = 'Format JSON API eksternal tidak valid';
    }

    // Catat log kegagalan API eksternal dengan informasi sumber, kode HTTP, pesan kesalahan, dan kunci cache
    error_log(sprintf(
        '[API_EXT_FAIL] source=%s http=%d err=%s key=%s',
        $sourceName,
        $httpCode,
        $errMsg !== '' ? $errMsg : 'Respons tidak valid',
        $cacheKey
    ));

    // 4. Fallback ke cache lama bila API eksternal tidak dapat dihubungi
    if ($cacheLama !== null) {
        return [
            'ok'             => true,
            'sumber'         => 'cache_cadangan',
            'stale'          => true,
            'cached_expired' => $cacheLama['expires_at'],
            'pesan'          => 'API eksternal sedang tidak dapat dihubungi; menampilkan data cache terakhir.',
            'data'           => $cacheLama['data'],
        ];
    }

    // 5. Gagal total tanpa cache (pesan aman, tanpa detail cURL)
    return [
        'ok'     => false,
        'sumber' => 'offline',
        'stale'  => false,
        'error'  => 'Layanan eksternal sedang tidak dapat dihubungi dan belum ada data cache tersimpan.',
    ];
}

// Fungsi untuk mengambil parameter query string untuk pagination, pencarian, dan sorting
function ambil_params_list(array $allowedSort, string $defaultSort): array
{
    // Mengambil parameter page dan limit dari query string, dengan validasi
    $page  = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT);
    $limit = filter_var($_GET['limit'] ?? 10, FILTER_VALIDATE_INT);

    if ($page === false || $page < 1) {
        kirim(['status' => 'error', 'pesan' => 'Parameter page harus bilangan bulat >= 1'], 422);
    }
    if ($limit === false || $limit < 1 || $limit > 100) {
        kirim(['status' => 'error', 'pesan' => 'Parameter limit harus bilangan bulat 1-100'], 422);
    }

    // Mengambil parameter q (query) dan sort dari query string, dengan validasi
    $q       = trim((string) ($_GET['q'] ?? ''));
    $sortRaw = trim((string) ($_GET['sort'] ?? $defaultSort));
    $dir     = 'ASC';
    $field   = $sortRaw;

    // Menentukan arah sorting dan nama field berdasarkan format parameter sort
    if (str_starts_with($sortRaw, '-')) {
        $dir   = 'DESC';
        $field = substr($sortRaw, 1);
    } elseif (str_contains($sortRaw, ':')) {
        [$field, $dirRaw] = array_pad(explode(':', $sortRaw, 2), 2, 'asc');
        $dir = strtoupper(trim($dirRaw)) === 'DESC' ? 'DESC' : 'ASC';
    }

    // Memeriksa apakah field yang diberikan ada dalam daftar field yang diizinkan untuk sorting
    if (!array_key_exists($field, $allowedSort)) {
        kirim(['status' => 'error', 'pesan' => 'Parameter sort tidak valid'], 422);
    }

    // Mengambil nama kolom SQL yang sesuai dengan field yang diizinkan untuk sorting
    $kolomSql = $allowedSort[$field];
    $offset   = ($page - 1) * $limit;

    // Mengembalikan array berisi parameter pagination, pencarian, dan sorting yang telah divalidasi
    return [
        'page'      => $page,
        'limit'     => $limit,
        'offset'    => $offset,
        'q'         => $q,
        'order_sql' => "{$kolomSql} {$dir}",
    ];
}
