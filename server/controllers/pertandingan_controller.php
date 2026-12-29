<?php
// =====================================================================
// controllers/pertandingan_controller.php
// Menangani CRUD /pertandingan, kepemilikan created_by, state machine
// status (usulan/terjadwal/selesai/ditolak), dan GET /pertandingan/{id}/cuaca
// =====================================================================

function tangani_pertandingan(PDO $db, array $pengguna, string $method, ?string $id, ?string $aksi, $input): void
{
    $id     = ($id === '') ? null : $id;
    $role   = $pengguna['role'] ?? 'anggota';
    $userId = (int) ($pengguna['sub'] ?? $pengguna['id'] ?? 0);

    // GET /pertandingan/{id}/cuaca
    if ($method === 'GET' && $id !== null && ctype_digit($id) && $aksi === 'cuaca') {
        tangani_cuaca_pertandingan($db, $pengguna, (int) $id);
    }

    if ($id !== null && !ctype_digit($id)) {
        kirim(['status' => 'error', 'pesan' => 'ID harus berupa angka'], 400);
    }

    // GET /pertandingan (semua role bisa melihat daftar pertandingan & usulan)
    if ($method === 'GET' && $id === null) {
        $p = ambil_params_list([
            'id'           => 'p.id',
            'tanggal_main' => 'p.tanggal_main',
            'status'       => 'p.status',
            'lawan'        => 'p.lawan',
            'klub'         => 'k.nama_klub',
        ], '-tanggal_main');

        $where  = [];
        $params = [];

        if ($p['q'] !== '') {
            $where[]  = '(k.nama_klub LIKE ? OR p.lawan LIKE ? OR p.lokasi LIKE ?)';
            $like     = '%' . $p['q'] . '%';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }

        $sqlWhere = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

        $stmtCount = $db->prepare(
            "SELECT COUNT(*)
             FROM pertandingan p
             JOIN klub k ON k.id = p.klub_id
             {$sqlWhere}"
        );
        $stmtCount->execute($params);
        $total = (int) $stmtCount->fetchColumn();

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

    // GET /pertandingan/{id}
    if ($method === 'GET' && $id !== null && $aksi === null) {
        $stmt = $db->prepare(
            "SELECT p.*, k.kode_klub, k.nama_klub, u.username AS dibuat_oleh
             FROM pertandingan p
             JOIN klub k ON k.id = p.klub_id
             LEFT JOIN users u ON u.id = p.created_by
             WHERE p.id = ? LIMIT 1"
        );
        $stmt->execute([(int) $id]);
        $row = $stmt->fetch();

        if (!$row) {
            kirim(['status' => 'error', 'pesan' => 'Pertandingan tidak ditemukan'], 404);
        }
        cek_akses_pertandingan($pengguna, $row, false);
        kirim(['status' => 'sukses', 'data' => $row]);
    }

    // POST /pertandingan
    if ($method === 'POST' && $id === null) {
        if (!is_array($input)) {
            kirim(['status' => 'error', 'pesan' => 'Kirim data dalam format JSON'], 400);
        }

        foreach (['klub_id', 'lawan', 'tanggal_main', 'lokasi'] as $field) {
            if (!isset($input[$field]) || trim((string) $input[$field]) === '') {
                kirim(['status' => 'error', 'pesan' => "Field $field wajib diisi"], 422);
            }
        }

        if ($userId <= 0) {
            kirim(['status' => 'error', 'pesan' => 'Token tidak memuat identitas pengguna'], 401);
        }

        $klubId  = (int) $input['klub_id'];
        $cekKlub = $db->prepare("SELECT id, latitude, longitude FROM klub WHERE id = ? LIMIT 1");
        $cekKlub->execute([$klubId]);
        $klub = $cekKlub->fetch();
        if (!$klub) {
            kirim(['status' => 'error', 'pesan' => 'Klub referensi tidak ditemukan'], 404);
        }

        $isStaff    = in_array($role, ['admin', 'pengurus'], true);
        $statusAwal = 'usulan';
        if ($isStaff && !empty($input['status'])) {
            if (!in_array($input['status'], ['usulan', 'terjadwal', 'selesai', 'ditolak'], true)) {
                kirim(['status' => 'error', 'pesan' => 'Status tidak valid'], 422);
            }
            $statusAwal = $input['status'];
        }

        $tglMain = str_replace('T', ' ', trim((string) $input['tanggal_main']));
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $tglMain)) {
            $tglMain .= ':00';
        }

        $lat = (isset($input['latitude']) && $input['latitude'] !== '')
            ? (float) $input['latitude']
            : (float) ($klub['latitude'] ?? -6.993200);
        $lon = (isset($input['longitude']) && $input['longitude'] !== '')
            ? (float) $input['longitude']
            : (float) ($klub['longitude'] ?? 110.420300);

        $stmt = $db->prepare(
            "INSERT INTO pertandingan
                (klub_id, lawan, tanggal_main, lokasi, latitude, longitude, status, catatan, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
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

        kirim([
            'status' => 'sukses',
            'pesan'  => 'Pertandingan disimpan',
            'id'     => (int) $db->lastInsertId(),
        ], 201);
    }

    // PUT / PATCH /pertandingan/{id}
    if (($method === 'PUT' || $method === 'PATCH') && $id !== null && $aksi === null) {
        if (!is_array($input)) {
            kirim(['status' => 'error', 'pesan' => 'Kirim data dalam format JSON'], 400);
        }

        $matchId = (int) $id;
        $stmt    = $db->prepare("SELECT * FROM pertandingan WHERE id = ? LIMIT 1");
        $stmt->execute([$matchId]);
        $match = $stmt->fetch();

        if (!$match) {
            kirim(['status' => 'error', 'pesan' => 'Pertandingan tidak ditemukan'], 404);
        }

        cek_akses_pertandingan($pengguna, $match, true);
        $isStaff = in_array($role, ['admin', 'pengurus'], true);

        $statusBaru = $match['status'];
        if ($isStaff && isset($input['status'])) {
            if (!in_array($input['status'], ['usulan', 'terjadwal', 'selesai', 'ditolak'], true)) {
                kirim(['status' => 'error', 'pesan' => 'Status tidak valid'], 422);
            }
            $statusBaru = $input['status'];
        }

        $skorKlub = $match['skor_klub'];
        if ($isStaff && array_key_exists('skor_klub', $input)) {
            if ($input['skor_klub'] !== null && (!is_numeric($input['skor_klub']) || (int) $input['skor_klub'] < 0)) {
                kirim(['status' => 'error', 'pesan' => 'Skor klub tidak valid'], 422);
            }
            $skorKlub = $input['skor_klub'] === null ? null : (int) $input['skor_klub'];
        }

        $skorLawan = $match['skor_lawan'];
        if ($isStaff && array_key_exists('skor_lawan', $input)) {
            if ($input['skor_lawan'] !== null && (!is_numeric($input['skor_lawan']) || (int) $input['skor_lawan'] < 0)) {
                kirim(['status' => 'error', 'pesan' => 'Skor lawan tidak valid'], 422);
            }
            $skorLawan = $input['skor_lawan'] === null ? null : (int) $input['skor_lawan'];
        }

        $tglMain = $match['tanggal_main'];
        if (isset($input['tanggal_main']) && trim((string) $input['tanggal_main']) !== '') {
            $tglMain = str_replace('T', ' ', trim((string) $input['tanggal_main']));
            if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $tglMain)) {
                $tglMain .= ':00';
            }
        }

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

    // DELETE /pertandingan/{id}
    if ($method === 'DELETE' && $id !== null && $aksi === null) {
        $matchId = (int) $id;
        $stmt    = $db->prepare("SELECT created_by, status FROM pertandingan WHERE id = ? LIMIT 1");
        $stmt->execute([$matchId]);
        $match = $stmt->fetch();

        if (!$match) {
            kirim(['status' => 'error', 'pesan' => 'Pertandingan tidak ditemukan'], 404);
        }

        cek_akses_pertandingan($pengguna, $match, true);
        $db->prepare("DELETE FROM pertandingan WHERE id = ?")->execute([$matchId]);
        kirim(['status' => 'sukses', 'pesan' => 'Pertandingan dihapus']);
    }

    kirim(['status' => 'error', 'pesan' => 'Method tidak diizinkan'], 405);
}

