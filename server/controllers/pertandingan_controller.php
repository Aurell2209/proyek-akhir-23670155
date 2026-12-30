<?php
// =====================================================================
// controllers/pertandingan_controller.php
// Menangani CRUD /pertandingan, kepemilikan created_by, state machine
// status (usulan/terjadwal/selesai/ditolak), dan GET /pertandingan/{id}/cuaca
// =====================================================================

// MENANGANI SEMUA REQUEST /pertandingan
function tangani_pertandingan(PDO $db, array $pengguna, string $method, ?string $id, ?string $aksi, $input): void
{
    $id     = ($id === '') ? null : $id;
    $role   = $pengguna['role'] ?? 'anggota';
    $userId = (int) ($pengguna['sub'] ?? $pengguna['id'] ?? 0); // mengambil ID pengguna dari klaim JWT sub. Jika tidak ada, mengambil $pengguna['id']

    // mengambil cuaca pertandingan tertentu dengan id(GET /pertandingan/{id}/cuaca)
    if ($method === 'GET' && $id !== null && ctype_digit($id) && $aksi === 'cuaca') {
        tangani_cuaca_pertandingan($db, $pengguna, (int) $id);
    }

    // validasi id pertandingan
    if ($id !== null && !ctype_digit($id)) {
        kirim(['status' => 'error', 'pesan' => 'ID harus berupa angka'], 400);
    }

    // seluruh data pertandingan (GET /pertandingan (semua role bisa melihat daftar pertandingan & usulan))
    if ($method === 'GET' && $id === null) {
        // mengambil parameter query string untuk filter, sort, dan pagination
        $p = ambil_params_list([
            'id'           => 'p.id',
            'tanggal_main' => 'p.tanggal_main',
            'status'       => 'p.status',
            'lawan'        => 'p.lawan',
            'klub'         => 'k.nama_klub',
        ], '-tanggal_main');

        // menyiapkan kondisi WHERE dan parameter untuk query
        $where  = [];
        $params = [];

        // mencari dengan kata kunci di nama klub, lawan, atau lokasi
        if ($p['q'] !== '') {
            $where[]  = '(k.nama_klub LIKE ? OR p.lawan LIKE ? OR p.lokasi LIKE ?)';
            $like     = '%' . $p['q'] . '%';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }

        // membuat kondisi WHERE untuk filter status pertandingan
        $sqlWhere = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

        // menghitung total pertandingan yang sesuai filter
        $stmtCount = $db->prepare(
            "SELECT COUNT(*)
             FROM pertandingan p
             JOIN klub k ON k.id = p.klub_id
             {$sqlWhere}"
        );
        $stmtCount->execute($params);
        $total = (int) $stmtCount->fetchColumn();

        // mengambil data pertandingan
        $sql = "SELECT p.id, p.klub_id, k.kode_klub, k.nama_klub, p.lawan, p.tanggal_main,
                       p.lokasi, p.latitude, p.longitude, p.status, p.skor_klub, p.skor_lawan,
                       p.catatan, p.created_by, u.username AS dibuat_oleh
                FROM pertandingan p
                JOIN klub k ON k.id = p.klub_id
                LEFT JOIN users u ON u.id = p.created_by
                {$sqlWhere}
                ORDER BY {$p['order_sql']}
                LIMIT ? OFFSET ?";
        $stmt = $db->prepare($sql);
        $idx  = 1;
        foreach ($params as $val) {
            $stmt->bindValue($idx++, $val, is_int($val) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->bindValue($idx++, (int) $p['limit'], PDO::PARAM_INT);
        $stmt->bindValue($idx++, (int) $p['offset'], PDO::PARAM_INT);
        $stmt->execute();

        // mengirim response JSON
        kirim([
            'status' => 'sukses',
            'data'   => $stmt->fetchAll(),
            'meta'   => [
                'page'        => $p['page'],
                'limit'       => $p['limit'],
                'total'       => $total,
                'total_pages' => (int) ceil($total / max(1, $p['limit'])),
            ],
        ], 200);
    }

    // memeriksa permintaan get berdasarkan id (GET /pertandingan/{id})
    if ($method === 'GET' && $id !== null && $aksi === null) {

        // mengambil data pertandingan berdasarkan id
        $stmt = $db->prepare(
            "SELECT p.*, k.kode_klub, k.nama_klub, u.username AS dibuat_oleh
             FROM pertandingan p
             JOIN klub k ON k.id = p.klub_id
             LEFT JOIN users u ON u.id = p.created_by
             WHERE p.id = ? LIMIT 1"
        );
        $stmt->execute([(int) $id]);
        $row = $stmt->fetch();

        // jika pertandingan tidak ditemukan, kirim response error 404
        if (!$row) {
            kirim(['status' => 'error', 'pesan' => 'Pertandingan tidak ditemukan'], 404);
        }

        // memeriksa akses pengguna terhadap pertandingan (apakah dia admin/pengurus atau pemilik usulan)
        cek_akses_pertandingan($pengguna, $row, false);
        kirim(['status' => 'sukses', 'data' => $row]);
    }

    // Menambah data pertandingan (POST /pertandingan)
    if ($method === 'POST' && $id === null) {
        if (!is_array($input)) {
            kirim(['status' => 'error', 'pesan' => 'Kirim data dalam format JSON'], 400);
        }

        // validasi input wajib
        foreach (['klub_id', 'lawan', 'tanggal_main', 'lokasi'] as $field) {
            if (!isset($input[$field]) || trim((string) $input[$field]) === '') {
                kirim(['status' => 'error', 'pesan' => "Field $field wajib diisi"], 422);
            }
        }

        // validasi id pengguna dari token JWT
        if ($userId <= 0) {
            kirim(['status' => 'error', 'pesan' => 'Token tidak memuat identitas pengguna'], 401);
        }

        // validasi klub referensi
        $klubId  = (int) $input['klub_id'];
        $cekKlub = $db->prepare("SELECT id, latitude, longitude FROM klub WHERE id = ? LIMIT 1");
        $cekKlub->execute([$klubId]);
        $klub = $cekKlub->fetch();
        if (!$klub) {
            kirim(['status' => 'error', 'pesan' => 'Klub referensi tidak ditemukan'], 404);
        }

        // menentukan status awal pertandingan berdasarkan peran pengguna
        $isStaff    = in_array($role, ['admin', 'pengurus'], true);
        $statusAwal = 'usulan';
        if ($isStaff && !empty($input['status'])) {
            if (!in_array($input['status'], ['usulan', 'terjadwal', 'selesai', 'ditolak'], true)) {
                kirim(['status' => 'error', 'pesan' => 'Status tidak valid'], 422);
            }
            $statusAwal = $input['status'];
        }

        // memproses tanggal pertandingan, menambahkan detik jika formatnya hanya sampai menit
        $tglMain = str_replace('T', ' ', trim((string) $input['tanggal_main']));
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $tglMain)) {
            $tglMain .= ':00';
        }

        // menentukan koordinat latitude dan longitude, menggunakan default dari klub jika tidak diberikan
        $lat = (isset($input['latitude']) && $input['latitude'] !== '')
            ? (float) $input['latitude']
            : (float) ($klub['latitude'] ?? -6.993200);
        $lon = (isset($input['longitude']) && $input['longitude'] !== '')
            ? (float) $input['longitude']
            : (float) ($klub['longitude'] ?? 110.420300);

        // menyimpan data pertandingan ke database
        $stmt = $db->prepare(
            "INSERT INTO pertandingan
                (klub_id, lawan, tanggal_main, lokasi, latitude, longitude, status, catatan, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        // mengeksekusi query dengan parameter yang sudah divalidasi dan diproses
        $stmt->execute([
            $klubId,
            trim((string) $input['lawan']),
            $tglMain,
            trim((string) $input['lokasi']),
            $lat,
            $lon,
            $statusAwal,
            $input['catatan'] ?? null,
            $userId,
        ]);

        // mengirim response sukses dengan ID pertandingan yang baru dibuat
        kirim([
            'status' => 'sukses',
            'pesan'  => 'Pertandingan disimpan',
            'id'     => (int) $db->lastInsertId(),
        ], 201);
    }

    // Mengubah status pertandingan PUT / PATCH /pertandingan/{id}
    if (($method === 'PUT' || $method === 'PATCH') && $id !== null && $aksi === null) {
        if (!is_array($input)) {
            kirim(['status' => 'error', 'pesan' => 'Kirim data dalam format JSON'], 400);
        }

        // validasi id pertandingan
        $matchId = (int) $id;
        $stmt    = $db->prepare("SELECT * FROM pertandingan WHERE id = ? LIMIT 1");
        $stmt->execute([$matchId]);
        $match = $stmt->fetch();

        // jika pertandingan tidak ditemukan, kirim response error 404
        if (!$match) {
            kirim(['status' => 'error', 'pesan' => 'Pertandingan tidak ditemukan'], 404);
        }

        // memeriksa akses pengguna terhadap pertandingan (apakah dia admin/pengurus atau pemilik usulan)
        cek_akses_pertandingan($pengguna, $match, true);
        $isStaff = in_array($role, ['admin', 'pengurus'], true);

        // memvalidasi dan memperbarui status pertandingan jika pengguna adalah pengurus/admin
        $statusBaru = $match['status'];
        if ($isStaff && isset($input['status'])) {
            if (!in_array($input['status'], ['usulan', 'terjadwal', 'selesai', 'ditolak'], true)) {
                kirim(['status' => 'error', 'pesan' => 'Status tidak valid'], 422);
            }
            $statusBaru = $input['status'];
        }

        // memvalidasi dan memperbarui skor pertandingan jika pengguna adalah pengurus/admin
        $skorKlub = $match['skor_klub'];
        if ($isStaff && array_key_exists('skor_klub', $input)) {
            if ($input['skor_klub'] !== null && (!is_numeric($input['skor_klub']) || (int) $input['skor_klub'] < 0)) {
                kirim(['status' => 'error', 'pesan' => 'Skor klub tidak valid'], 422);
            }
            $skorKlub = $input['skor_klub'] === null ? null : (int) $input['skor_klub'];
        }

        // memvalidasi dan memperbarui skor lawan pertandingan jika pengguna adalah pengurus/admin
        $skorLawan = $match['skor_lawan'];
        if ($isStaff && array_key_exists('skor_lawan', $input)) {
            if ($input['skor_lawan'] !== null && (!is_numeric($input['skor_lawan']) || (int) $input['skor_lawan'] < 0)) {
                kirim(['status' => 'error', 'pesan' => 'Skor lawan tidak valid'], 422);
            }
            $skorLawan = $input['skor_lawan'] === null ? null : (int) $input['skor_lawan'];
        }

        // memvalidasi dan memperbarui tanggal pertandingan
        $tglMain = $match['tanggal_main'];
        if (isset($input['tanggal_main']) && trim((string) $input['tanggal_main']) !== '') {
            $tglMain = str_replace('T', ' ', trim((string) $input['tanggal_main']));
            if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $tglMain)) {
                $tglMain .= ':00';
            }
        }

        // memperbarui data pertandingan di database
        $stmt = $db->prepare(
            "UPDATE pertandingan
             SET lawan = ?, tanggal_main = ?, lokasi = ?,
                 skor_klub = ?, skor_lawan = ?, status = ?, catatan = ?
             WHERE id = ?"
        );
        $stmt->execute([
            trim((string) ($input['lawan'] ?? $match['lawan'])),
            $tglMain,
            trim((string) ($input['lokasi'] ?? $match['lokasi'])),
            $skorKlub,
            $skorLawan,
            $statusBaru,
            $input['catatan'] ?? $match['catatan'],
            $matchId,
        ]);

        kirim(['status' => 'sukses', 'pesan' => 'Pertandingan diperbarui']);
    }

    // menghapus pertandingan DELETE /pertandingan/{id}
    if ($method === 'DELETE' && $id !== null && $aksi === null) {
        $matchId = (int) $id;
        // mengambil data pertandingan untuk memeriksa kepemilikan dan status
        $stmt    = $db->prepare("SELECT created_by, status FROM pertandingan WHERE id = ? LIMIT 1");
        $stmt->execute([$matchId]);
        $match = $stmt->fetch();

        if (!$match) {
            kirim(['status' => 'error', 'pesan' => 'Pertandingan tidak ditemukan'], 404);
        }

        // memeriksa akses pengguna terhadap pertandingan (apakah dia admin/pengurus)
        cek_akses_pertandingan($pengguna, $match, true);
        $db->prepare("DELETE FROM pertandingan WHERE id = ?")->execute([$matchId]);
        kirim(['status' => 'sukses', 'pesan' => 'Pertandingan dihapus']);
    }

    kirim(['status' => 'error', 'pesan' => 'Method tidak diizinkan'], 405);
}

