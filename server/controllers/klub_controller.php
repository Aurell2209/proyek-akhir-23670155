<?php
// =====================================================================
// controllers/klub_controller.php
// Menangani CRUD /klub (search, limit, offset, sort) + GET /klub/sync
// =====================================================================

// VALIDASI KLUB SEBELUM DI SIMPAN
function cek_input_klub($input): void
{
    // MEMERIKSA FORMAT INPUT
    if (!is_array($input)) {
        kirim([
            'status' => 'error',
            'pesan'  => 'Kirim data dalam format JSON'
        ], 400);
    }

    // MEMERIKSA FIELD WAJIB DI ISI
    foreach (['kode_klub', 'nama_klub', 'kota', 'tahun_berdiri', 'stadion'] as $field) {
        if (!isset($input[$field]) || trim((string) $input[$field]) === '') {
            kirim([
                'status' => 'error',
                'pesan'  => "Field $field wajib diisi"
            ], 422);
        }
    }

    // VALIDASI KODE KLUB (KLB001)
    $kode = trim((string) $input['kode_klub']);
    if (!ctype_alnum($kode)) {
        kirim([
            'status' => 'error',
            'pesan'  => 'Kode hanya boleh berupa angka dan huruf'
        ], 422);
    }

    // VALIDASI TAHUN BERDIRI
    $tahun = (int) $input['tahun_berdiri'];
    if (!is_numeric($input['tahun_berdiri']) || $tahun < 1800 || $tahun > (int) date('Y')) {
        kirim([
            'status' => 'error',
            'pesan'  => 'tahun_berdiri tidak valid'
        ], 422);
    }
}

// MENGATUR PENGURUTAN DATA KLUB 
function bangun_order_klub(array $paramsList, array $allowedColumns, string $defaultCol = 'nama_klub'): string
{
    // MENGAMBIL PARAMETER PENGURUTAN
    $raw = trim((string) ($paramsList['order_sql'] ?? ''));
    // VALIDASI FORMAT PENGURUTAN 
    if ($raw !== '' && preg_match('/^([a-zA-Z0-9_]+)\s+(ASC|DESC)$/i', $raw, $m)) {
        $col = strtolower($m[1]);
        $dir = strtoupper($m[2]);
        if (isset($allowedColumns[$col])) {
            return $allowedColumns[$col] . ' ' . $dir;
        }
    }
    return $allowedColumns[$defaultCol] . ' ASC';
}

