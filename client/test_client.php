<?php
// =====================================================================
// client/test_client.php
// Penguji otomatis CLI API Klub Sepak Bola (JWT, RBAC 3 role, CRUD klub,
// usulan & status pertandingan, integrasi API luar + cache, users & logs).
// Jalankan: php client/test_client.php http://localhost/tws/proyek-akhir-23670155/server
// =====================================================================

$base = $argv[1] ?? ($_GET['base'] ?? 'http://localhost/tws/proyek-akhir-23670155/server');
$base = rtrim($base, '/');

if (php_sapi_name() !== 'cli') {
    header('Content-Type: text/plain; charset=utf-8');
}

$lulus = 0;
$gagal = 0;

function panggil(string $method, string $path, ?array $data = null, ?string $token = null): array
{
    global $base;

    $headers = ['Accept: application/json'];
    if ($data !== null) {
        $headers[] = 'Content-Type: application/json';
    }
    if ($token !== null) {
        $headers[] = 'Authorization: Bearer ' . $token;
    }

    $ch = curl_init($base . $path);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_HTTPHEADER     => $headers,
    ]);

    if ($data !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
    }

    $isi = curl_exec($ch);
    if ($isi === false) {
        $err = curl_error($ch);
        curl_close($ch);
        return [0, ['pesan' => 'Kesalahan koneksi: ' . $err]];
    }

    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $json = json_decode($isi, true);
    if (!is_array($json)) {
        $json = ['pesan' => 'Respons server bukan JSON yang valid.'];
    }

    return [$status, $json];
}

function cek(string $nama, bool $kondisi, string $detail = ''): void
{
    global $lulus, $gagal;
    if ($kondisi) {
        $lulus++;
        echo "  [PASS] $nama\n";
    } else {
        $gagal++;
        echo "  [FAIL] $nama" . ($detail !== '' ? " ($detail)" : '') . "\n";
    }
}

function ambil_id(array $json): int
{
    if (isset($json['data']['id']) && is_numeric($json['data']['id'])) {
        return (int) $json['data']['id'];
    }
    if (isset($json['id']) && is_numeric($json['id'])) {
        return (int) $json['id'];
    }
    return 0;
}

function login_akun(string $username, string $password): ?array
{
    [$status, $json] = panggil('POST', '/auth/login', [
        'username' => $username,
        'password' => $password,
    ]);

    if ($status !== 200 || empty($json['token'])) {
        return null;
    }

    return [
        'token' => $json['token'],
        'user'  => $json['user'] ?? [],
    ];
}

// Kredensial uji (bisa dioverride via env CLI)
$adminUser    = getenv('TEST_ADMIN_USER') ?: 'admin';
$adminPass    = getenv('TEST_ADMIN_PASS') ?: 'admin123';
$pengurusUser = getenv('TEST_PENGURUS_USER') ?: 'pengurus';
$pengurusPass = getenv('TEST_PENGURUS_PASS') ?: 'pengurus123';
$anggotaUser  = getenv('TEST_ANGGOTA_USER') ?: 'aurell';
$anggotaPass  = getenv('TEST_ANGGOTA_PASS') ?: 'aurell123';

echo "Menguji server: $base\n\n";

[$status] = panggil('GET', '/');
if ($status === 0) {
    echo "Server tidak bisa dihubungi. Periksa web server dan URL.\n";
    exit(2);
}

// ---------------------------------------------------------------------
// 1. AUTENTIKASI JWT & 3 ROLE
// ---------------------------------------------------------------------
echo "1. AUTENTIKASI JWT\n";
[$status] = panggil('GET', '/klub');
cek('GET /klub tanpa token -> 401', $status === 401, "status=$status");

[$status] = panggil('GET', '/klub', null, 'token_tidak_valid');
cek('GET /klub token tidak valid -> 401', $status === 401, "status=$status");

[$status] = panggil('POST', '/auth/login', ['username' => $adminUser, 'password' => 'salah']);
cek('Login password salah -> 401', $status === 401, "status=$status");

$sesiAdmin    = login_akun($adminUser, $adminPass);
$sesiPengurus = login_akun($pengurusUser, $pengurusPass);
$sesiAnggota  = login_akun($anggotaUser, $anggotaPass);