function cek_akses_pertandingan(array $user, array $row, bool $forWrite = false): void
{
    $role = $user['role'] ?? 'anggota';
    if ($role === 'admin' || $role === 'pengurus') {
        return;
    }

    $isOwner = (int) ($row['created_by'] ?? 0) === (int) ($user['sub'] ?? 0);
    if (!$isOwner) {
        kirim(['status' => 'error', 'pesan' => 'Akses ditolak: bukan data milik Anda'], 403);
    }

    if ($forWrite && strtolower((string) ($row['status'] ?? '')) !== 'usulan') {
        kirim(['status' => 'error', 'pesan' => 'Akses ditolak: usulan sudah diproses'], 403);
    }
}

function tangani_cuaca_pertandingan(PDO $db, array $pengguna, int $id): void
{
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

    $lat = (float) ($match['latitude'] ?? 0);
    $lon = (float) ($match['longitude'] ?? 0);
    if ($lat == 0.0 && $lon == 0.0) {
        [$lat, $lon] = petakan_koordinat_lokasi((string) $match['lokasi']);
    }

    $baseUrl = rtrim((string) (getenv('OPENMETEO_URL') ?: getenv('WEATHER_API_BASE') ?: 'https://api.open-meteo.com/v1/forecast'), '?');
    $timeout = max(1, min(5, (int) (getenv('API_TIMEOUT_SECONDS') ?: 5)));
    $ttl     = max(60, (int) (getenv('API_CACHE_TTL_SECONDS') ?: 900));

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

    $current = is_array($hasil['data']['current'] ?? null) ? $hasil['data']['current'] : [];
    $suhu    = isset($current['temperature_2m']) ? (float) $current['temperature_2m'] : null;
    $hujan   = isset($current['precipitation']) ? (float) $current['precipitation'] : 0.0;
    $angin   = isset($current['wind_speed_10m']) ? (float) $current['wind_speed_10m'] : 0.0;
    $kode    = isset($current['weather_code']) ? (int) $current['weather_code'] : -1;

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

function petakan_koordinat_lokasi(string $lokasi): array
{
    $l = strtolower($lokasi);
    if (str_contains($l, 'jakarta')) return [-6.2088, 106.8456, 'Jakarta'];
    if (str_contains($l, 'bandung')) return [-6.9175, 107.6191, 'Bandung'];
    if (str_contains($l, 'surabaya')) return [-7.2575, 112.7521, 'Surabaya'];
    return [-6.9932, 110.4203, 'Semarang'];
}

function deskripsi_cuaca_wmo(int $code): string
{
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
