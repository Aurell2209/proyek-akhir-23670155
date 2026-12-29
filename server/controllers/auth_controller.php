<?php
// =====================================================================
// controllers/auth_controller.php
// Menangani autentikasi: POST /login, POST /register, GET /me
// =====================================================================

// UNTUK LOGIN 
function tangani_login(PDO $db, $input): void
{
    // JIKA USER ATAU PW NYA SALAH AKAN MUNCUL PESAN INI
    $pesanSeragam = 'Username atau password salah';

    // MEMERIKSA FORMAT INPUT
    if (!is_array($input)) {
        kirim(['status' => 'error', 'pesan' => $pesanSeragam], 401);
    }

    // MENGAMBIL USER DAN PW NYA
    $username = trim((string) ($input['username'] ?? ''));
    $password = (string) ($input['password'] ?? '');
    // MENGAMBIL IP PENGGUNA
    $ip       = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    // MEMBUAT KUNCI RATE LIMIT
    $rlKey    = $ip . '|' . strtolower($username);

    // MEMBATASI PERCOBAAN LOGIN 
    cek_rate_limit_login($rlKey, 5, 60);

    //MEMERIKSA USER DN PW KOSONG
    if ($username === '' || $password === '') {
        kirim(['status' => 'error', 'pesan' => $pesanSeragam], 401);
    }

    // MENCARI PENGGUNA DI db
    $stmt = $db->prepare('SELECT id, nama, username, email, password, role FROM users WHERE username = ? LIMIT 1');
    $stmt->execute([$username]);
    $user = $stmt->fetch();

    // MEMVERIFYKASI PW
    if (!$user || !password_verify($password, (string) $user['password'])) {
        kirim(['status' => 'error', 'pesan' => $pesanSeragam], 401);
    }

    // RESET RATE
    reset_rate_limit_login($rlKey);
    $token = buat_jwt($user); // BUAT JWT

    // MENGIRIM LOGIN BERHASIL 
    kirim([
        'status' => 'sukses',
        'pesan'  => 'Login berhasil',
        'token'  => $token,
        'user'   => [
            'id'       => (int) $user['id'],
            'nama'     => $user['nama'],
            'username' => $user['username'],
            'email'    => $user['email'],
            'role'     => $user['role'],
        ],
    ], 200);
}

// UNTUK REGISTER
function tangani_register(PDO $db, $input): void
{
    if (!is_array($input)) {
        kirim(['status' => 'error', 'pesan' => 'Kirim data dalam format JSON'], 400);
    }

    $nama     = trim((string) ($input['nama'] ?? ''));
    $username = trim((string) ($input['username'] ?? ''));
    $email    = trim(strtolower((string) ($input['email'] ?? '')));
    $password = (string) ($input['password'] ?? '');

    // VALIDASI WAJIB ISI
    if ($nama === '' || $username === '' || $email === '' || $password === '') {
        kirim(['status' => 'error', 'pesan' => 'Field nama, username, email, dan password wajib diisi'], 422);
    }

    // VALIDASI FORMAT EMAIL 
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        kirim(['status' => 'error', 'pesan' => 'Format email tidak valid'], 422);
    }

    // VALIDASI USERNME: 4-30 karakter huruf/angka saja
    if (!preg_match('/^[a-zA-Z0-9]{4,30}$/', $username)) {
        kirim(['status' => 'error', 'pesan' => 'Username harus 4-30 karakter huruf atau angka'], 422);
    }

    // VALIDASI PW minimal 8 karakter
    if (strlen($password) < 8) {
        kirim(['status' => 'error', 'pesan' => 'Password minimal 8 karakter'], 422);
    }

    // CEK USERNAME DAN EMAIL DUPLIKAT -> 409
    $cek = $db->prepare("SELECT id FROM users WHERE username = ? OR email = ? LIMIT 1");
    $cek->execute([$username, $email]);
    if ($cek->fetch()) {
        kirim(['status' => 'error', 'pesan' => 'Username atau email sudah terdaftar'], 409);
    }

    // SIMPAN PW DENGAN PW_HASH() DN PAKSA ROLE TERENDAH (ANGGOTA)
    $hash = password_hash($password, PASSWORD_DEFAULT);
    $role = 'anggota'; // Abaikan input['role'] dari client

    $stmt = $db->prepare(
        "INSERT INTO users (nama, username, email, password, role)
         VALUES (?, ?, ?, ?, ?)"
    );
    $stmt->execute([$nama, $username, $email, $hash, $role]);
    $userId = (int) $db->lastInsertId();

    // RESPON
    kirim([
        'status' => 'sukses',
        'pesan'  => 'Registrasi berhasil',
        'data'   => [
            'id'       => $userId,
            'nama'     => $nama,
            'username' => $username,
            'email'    => $email,
            'role'     => $role,
        ],
    ], 201);
}