cek('Login admin berhasil', $sesiAdmin !== null);
cek('Login pengurus berhasil', $sesiPengurus !== null);
cek('Login anggota berhasil', $sesiAnggota !== null);

if (!$sesiAdmin || !$sesiPengurus || !$sesiAnggota) {
    echo "\nPastikan akun admin, pengurus, dan anggota sudah ada di tabel users.\n";
    exit(1);
}

$tokenAdmin    = $sesiAdmin['token'];
$tokenPengurus = $sesiPengurus['token'];
$tokenAnggota  = $sesiAnggota['token'];

[$stMe, $jsonMe] = panggil('GET', '/auth/me', null, $tokenAnggota);
$roleMe = $jsonMe['data']['role'] ?? '';
cek('GET /auth/me anggota -> 200', $stMe === 200 && $roleMe === 'anggota', "status=$stMe role=$roleMe");

// ---------------------------------------------------------------------
// 2. REGISTRASI (ROLE OTOMATIS 'anggota') & GANTI PASSWORD
// ---------------------------------------------------------------------
echo "\n2. REGISTRASI & GANTI PASSWORD\n";
$suffix    = bin2hex(random_bytes(3));
$userBaru  = 'uji' . $suffix;
$emailBaru = $userBaru . '@example.com';

[$status, $jsonReg] = panggil('POST', '/auth/register', [
    'nama'     => 'User Uji ' . $suffix,
    'username' => $userBaru,
    'email'    => $emailBaru,
    'password' => 'Password123!',
]);
$roleReg = $jsonReg['data']['role'] ?? ($jsonReg['role'] ?? '');
cek('Register akun baru -> 201 & role anggota', $status === 201 && $roleReg === 'anggota', "status=$status role=$roleReg");

[$status] = panggil('POST', '/auth/register', [
    'nama'     => 'User Uji Duplikat',
    'username' => $userBaru,
    'email'    => $emailBaru,
    'password' => 'Password123!',
]);
cek('Register username/email duplikat -> 409', $status === 409, "status=$status");

[$status] = panggil('POST', '/auth/register', [
    'nama'     => 'Pendek',
    'username' => 'x',
    'email'    => 'bukan-email',
    'password' => '123',
]);
cek('Register input tidak valid -> 422', $status === 422, "status=$status");

[$status] = panggil('PUT', '/me/password', [
    'password_lama' => 'salah123',
    'password_baru' => 'PasswordBaru123!',
], $tokenAnggota);
cek('Ganti password lama salah -> 401', $status === 401, "status=$status");

[$status] = panggil('PUT', '/me/password', [
    'password_lama' => $anggotaPass,
    'password_baru' => 'PasswordBaru123!',
], $tokenAnggota);
$gantiOk = ($status === 200);
cek('Ganti password anggota -> 200', $gantiOk, "status=$status");

if ($gantiOk) {
    $sesiPulih = login_akun($anggotaUser, 'PasswordBaru123!');
    if ($sesiPulih) {
        [$stPulih] = panggil('PUT', '/me/password', [
            'password_lama' => 'PasswordBaru123!',
            'password_baru' => $anggotaPass,
        ], $sesiPulih['token']);
        cek('Pulihkan password anggota -> 200', $stPulih === 200, "status=$stPulih");
    } else {
        cek('Pulihkan password anggota -> login ulang', false);
    }
}

// ---------------------------------------------------------------------
// 3. RBAC, CRUD KLUB & PERTANDINGAN + CUACA OPEN-METEO
// ---------------------------------------------------------------------
echo "\n3. KLUB, PERTANDINGAN & CUACA\n";
[$status] = panggil('GET', '/klub?page=1&limit=5', null, $tokenAnggota);
cek('Anggota: GET /klub -> 200', $status === 200, "status=$status");

$kodeBaru    = 'UJI' . strtoupper(bin2hex(random_bytes(2)));
$namaBaru    = 'Klub Uji ' . strtoupper(bin2hex(random_bytes(2)));
$payloadKlub = [
    'kode_klub'     => $kodeBaru,
    'nama_klub'     => $namaBaru,
    'kota'          => 'Semarang',
    'tahun_berdiri' => 2020,
    'stadion'       => 'Stadion Uji',
];

