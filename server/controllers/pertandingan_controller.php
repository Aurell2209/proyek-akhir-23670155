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

        // memvalidasi dan memperbarui lokasi pertandingan
        $lokasiBaru    = trim((string) ($input['lokasi'] ?? $match['lokasi']));
        $lokasiBerubah = (strtolower($lokasiBaru) !== strtolower((string) $match['lokasi']));

        if ($lokasiBaru === '') {
            kirim(['status' => 'error', 'pesan' => 'Lokasi tidak boleh kosong'], 422);
        }

        // Jika latitude/longitude tidak dikirim eksplisit dan lokasi berubah, kosongkan ke NULL
        $latBaru = array_key_exists('latitude', $input)
            ? ($input['latitude'] === null || $input['latitude'] === '' ? null : (float) $input['latitude'])
            : ($lokasiBerubah ? null : $match['latitude']);

        // Jika latitude/longitude tidak dikirim eksplisit dan lokasi berubah, kosongkan ke NULL
        $lonBaru = array_key_exists('longitude', $input)
            ? ($input['longitude'] === null || $input['longitude'] === '' ? null : (float) $input['longitude'])
            : ($lokasiBerubah ? null : $match['longitude']);

        // memperbarui data pertandingan di database
        $stmt = $db->prepare(
            "UPDATE pertandingan
            SET lawan = ?, tanggal_main = ?, lokasi = ?, latitude = ?, longitude = ?,
                skor_klub = ?, skor_lawan = ?, status = ?, catatan = ?
            WHERE id = ?"
        );
        $stmt->bindValue(1, trim((string) ($input['lawan'] ?? $match['lawan'])), PDO::PARAM_STR);
        $stmt->bindValue(2, $tglMain, PDO::PARAM_STR);
        $stmt->bindValue(3, $lokasiBaru, PDO::PARAM_STR);
        $stmt->bindValue(4, $latBaru, $latBaru === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(5, $lonBaru, $lonBaru === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(6, $skorKlub, $skorKlub === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(7, $skorLawan, $skorLawan === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(8, $statusBaru, PDO::PARAM_STR);
        $stmt->bindValue(9, $input['catatan'] ?? $match['catatan'], ($input['catatan'] ?? $match['catatan']) === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(10, $matchId, PDO::PARAM_INT);
        $stmt->execute();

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

    // memeriksa akses pengguna terhadap pertandingan (apakah dia admin/pengurus atau pemilik usulan)
    $baseUrl = rtrim((string) (getenv('OPENMETEO_URL') ?: getenv('WEATHER_API_BASE') ?: 'https://api.open-meteo.com/v1/forecast'), '?');
    $timeout = max(1, min(5, (int) (getenv('API_TIMEOUT_SECONDS') ?: 5)));
    $ttl     = max(60, (int) (getenv('API_CACHE_TTL_SECONDS') ?: 120));

    // menentukan koordinat latitude dan longitude, jika kosong atau default Semarang, lakukan geocode otomatis
    $lat = ($match['latitude'] !== null && $match['latitude'] !== '') ? (float) $match['latitude'] : null;
    $lon = ($match['longitude'] !== null && $match['longitude'] !== '') ? (float) $match['longitude'] : null;

    // memeriksa apakah lokasi pertandingan default Semarang (lat/lon sekitar -6.9932, 110.4203) dan tidak mengandung kata "semarang" atau "jatidiri"
    $lokasiStr = (string) $match['lokasi'];
    $lokasiLower = strtolower($lokasiStr);
    $isDefaultSemarang = (
        $lat !== null && $lon !== null &&
        abs($lat - (-6.9932)) < 0.02 && abs($lon - 110.4203) < 0.02 &&
        !str_contains($lokasiLower, 'semarang') &&
        !str_contains($lokasiLower, 'jatidiri')
    );

    // geocode otomatis jika koordinat kosong, (0,0), atau masih nyangkut di default Semarang
    if ($lat === null || $lon === null || ($lat == 0.0 && $lon == 0.0) || $isDefaultSemarang) {
        $geo = geocoding_lokasi_open_meteo($db, $lokasiStr, $timeout, max(3600, $ttl));
        if ($geo !== null) {
            $lat = $geo['latitude'];
            $lon = $geo['longitude'];
            $upd = $db->prepare('UPDATE pertandingan SET latitude = ?, longitude = ? WHERE id = ?');
            $upd->execute([$lat, $lon, $id]);
        } else {
            [$lat, $lon] = petakan_koordinat_lokasi($lokasiStr);
        }
    }

    $query = http_build_query([
        'latitude'  => $lat,
        'longitude' => $lon,
        'current'   => 'temperature_2m,precipitation,weather_code,wind_speed_10m',
        'timezone'  => 'auto',
    ]);
    $url = "{$baseUrl}?{$query}";

    // menggunakan cache untuk mengurangi beban API eksternal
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

    // mengekstrak data cuaca dari hasil API
    $current = is_array($hasil['data']['current'] ?? null) ? $hasil['data']['current'] : [];
    $suhu    = isset($current['temperature_2m']) ? (float) $current['temperature_2m'] : null;
    $hujan   = isset($current['precipitation']) ? (float) $current['precipitation'] : 0.0;
    $angin   = isset($current['wind_speed_10m']) ? (float) $current['wind_speed_10m'] : 0.0;
    $kode    = isset($current['weather_code']) ? (int) $current['weather_code'] : -1;

    $kondisi = deskripsi_cuaca_wmo($kode);
    $layak   = ($hujan < 2.0 && $angin < 40.0);

    // mengirim response JSON dengan data cuaca pertandingan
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

// mencari koordinat otomatis lewat Open-Meteo Geocoding API (dengan cache di api_cache)
function geocoding_lokasi_open_meteo(PDO $db, string $lokasi, int $timeout, int $ttl): ?array
{
    // membersihkan input lokasi
    $bersih = trim($lokasi);
    if ($bersih === '') {
        return null;
    }

    // Hint konteks kota/negara untuk nama stadion yang sering ambigu di geocoding
    $lower = strtolower($bersih);
    $hints = [
        'anfield'         => ['Liverpool', 'United Kingdom'],
        'bernabeu'        => ['Madrid', 'Spain'],
        'santiago bernab' => ['Madrid', 'Spain'],
        'old trafford'    => ['Manchester', 'United Kingdom'],
        'camp nou'        => ['Barcelona', 'Spain'],
        'san siro'        => ['Milan', 'Italy'],
        'jatidiri'        => ['Semarang', 'Indonesia'],
        'gbk'             => ['Jakarta', 'Indonesia'],
        'gelora bung kar' => ['Jakarta', 'Indonesia'],
    ];

    // jika ada hint yang cocok, nama kota/negara ikut ditambahkan
    $kandidat = [$bersih];
    $bagian   = array_map('trim', explode(',', $bersih));
    if (count($bagian) > 1) {
        $kandidat[] = $bagian[0];
        $kandidat[] = $bagian[0] . ' ' . end($bagian);
    }

    // membuang kata jenis tempat/stadion dari nama lokasi sebelum dikirim ke Geocoding API
    $tanpaStadion = trim((string) preg_replace('/\b(stadion|stadium|estadio|arena|lapangan)\b/i', '', $bagian[0] ?? $bersih));
    if ($tanpaStadion !== '') {
        $kandidat[] = $tanpaStadion;
    }

    // menambahkan konteks kata dari hint
    $konteksKata = [];
    foreach ($hints as $kunci => $negaraKota) {
        if (str_contains($lower, $kunci)) {
            $kandidat[]   = $negaraKota[0];
            $kandidat[]   = $kunci . ' ' . $negaraKota[0];
            $konteksKata  = array_merge($konteksKata, array_map('strtolower', $negaraKota));
        }
    }

    // menambahkan kata-kata dari bagian lokasi setelah koma sebagai konteks tambahan
    if (count($bagian) > 1) {
        for ($i = 1; $i < count($bagian); $i++) {
            $konteksKata[] = strtolower($bagian[$i]);
        }
    }

    // menyiapkan URL dasar untuk Open-Meteo Geocoding API, menggunakan variabel lingkungan jika tersedia
    $geoBase  = rtrim((string) (getenv('OPENMETEO_GEOCODING_URL') ?: 'https://geocoding-api.open-meteo.com/v1/search'), '?');
    $kandidat = array_values(array_unique(array_filter($kandidat)));

    $terbaik = null;
    $skorTerbaik = -999;

    // mencoba setiap kandidat nama lokasi untuk mendapatkan koordinat terbaik
    foreach ($kandidat as $nama) {
        $cacheKey = 'geocoding_v2_' . md5(strtolower($nama));
        $url      = $geoBase . '?' . http_build_query([
            'name'     => $nama,
            'count'    => 5,
            'language' => 'en',
            'format'   => 'json',
        ]);

        // mengambil data geocoding dari cache atau API eksternal
        $res = ambil_json_dengan_cache($db, $cacheKey, 'open-meteo-geocoding', $url, $ttl, $timeout);
        if (empty($res['ok']) || empty($res['data']['results']) || !is_array($res['data']['results'])) {
            continue;
        }

        // menilai setiap hasil geocoding untuk menentukan koordinat terbaik berdasarkan konteks kata dan nama lokasi
        foreach ($res['data']['results'] as $r) {
            if (!isset($r['latitude'], $r['longitude'])) {
                continue;
            }

            // menghitung skor kecocokan berdasarkan konteks kata dan nama lokasi
            $skor = 0;
            $haystack = strtolower(implode(' ', array_filter([
                (string) ($r['name'] ?? ''),
                (string) ($r['admin1'] ?? ''),
                (string) ($r['admin2'] ?? ''),
                (string) ($r['country'] ?? ''),
                (string) ($r['country_code'] ?? ''),
            ])));

            // menambahkan skor jika kata-kata konteks ditemukan dalam hasil geocoding
            foreach ($konteksKata as $kata) {
                $kata = trim($kata);
                if ($kata !== '' && str_contains($haystack, $kata)) {
                    $skor += 15;
                }
            }

            // Penalti ringan bila nama stadion ikonik jatuh ke koordinat Amerika Utara saat konteks UK/Eropa diminta
            $lat = (float) $r['latitude'];
            $lon = (float) $r['longitude'];
            if (str_contains($lower, 'anfield') && $lon < -20) {
                $skor -= 40;
            }

            // Sedikit utamakan hasil pertama dari query paling spesifik
            if ($nama === $bersih) {
                $skor += 5;
            }

            if ($skor > $skorTerbaik) {
                $skorTerbaik = $skor;
                $terbaik = [
                    'latitude'  => $lat,
                    'longitude' => $lon,
                    'nama'      => (string) ($r['name'] ?? $nama),
                    'negara'    => (string) ($r['country'] ?? ''),
                ];
            }
        }

        if ($terbaik !== null && $skorTerbaik >= 15) {
            break;
        }
    }

    return $terbaik;
}

// memetakan nama lokasi ke koordinat latitude dan longitude (fallback terakhir jika geocoding gagal)
function petakan_koordinat_lokasi(string $lokasi): array
{
    $l = strtolower($lokasi);
    if (str_contains($l, 'anfield') || str_contains($l, 'liverpool')) return [53.4308, -2.9608, 'Liverpool'];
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