// memeriksa akses pengguna terhadap pertandingan berdasarkan peran dan kepemilikan
function cek_akses_pertandingan(array $user, array $row, bool $forWrite = false): void
{
    // jika pengguna adalah admin atau pengurus, akses diizinkan
    $role = $user['role'] ?? 'anggota';
    if ($role === 'admin' || $role === 'pengurus') {
        return;
    }

    // jika bukan admin/pengurus, periksa apakah pengguna adalah pemilik data (created_by)
    $isOwner = (int) ($row['created_by'] ?? 0) === (int) ($user['sub'] ?? 0);
    if (!$isOwner) {
        kirim(['status' => 'error', 'pesan' => 'Akses ditolak: bukan data milik Anda'], 403);
    }

    // jika untuk menulis (update/delete) dan status bukan 'usulan', akses ditolak
    if ($forWrite && strtolower((string) ($row['status'] ?? '')) !== 'usulan') {
        kirim(['status' => 'error', 'pesan' => 'Akses ditolak: usulan sudah diproses'], 403);
    }
}

// mengambil data cuaca pertandingan berdasarkan id pertandingan
function tangani_cuaca_pertandingan(PDO $db, array $pengguna, int $id): void
{
    // mengambil data pertandingan berdasarkan id
    $stmt = $db->prepare(
        'SELECT p.id, p.klub_id, k.nama_klub, p.lawan, p.tanggal_main,
                p.lokasi, p.latitude, p.longitude, p.status, p.created_by
         FROM pertandingan p
         JOIN klub k ON k.id = p.klub_id
         WHERE p.id = ? LIMIT 1'
    );
    $stmt->execute([$id]);
    $match = $stmt->fetch();

    if (!$match) {
        kirim(['status' => 'error', 'pesan' => 'Pertandingan tidak ditemukan'], 404);
    }

    // mengambil koordinat latitude dan longitude pertandingan dari database, 
    // lalu mencari koordinat berdasarkan nama lokasi jika koordinat belum tersedia
    $lat = (float) ($match['latitude'] ?? 0);
    $lon = (float) ($match['longitude'] ?? 0);
    if ($lat == 0.0 && $lon == 0.0) {
        [$lat, $lon] = petakan_koordinat_lokasi((string) $match['lokasi']);
    }

    // menyiapkan URL API cuaca eksternal (Open-Meteo) dengan parameter latitude, longitude, dan timezone
    $baseUrl = rtrim((string) (getenv('OPENMETEO_URL') ?: getenv('WEATHER_API_BASE') ?: 'https://api.open-meteo.com/v1/forecast'), '?');
    $timeout = max(1, min(5, (int) (getenv('API_TIMEOUT_SECONDS') ?: 5)));
    $ttl     = max(60, (int) (getenv('API_CACHE_TTL_SECONDS') ?: 900));

    // membangun query string untuk request ke API Open-Meteo
    $query = http_build_query([
        'latitude'  => $lat,
        'longitude' => $lon,
        'current'   => 'temperature_2m,precipitation,weather_code,wind_speed_10m',
        'timezone'  => 'Asia/Jakarta',
    ]);
    $url = "{$baseUrl}?{$query}";

    // Selaraskan cache key dengan entry yang sudah ada di api_cache
    $cacheKey = 'openmeteo_' . round($lat, 3) . '_' . round($lon, 3);
    $hasil    = ambil_json_dengan_cache($db, $cacheKey, 'open-meteo', $url, $ttl, $timeout);

    if (!$hasil['ok']) {
        kirim([
            'status' => 'error',
            'pesan'  => 'Layanan cuaca eksternal sedang tidak tersedia',
            'sumber' => 'Open-Meteo (https://open-meteo.com/)',
            'detail' => $hasil['error'] ?? 'Timeout atau gagal terhubung',
        ], 503);
    }

    // memetakan data cuaca dari hasil API ke variabel yang lebih mudah digunakan
    $current = is_array($hasil['data']['current'] ?? null) ? $hasil['data']['current'] : [];
    $suhu    = isset($current['temperature_2m']) ? (float) $current['temperature_2m'] : null;
    $hujan   = isset($current['precipitation']) ? (float) $current['precipitation'] : 0.0;
    $angin   = isset($current['wind_speed_10m']) ? (float) $current['wind_speed_10m'] : 0.0;
    $kode    = isset($current['weather_code']) ? (int) $current['weather_code'] : -1;

    // menentukan deskripsi kondisi cuaca berdasarkan kode WMO dan apakah kondisi layak untuk pertandingan
    $kondisi = deskripsi_cuaca_wmo($kode);
    $layak   = ($hujan < 2.0 && $angin < 40.0);

    kirim([
        'status' => 'sukses',
        'pesan'  => 'Data cuaca pertandingan berhasil diproses',
        'sumber' => $hasil['sumber'],
        'stale'  => !empty($hasil['stale']),
        'data'   => [
            'pertandingan_id' => (int) $match['id'],
            'pertandingan'    => $match['nama_klub'] . ' vs ' . $match['lawan'],
            'tanggal_main'    => $match['tanggal_main'],
            'lokasi'          => $match['lokasi'],
            'latitude'        => $lat,
            'longitude'       => $lon,
            'suhu_c'          => $suhu,
            'curah_hujan_mm'  => $hujan,
            'kecepatan_angin' => $angin,
            'kondisi'         => $kondisi,
            'layak_bertanding'  => $layak,
            'rekomendasi'     => $layak ? 'Kondisi cukup kondusif untuk laga' : 'Waspada hujan/angin, siapkan jadwal cadangan',
        ],
        'meta_api' => [
            'penyedia'      => 'Open-Meteo',
            'dokumentasi'   => 'https://open-meteo.com/',
            'mode_data'     => $hasil['sumber'],
            'timeout_detik' => $timeout,
        ],
    ], 200);
}