[$status] = panggil('POST', '/klub', $payloadKlub, $tokenAnggota);
cek('Anggota: POST /klub -> 403', $status === 403, "status=$status");

[$status, $jsonBuat] = panggil('POST', '/klub', $payloadKlub, $tokenPengurus);
cek('Pengurus: POST /klub -> 201', $status === 201, "status=$status");
$klubId = ($status === 201) ? ambil_id($jsonBuat) : 0;

if ($klubId > 0) {
    [$status] = panggil('PUT', '/klub/' . $klubId, [
        'kode_klub'     => $kodeBaru,
        'nama_klub'     => $namaBaru . ' Rev',
        'kota'          => 'Semarang',
        'tahun_berdiri' => 2021,
        'stadion'       => 'Stadion Uji Baru',
    ], $tokenAdmin);
    cek('Admin: PUT /klub/{id} -> 200', $status === 200, "status=$status");

    // Uji alur pertandingan: usulan anggota -> jadwal pengurus -> cuaca -> hapus
    [$stMatch, $jsonMatch] = panggil('POST', '/pertandingan', [
        'klub_id'      => $klubId,
        'lawan'        => 'Persib Uji',
        'tanggal_main' => '2026-12-30 19:00:00',
        'lokasi'       => 'Stadion Jatidiri, Semarang',
        'latitude'     => -7.0156,
        'longitude'    => 110.4265,
    ], $tokenAnggota);
    cek('Anggota: POST /pertandingan (usulan) -> 201', $stMatch === 201, "status=$stMatch");
    $matchId = ($stMatch === 201) ? ambil_id($jsonMatch) : 0;

    if ($matchId > 0) {
        [$stPatch] = panggil('PATCH', '/pertandingan/' . $matchId, [
            'status' => 'terjadwal',
        ], $tokenPengurus);
        cek('Pengurus: PATCH /pertandingan/{id} -> 200', $stPatch === 200, "status=$stPatch");

        [$stEditUsulan] = panggil('PATCH', '/pertandingan/' . $matchId, [
            'lawan' => 'Batal Ubah',
        ], $tokenAnggota);
        cek('Anggota: edit usulan yang sudah terjadwal -> 403', $stEditUsulan === 403, "status=$stEditUsulan");

        [$stCuaca, $jsonCuaca] = panggil('GET', '/pertandingan/' . $matchId . '/cuaca', null, $tokenAnggota);
        $adaRekom = !empty($jsonCuaca['data']['rekomendasi'] ?? '');
        cek('GET /pertandingan/{id}/cuaca -> 200 & rekomendasi', $stCuaca === 200 && $adaRekom, "status=$stCuaca");

        panggil('DELETE', '/pertandingan/' . $matchId, null, $tokenAdmin);
    }

    // Uji lintas-user: pertandingan dibuat pengurus harus terlihat & bisa dicek cuacanya oleh anggota
    [$stMatchStaff, $jsonMatchStaff] = panggil('POST', '/pertandingan', [
        'klub_id'      => $klubId,
        'lawan'        => 'Arema Uji',
        'tanggal_main' => '2026-12-31 16:00:00',
        'lokasi'       => 'Semarang',
        'status'       => 'terjadwal',
    ], $tokenPengurus);
    $matchStaffId = ($stMatchStaff === 201) ? ambil_id($jsonMatchStaff) : 0;
    cek('Pengurus: POST /pertandingan (terjadwal) -> 201', $stMatchStaff === 201, "status=$stMatchStaff");

    if ($matchStaffId > 0) {
        [$stListAnggota, $jsonListAnggota] = panggil('GET', '/pertandingan?limit=50', null, $tokenAnggota);
        $ditemukan = false;
        if ($stListAnggota === 200 && is_array($jsonListAnggota['data'] ?? null)) {
            foreach ($jsonListAnggota['data'] as $row) {
                if ((int) ($row['id'] ?? 0) === $matchStaffId) {
                    $ditemukan = true;
                    break;
                }
            }
        }
        cek('Anggota: GET /pertandingan memuat jadwal milik pengurus', $ditemukan, "status=$stListAnggota");

        [$stCuacaStaff, $jsonCuacaStaff] = panggil('GET', '/pertandingan/' . $matchStaffId . '/cuaca', null, $tokenAnggota);
        $adaRekomStaff = !empty($jsonCuacaStaff['data']['rekomendasi'] ?? '');
        cek('Anggota: GET /pertandingan/{id}/cuaca milik pengurus -> 200', $stCuacaStaff === 200 && $adaRekomStaff, "status=$stCuacaStaff");

        panggil('DELETE', '/pertandingan/' . $matchStaffId, null, $tokenAdmin);
    }

    [$stDel] = panggil('DELETE', '/klub/' . $klubId, null, $tokenAdmin);
    cek('Admin: DELETE /klub/{id} -> 200', $stDel === 200, "status=$stDel");
}

