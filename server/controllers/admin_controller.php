<?php
// =====================================================================
// controllers/admin_controller.php
// Menangani GET /users, PATCH /users/{id}/role, dan GET /log (admin)
// =====================================================================

// UNTUK MENAMPILKAN USER DAN GANTI ROLE UNTUK ADMIN
function tangani_users(PDO $db, array $pengguna, string $method, ?string $id, ?string $aksi, $input): void
{
    wajib_role($pengguna, ['admin']);

    // Menampilkan Data User (GET /users)
    if ($method === 'GET' && $id === null) {
        $users = $db->query(
            "SELECT id, username, role, created_at FROM users ORDER BY id ASC"
        )->fetchAll();

        kirim(['status' => 'sukses', 'data' => $users]);
    }

    // Mengganti Role (PATCH /users/{id}/role) hanya bisa admin
    if ($method === 'PATCH' && $id !== null && ctype_digit($id) && $aksi === 'role') {
        if (!is_array($input)) {
            kirim(['status' => 'error', 'pesan' => 'Kirim data dalam format JSON'], 400);
        }

        $roleBaru = trim((string) ($input['role'] ?? ''));
        if (!in_array($roleBaru, ['admin', 'pengurus', 'anggota'], true)) {
            kirim(['status' => 'error', 'pesan' => 'Role harus admin, pengurus, atau anggota'], 422);
        }

        $userId = (int) $id;
        if ((int) ($pengguna['sub'] ?? 0) === $userId && $roleBaru !== 'admin') {
            kirim(['status' => 'error', 'pesan' => 'Admin tidak dapat menurunkan role sendiri'], 409);
        }

        $cek = $db->prepare("SELECT id FROM users WHERE id = ? LIMIT 1");
        $cek->execute([$userId]);
        if (!$cek->fetch()) {
            kirim(['status' => 'error', 'pesan' => 'User tidak ditemukan'], 404);
        }

        $stmt = $db->prepare("UPDATE users SET role = ? WHERE id = ?");
        $stmt->execute([$roleBaru, $userId]);

        kirim(['status' => 'sukses', 'pesan' => 'Role user diperbarui', 'data' => ['id' => $userId, 'role' => $roleBaru]], 200);
    }

    kirim(['status' => 'error', 'pesan' => 'Endpoint tidak ditemukan'], 404);
}


// HAPUS USER HANYA ADMIN YANG BISA
function tangani_hapus_user(PDO $db, array $pengguna, int $targetId): void
{
    wajib_role($pengguna, ['admin']);

    $actorId = (int) ($pengguna['sub'] ?? $pengguna['id'] ?? 0);
    if ($actorId === $targetId) {
        kirim([
            'status' => 'error',
            'pesan'  => 'Tidak dapat menghapus akun admin yang sedang aktif',
        ], 422);
    }

    $cek = $db->prepare('SELECT id, username, role FROM users WHERE id = :id LIMIT 1');
    $cek->execute([':id' => $targetId]);
    $target = $cek->fetch(PDO::FETCH_ASSOC);

    if (!$target) {
        kirim([
            'status' => 'error',
            'pesan'  => 'Pengguna tidak ditemukan',
        ], 404);
    }

    try {
        $hapus = $db->prepare('DELETE FROM users WHERE id = :id');
        $hapus->execute([':id' => $targetId]);

        kirim([
            'status' => 'sukses',
            'pesan'  => 'Pengguna berhasil dihapus',
            'data'   => [
                'id'       => $targetId,
                'username' => $target['username'],
            ],
        ], 200);
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') {
            kirim([
                'status' => 'error',
                'pesan'  => 'Pengguna tidak dapat dihapus karena masih memiliki data terkait',
            ], 409);
        }
        throw $e;
    }
}

// PERMINTAAN LOG ATAU MEMUAT DATA LOG HANYA ADMIN
function tangani_log(PDO $db, array $pengguna): void
{
    wajib_role($pengguna, ['admin']);

    $page  = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT);
    $limit = filter_var($_GET['limit'] ?? 20, FILTER_VALIDATE_INT);
    if ($page === false || $page < 1) {
        kirim(['status' => 'error', 'pesan' => 'Parameter page harus >= 1'], 422);
    }
    if ($limit === false || $limit < 1 || $limit > 100) {
        kirim(['status' => 'error', 'pesan' => 'Parameter limit harus 1-100'], 422);
    }

    $where  = [];
    $params = [];

    if (isset($_GET['status']) && $_GET['status'] !== '') {
        $status = filter_var($_GET['status'], FILTER_VALIDATE_INT);
        if ($status === false || $status < 100 || $status > 599) {
            kirim(['status' => 'error', 'pesan' => 'Parameter status tidak valid'], 422);
        }
        $where[]           = 'status = :status';
        $params[':status'] = $status;
    }

    if (isset($_GET['username']) && trim((string) $_GET['username']) !== '') {
        $where[]             = 'username LIKE :username';
        $params[':username'] = '%' . trim((string) $_GET['username']) . '%';
    }

    $sqlWhere = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

    $stmtCount = $db->prepare("SELECT COUNT(*) FROM log_api {$sqlWhere}");
    foreach ($params as $key => $val) {
        $stmtCount->bindValue($key, $val, is_int($val) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmtCount->execute();
    $total = (int) $stmtCount->fetchColumn();

    $offset = ($page - 1) * $limit;
    $sql = "SELECT id, waktu, method, path, status, ip, username, duration_ms, sumber, pesan
            FROM log_api
            {$sqlWhere}
            ORDER BY id DESC
            LIMIT :limit OFFSET :offset";
    $stmt = $db->prepare($sql);
    foreach ($params as $key => $val) {
        $stmt->bindValue($key, $val, is_int($val) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();

    kirim([
        'status' => 'sukses',
        'data'   => $stmt->fetchAll(),
        'meta'   => [
            'page'        => $page,
            'limit'       => $limit,
            'total'       => $total,
            'total_pages' => (int) ceil($total / max(1, $limit)),
        ],
    ], 200);
}