// memetakan nama lokasi ke koordinat latitude dan longitude (default jika tidak ditemukan)
function petakan_koordinat_lokasi(string $lokasi): array
{
    // memetakan lokasi ke koordinat (latitude, longitude) dan nama lokasi yang lebih umum
    $l = strtolower($lokasi);
    if (str_contains($l, 'jakarta')) return [-6.2088, 106.8456, 'Jakarta'];
    if (str_contains($l, 'bandung')) return [-6.9175, 107.6191, 'Bandung'];
    if (str_contains($l, 'surabaya')) return [-7.2575, 112.7521, 'Surabaya'];
    return [-6.9932, 110.4203, 'Semarang'];
}

// mengembalikan deskripsi kondisi cuaca berdasarkan kode WMO (World Meteorological Organization)
function deskripsi_cuaca_wmo(int $code): string
{
    // mengembalikan deskripsi kondisi cuaca berdasarkan kode WMO (World Meteorological Organization)
    return match (true) {
        $code === 0                  => 'Cerah',
        in_array($code, [1, 2, 3])   => 'Berawan / Sebagian berawan',
        in_array($code, [45, 48])    => 'Berkabut',
        in_array($code, [51, 53, 55]) => 'Gerimis',
        in_array($code, [61, 63, 65]) => 'Hujan',
        in_array($code, [80, 81, 82]) => 'Hujan lokal',
        $code >= 95                  => 'Badai petir',
        default                      => 'Tidak diketahui',
    };
}