// ---------------------------------------------------------------------
// 4. ADMIN: USERS & LOGS API (FILTER, PAGINATION, DURATION_MS)
// ---------------------------------------------------------------------
echo "\n4. ADMIN USERS & LOGS\n";
[$status] = panggil('GET', '/users', null, $tokenPengurus);
cek('Pengurus: GET /users -> 403', $status === 403, "status=$status");

[$status, $jsonUsers] = panggil('GET', '/users', null, $tokenAdmin);
cek('Admin: GET /users -> 200', $status === 200, "status=$status");

$userUjiId = 0;
if (is_array($jsonUsers['data'] ?? null)) {
    foreach ($jsonUsers['data'] as $u) {
        if (($u['username'] ?? '') === $userBaru && isset($u['id'])) {
            $userUjiId = (int) $u['id'];
            [$stInvalid] = panggil('PATCH', '/users/' . $userUjiId . '/role', ['role' => 'superuser'], $tokenAdmin);
            cek('Admin: PATCH role tidak valid -> 422', $stInvalid === 422, "status=$stInvalid");
            break;
        }
    }
}

if ($userUjiId > 0) {
    [$stTolakHapus] = panggil('DELETE', '/users/' . $userUjiId, null, $tokenAnggota);
    cek('Anggota: DELETE /users/{id} -> 403', $stTolakHapus === 403, "status=$stTolakHapus");

    $adminId = (int) ($sesiAdmin['user']['id'] ?? 0);
    if ($adminId > 0) {
        [$stSelfDel] = panggil('DELETE', '/users/' . $adminId, null, $tokenAdmin);
        cek('Admin: DELETE akun sendiri -> 422', $stSelfDel === 422, "status=$stSelfDel");
    }

    [$stHapusUser] = panggil('DELETE', '/users/' . $userUjiId, null, $tokenAdmin);
    cek('Admin: DELETE /users/{id} -> 200', $stHapusUser === 200, "status=$stHapusUser");

    [$stHapusUlang] = panggil('DELETE', '/users/' . $userUjiId, null, $tokenAdmin);
    cek('Admin: DELETE /users/{id} ulang -> 404', $stHapusUlang === 404, "status=$stHapusUlang");
} else {
    cek('User uji ditemukan untuk DELETE /users/{id}', false, "username=$userBaru");
}

[$status] = panggil('GET', '/logs', null, $tokenAnggota);
cek('Anggota: GET /logs -> 403', $status === 403, "status=$status");

[$status, $jsonLog] = panggil('GET', '/logs?page=1&limit=10', null, $tokenAdmin);
$adaDuration = false;
if ($status === 200 && !empty($jsonLog['data'][0])) {
    $adaDuration = array_key_exists('duration_ms', $jsonLog['data'][0]);
}
cek('Admin: GET /logs -> 200 & memuat duration_ms', $status === 200 && $adaDuration, "status=$status");

[$stFilter] = panggil('GET', '/logs?status=401&username=' . urlencode($adminUser) . '&page=1&limit=10', null, $tokenAdmin);
cek('Admin: GET /logs filter + pagination -> 200', $stFilter === 200, "status=$stFilter");

// ---------------------------------------------------------------------
// 5. RINGKASAN
// ---------------------------------------------------------------------
$total = $lulus + $gagal;
echo "\n====================================\n";
echo "HASIL: $lulus dari $total pengujian lulus\n";
echo "GAGAL: $gagal pengujian\n";
echo "====================================\n";

exit($gagal === 0 ? 0 : 1);