// Fungsi ini digunakan untuk melakukan sinkronisasi data klub dari API eksternal TheSportsDB. 
// Pengguna cukup memasukkan nama klub, kemudian sistem mencari data melalui API. 
// Proses ini dilengkapi cache agar data yang pernah diambil bisa digunakan kembali ketika API sedang tidak tersedia. 
// Jadi, fitur ini memungkinkan aplikasi memperoleh data klub dari sumber eksternal tanpa harus memasukkan seluruh data secara manual
function tangani_klub(PDO $db, array $pengguna, string $method, ?string $id, ?string $aksi, $input): void
{
    $role = $pengguna['role'] ?? 'anggota';

    // MEMUAT DATA SESUAI NAMA KLUB (GET /klub/sync?nama=...)
    if ($method === 'GET' && $id === 'sync') {
        // MENGAMBIL NAMA KLUB
        $nama = trim((string) ($_GET['nama'] ?? ''));
        if ($nama === '') {
            kirim(['status' => 'error', 'pesan' => 'Parameter nama wajib diisi'], 422);
        }

        // MENGATUR KONFIGURASI API THE SPORT SDB
        $baseUrl = rtrim(
            (string) (function_exists('env_ambil') ? env_ambil('SPORTSDB_API_BASE', 'https://www.thesportsdb.com/api/v1/json/3') : 'https://www.thesportsdb.com/api/v1/json/3'),
            '/'
        ); // MEMBACA ALAMAT API
        $timeout = max(1, min(5, (int) (function_exists('env_ambil') ? env_ambil('API_TIMEOUT_SECONDS', '5') : 5))); // MENUNGGU RESPON API
        $ttl     = max(60, (int) (function_exists('env_ambil') ? env_ambil('API_CACHE_TTL_SECONDS', '900') : 900)); // WAKTU MENYIMPAN CACHE

        // MEMBUAT URL DAN CACHE KEY
        $url      = $baseUrl . '/searchteams.php?t=' . rawurlencode($nama); // MENCARI KLUB SESUAI NAMA
        $cacheKey = 'sportsdb_team_' . md5(strtolower($nama)); // MEMBUAT IDENTITAS CACHE 
        $hasil    = ambil_json_dengan_cache($db, $cacheKey, 'thesportsdb', $url, $ttl, $timeout);

        // MENANGANI KEGAGALAPN API (JIKA BELUM MEMILIKI CACHE)
        if (!$hasil['ok']) {
            kirim([
                'status'   => 'error',
                'pesan'    => 'Layanan TheSportsDB sedang tidak tersedia dan belum ada data cache tersimpan.',
                'sumber'   => 'TheSportsDB',
                'fallback' => true,
            ], 503);
        }

        // MENGAMBIL DATA KLUB DARI RESPON API
        $teams = $hasil['data']['teams'] ?? [];
        $tim   = is_array($teams) && count($teams) > 0 ? $teams[0] : null;
        $stale = !empty($hasil['stale']);

        // MENGIRIM RESPON SUKSES
        kirim([
            'status'   => 'sukses',
            'pesan'    => $stale
                ? ($hasil['pesan'] ?? 'Menampilkan data cache terakhir (offline fallback).')
                : 'Sinkronisasi TheSportsDB selesai',
            'sumber'   => $hasil['sumber'],
            'stale'    => $stale,
            'data'     => $tim,
            'meta_api' => [
                'penyedia'    => 'TheSportsDB',
                'dokumentasi' => 'https://www.thesportsdb.com/',
                'mode_data'   => $hasil['sumber'],
            ],
        ], 200);
    }

    // MENAMPILKAN DATA KLUB (GET /klub)
    if ($method === 'GET' && $id === null) {
        $allowedSort = [
            'id'            => 'id',
            'kode_klub'     => 'kode_klub',
            'nama_klub'     => 'nama_klub',
            'kota'          => 'kota',
            'tahun_berdiri' => 'tahun_berdiri',
            'stadion'       => 'stadion',
            'created_at'    => 'created_at',
        ];

        // MENGAMBIL PARAMETER DAN MEMBUAT PENGURUTAN 
        $p        = ambil_params_list($allowedSort, 'nama_klub');
        $orderSql = bangun_order_klub($p, $allowedSort, 'nama_klub');

        // MENGATUR PAGINATION 
        $page   = max(1, (int) ($p['page'] ?? 1));
        $limit  = max(1, min(100, (int) ($p['limit'] ?? 20)));
        $offset = max(0, (int) ($p['offset'] ?? (($page - 1) * $limit)));
        // MENGAMBIL KATA KUNCI PENCARIAN 
        $qRaw   = is_string($p['q'] ?? null) ? $p['q'] : (string) ($_GET['q'] ?? '');
        $q      = trim($qRaw);

        $sqlWhere    = '';
        $searchBound = [];

        // MEMBUAT KONDISI PENCARIAN (DARI - kode_klub -nama_klub - kota - stadion)
        if ($q !== '') {
            $sqlWhere    = 'WHERE (kode_klub LIKE :q1 OR nama_klub LIKE :q2 OR kota LIKE :q3 OR stadion LIKE :q4)';
            $like        = '%' . $q . '%';
            $searchBound = [
                ':q1' => $like,
                ':q2' => $like,
                ':q3' => $like,
                ':q4' => $like,
            ];
        }

        // MENGHITUNG JUMLAH SELURUH DATA YANG SESUAI KATA KUNCI
        try {
            $stmtCount = $db->prepare("SELECT COUNT(*) FROM klub {$sqlWhere}");
            foreach ($searchBound as $k => $v) {
                $stmtCount->bindValue($k, $v, PDO::PARAM_STR);
            }
            $stmtCount->execute();
            $total = (int) $stmtCount->fetchColumn();

            // MENGAMBIL DATA KLUB
            $sql = "SELECT id, kode_klub, nama_klub, kota, tahun_berdiri, stadion,
                           latitude, longitude, sportsdb_team_id, created_by, created_at, updated_at
                    FROM klub
                    {$sqlWhere}
                    ORDER BY {$orderSql}
                    LIMIT :limit OFFSET :offset";

            //MENJALANKAN QUERY DAN MENANGANI EROR (JIKA TERJADI KESALAHAN TERCATAT DI ERROR_LOG)
            $stmt = $db->prepare($sql);
            foreach ($searchBound as $k => $v) {
                $stmt->bindValue($k, $v, PDO::PARAM_STR);
            }
            $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
            $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
            $stmt->execute();
        } catch (PDOException $e) {
            error_log('[GET_KLUB_DB] ' . $e->getMessage() . ' | q=' . $q . ' | order=' . $orderSql);
            kirim(['status' => 'error', 'pesan' => 'Terjadi kesalahan pada database'], 500);
        }

        // MENGIRIM RESPON JSON
        kirim([
            'status' => 'sukses memuat data',
            'data'   => $stmt->fetchAll(),
            'meta'   => [
                'page'        => $page,
                'limit'       => $limit,
                'total'       => $total,
                'total_pages' => (int) ceil($total / max(1, $limit)),
            ],
        ], 200);
    }

    // MEMERIKSA PERMINTAAN BERDASARKAN ID (GET /klub/{id})
    if ($method === 'GET' && $id !== null && ctype_digit($id)) {
        $stmt = $db->prepare(
            'SELECT id, kode_klub, nama_klub, kota, tahun_berdiri, stadion,
                    latitude, longitude, sportsdb_team_id, created_by, created_at, updated_at
             FROM klub WHERE id = ? LIMIT 1'
        ); // MENCARI KLUB BERDASARKAN ID DAN DI BATASI 1 DATA
        $stmt->execute([(int) $id]);
        $row = $stmt->fetch();

        // MEMERIKSA KEBERADAAN KLUB
        if (!$row) {
            kirim(['status' => 'error', 'pesan' => 'Klub tidak ditemukan'], 404);
        }
        kirim(['status' => 'sukses', 'data' => $row], 200); // MENGIRIM DETAI KLUB
    }

    // MEMBATASI HAK AKSES YANG BOLEH MENGGANTI KLUB
    if ($role !== 'admin' && $role !== 'pengurus') {
        kirim(['status' => 'error', 'pesan' => 'Akses ditolak: khusus admin atau pengurus'], 403);
    }

    // MENAMBAHKAN DATA BARU (POST /klub)
    if ($method === 'POST' && $id === null) {
        // VALIDASI INPUT KLUB 
        cek_input_klub($input);

        $kodeKlub     = strtoupper(trim((string) $input['kode_klub']));
        $namaKlub     = trim((string) $input['nama_klub']);
        $kota         = trim((string) $input['kota']);
        $tahunBerdiri = (int) $input['tahun_berdiri'];
        $stadion      = trim((string) $input['stadion']);
        $sportsDbId   = trim((string) ($input['sportsdb_team_id'] ?? '')) ?: null;
        $lat          = isset($input['latitude']) && $input['latitude'] !== '' ? (float) $input['latitude'] : null;
        $lon          = isset($input['longitude']) && $input['longitude'] !== '' ? (float) $input['longitude'] : null;
        $createdBy    = isset($pengguna['sub']) ? (int) $pengguna['sub'] : null; // ID PENGGUNA YANG MEMBUAT KLUB  

        // MEMERIKSA DATA DUPLIKAT
        $cek = $db->prepare('SELECT id FROM klub WHERE kode_klub = ? OR LOWER(nama_klub) = LOWER(?) LIMIT 1');
        $cek->execute([$kodeKlub, $namaKlub]);
        if ($cek->fetch()) {
            kirim(['status' => 'error', 'pesan' => 'Kode atau nama klub sudah terdaftar'], 409);
        }

        // MENYIMPAN DATA KE DB
        $stmt = $db->prepare(
            'INSERT INTO klub (kode_klub, nama_klub, kota, tahun_berdiri, stadion, latitude, longitude, sportsdb_team_id, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $kodeKlub,
            $namaKlub,
            $kota,
            $tahunBerdiri,
            $stadion,
            $lat,
            $lon,
            $sportsDbId,
            $createdBy,
        ]);

        // MENGAMBIL ID KLUB YANG BARU DI BUAT 
        $newId = (int) $db->lastInsertId();
        kirim([
            'status' => 'sukses',
            'pesan'  => 'Klub dibuat',
            'data'   => [
                'id'            => $newId,
                'kode_klub'     => $kodeKlub,
                'nama_klub'     => $namaKlub,
                'kota'          => $kota,
                'tahun_berdiri' => $tahunBerdiri,
                'stadion'       => $stadion,
            ],
        ], 201);
    }

    // MEMPERBARUI DATA KLUB/UPDATE (PUT /klub/{id})
    if ($method === 'PUT' && $id !== null && ctype_digit($id)) {
        // VALIDASI INPUT 
        cek_input_klub($input);

        // MEMERIKSA KEBERADAAN KLUB 
        $klubId = (int) $id;
        $cek = $db->prepare('SELECT id FROM klub WHERE id = ? LIMIT 1');
        $cek->execute([$klubId]);
        if (!$cek->fetch()) {
            kirim(['status' => 'error', 'pesan' => 'Klub tidak ditemukan'], 404);
        }

        // MENGAMBIL DATA BARU 
        $kodeKlub     = strtoupper(trim((string) $input['kode_klub']));
        $namaKlub     = trim((string) $input['nama_klub']);
        $kota         = trim((string) $input['kota']);
        $tahunBerdiri = (int) $input['tahun_berdiri'];
        $stadion      = trim((string) $input['stadion']);

        // MEMERIKSA DUPLIKAN KODE KLUB
        $cekDup = $db->prepare('SELECT id FROM klub WHERE kode_klub = ? AND id <> ? LIMIT 1');
        $cekDup->execute([$kodeKlub, $klubId]);
        if ($cekDup->fetch()) {
            kirim(['status' => 'error', 'pesan' => 'Kode klub sudah dipakai klub lain'], 409);
        }

        // MEMPERBARUI DATA KLUB 
        $stmt = $db->prepare(
            'UPDATE klub
             SET kode_klub = ?, nama_klub = ?, kota = ?, tahun_berdiri = ?, stadion = ?
             WHERE id = ?'
        );
        $stmt->execute([$kodeKlub, $namaKlub, $kota, $tahunBerdiri, $stadion, $klubId]);

        // MENGIRIM RESPON 
        kirim(['status' => 'sukses', 'pesan' => 'Klub diperbarui'], 200);
    }

    // DELETE /klub/{id}
    if ($method === 'DELETE' && $id !== null && ctype_digit($id)) {
        $klubId = (int) $id;
        // MENCARI DATA
        $cek = $db->prepare('SELECT id FROM klub WHERE id = ? LIMIT 1');
        $cek->execute([$klubId]);
        if (!$cek->fetch()) {
            kirim(['status' => 'error', 'pesan' => 'Klub tidak ditemukan'], 404);
        }

        //MENGHAPUS KLUB 
        try {
            $stmt = $db->prepare('DELETE FROM klub WHERE id = ?');
            $stmt->execute([$klubId]);
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? 0) === 1451) {
                kirim(['status' => 'error', 'pesan' => 'Klub masih dipakai pada data pertandingan'], 409);
            }
            throw $e;
        }

        kirim(['status' => 'sukses', 'pesan' => 'Klub dihapus'], 200);
    }

    kirim(['status' => 'error', 'pesan' => 'Endpoint atau method tidak didukung'], 400);
}