// GANTI PW
function tangani_ganti_password(PDO $db, array $pengguna, $input): void
{
    if (!is_array($input)) {
        kirim([
            'status' => 'error',
            'pesan'  => 'Kirim data dalam format JSON'
        ], 400);
    }

    // MENGANBIL PW LAMA DAN PW BARU
    $passwordLama = (string) ($input['password_lama'] ?? '');
    $passwordBaru = (string) ($input['password_baru'] ?? '');

    // VALIDASI PW KOSONG
    if ($passwordLama === '' || $passwordBaru === '') {
        kirim([
            'status' => 'error',
            'pesan'  => 'password_lama dan password_baru wajib diisi'
        ], 422);
    }

    // VALIDASI PANJANG NYA PW
    if (strlen($passwordBaru) < 8) {
        kirim([
            'status' => 'error',
            'pesan'  => 'Password baru minimal harus 8 karakter'
        ], 422);
    }

    // MENGAMBIL DATA PENGGUNA DARI DB
    $userId = (int) ($pengguna['sub'] ?? 0);
    $stmt = $db->prepare("SELECT id, password FROM users WHERE id = ? LIMIT 1");
    $stmt->execute([$userId]);
    $akun = $stmt->fetch();

    // VERIF PW LAMA
    if (!$akun || !password_verify($passwordLama, $akun['password'])) {
        kirim([
            'status' => 'error',
            'pesan'  => 'Password lama tidak sesuai'
        ], 401);
    }

    // VERIF PW BARU 
    if (password_verify($passwordBaru, $akun['password'])) {
        kirim([
            'status' => 'error',
            'pesan'  => 'Password baru tidak boleh sama dengan password lama'
        ], 422);
    }

    // MEMBUAT PW HASH UNTUK PW BARU
    $hashBaru = password_hash($passwordBaru, PASSWORD_DEFAULT);
    // MEMPERBARUI DATA PW YNG BARU
    $update = $db->prepare("UPDATE users SET password = ? WHERE id = ?");

    if ($update->execute([$hashBaru, $userId])) {
        kirim([
            'status' => 'sukses',
            'pesan'  => 'Password berhasil diperbarui'
        ]); // JIKA BENAR
    }

    kirim([
        'status' => 'error',
        'pesan'  => 'Gagal memperbarui password'
    ], 500); // JIKA SALAH 
}

// PERMINTAAN PROFIL PENGGUNA
function tangani_me(PDO $db, array $claims): void
{
    // MENGAMBIL DATA PENGGUNA DARI DB
    $stmt = $db->prepare('SELECT id, nama, username, email, role FROM users WHERE id = ? LIMIT 1');
    $stmt->execute([(int) $claims['sub']]);
    $user = $stmt->fetch();

    // MEMERIKSA KEBERADAAN AKUN 
    if (!$user) {
        kirim(['status' => 'error', 'pesan' => 'Token tidak valid atau tidak ada'], 401); // TIDAK DI TEMUKAN 
    }

    kirim([
        'status' => 'sukses',
        'data'   => [
            'id'       => (int) $user['id'],
            'nama'     => $user['nama'],
            'username' => $user['username'],
            'email'    => $user['email'],
            'role'     => $user['role'],
            'iat'      => (int) $claims['iat'],
            'exp'      => (int) $claims['exp'],
        ],
    ], 200); // JIKA ADA DATANYA 
}

// UNTUK MEMERIKSA DAN MEMBATASI PERMINTAAN LOGIN 
function cek_rate_limit_login(string $key, int $maks = 5, int $window = 60): void
{
    // MENENTUKAN LOKASI PENYIMPANAN SEMENTARA
    $dir = sys_get_temp_dir() . '/klub_login_rl';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }

    // MEMBUAT NAMA FILE BERDASARKAN KEY
    $file = $dir . '/' . hash('sha256', $key) . '.json';
    $now  = time();
    $hits = [];

    // MEMBACA RIWAYAT PERCOBAAN LOGIN
    if (is_file($file)) {
        $data = json_decode((string) file_get_contents($file), true);
        if (is_array($data)) {
            $hits = array_values(array_filter($data, fn($t) => ($now - (int) $t) < $window));
        }
    }

    // MEMERIKSA BATASAN LOGIN
    if (count($hits) >= $maks) {
        header('Retry-After: ' . $window);
        kirim(['status' => 'error', 'pesan' => 'Terlalu banyak percobaan login. Coba lagi nanti.'], 429);
    }

    // MENYIMPAN PERCOBAAN LOGIN
    $hits[] = $now;
    file_put_contents($file, json_encode($hits), LOCK_EX);
}

// UNTUK MENGHAPUS CATATAN PERCOBAAN LOGIN SETELAH BERHASIL
function reset_rate_limit_login(string $key): void
{
    $file = sys_get_temp_dir() . '/klub_login_rl/' . hash('sha256', $key) . '.json'; // Menentukan lokasi file berdasarkan key yang sama seperti fungsi sebelumnya
    if (is_file($file)) {
        @unlink($file);
    }
}
