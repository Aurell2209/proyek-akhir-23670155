# REST API Klub Sepak Bola

Proyek akhir REST API manajemen klub sepak bola, usulan dan jadwal pertandingan, autentikasi JWT, Role-Based Access Control (RBAC) 3 role, audit logging, serta integrasi API pihak ketiga (**Open-Meteo**) untuk prakiraan cuaca lokasi laga dengan mekanisme caching (TTL 15 menit).

---

## Fitur Utama

- **Autentikasi JWT**: Registrasi akun baru (otomatis role `anggota`), login JWT, cek profil aktif (`/auth/me`), dan ganti password (`/me/password`).
- **RBAC 3 Role**: Pemisahan hak akses antara `admin`, `pengurus`, dan `anggota`.
- **Manajemen Klub (`/klub`)**: CRUD lengkap dengan paginasi, pencarian (`q`), dan pengurutan (`sort`).
- **Manajemen Pertandingan (`/pertandingan`)**:
  - Seluruh role terautentikasi dapat melihat daftar pertandingan/usulan (`GET /pertandingan`).
  - `anggota` dapat mengajukan usulan pertandingan baru dan hanya boleh mengubah/menghapus usulan miliknya selama status masih `usulan`.
  - `admin` dan `pengurus` dapat memverifikasi status (`terjadwal`, `ditolak`, `selesai`) serta mengisi skor akhir.
- **Integrasi Cuaca Open-Meteo (`/pertandingan/{id}/cuaca`)**:
  - Mengambil data suhu, curah hujan, kecepatan angin, dan kode cuaca WMO dari server (dilengkapi _timeout_ dan _cache_ database TTL 15 menit).
  - Dapat diakses oleh seluruh role terautentikasi (termasuk `anggota` untuk pertandingan buatan `admin`/`pengurus`).
  - Mengembalikan JSON `503` (atau _stale cache_ jika tersedia) tanpa merusak aplikasi saat layanan eksternal tidak dapat dihubungi.
- **Audit Logging (`/logs`)**: Mencatat aktivitas API, status kode, identitas pengguna, dan durasi eksekusi (`duration_ms`).

---

## Matriks Akses (RBAC)

| Endpoint                        | Method                   | Tanpa Token | Anggota                         | Pengurus         | Admin                                   |
| ------------------------------- | ------------------------ | ----------- | ------------------------------- | ---------------- | --------------------------------------- |
| `/`                             | `GET`                    | Diizinkan   | Diizinkan                       | Diizinkan        | Diizinkan                               |
| `/auth/register`, `/auth/login` | `POST`                   | Diizinkan   | Diizinkan                       | Diizinkan        | Diizinkan                               |
| `/auth/me`                      | `GET`                    | `401`       | Diizinkan                       | Diizinkan        | Diizinkan                               |
| `/me/password`                  | `PUT`                    | `401`       | Milik sendiri                   | Milik sendiri    | Milik sendiri                           |
| `/users`                        | `GET`                    | `401`       | `403`                           | `403`            | Diizinkan                               |
| `/users/{id}/role`              | `PATCH`                  | `401`       | `403`                           | `403`            | Diizinkan                               |
| `/users/{id}`                   | `DELETE`                 | `401`       | `403`                           | `403`            | Diizinkan (kecuali diri sendiri: `422`) |
| `/klub`, `/klub/{id}`           | `GET`                    | `401`       | Diizinkan                       | Diizinkan        | Diizinkan                               |
| `/klub`, `/klub/{id}`           | `POST`, `PUT`, `DELETE`  | `401`       | `403`                           | Diizinkan        | Diizinkan                               |
| `/pertandingan`                 | `GET`                    | `401`       | Semua data                      | Semua data       | Semua data                              |
| `/pertandingan`                 | `POST`                   | `401`       | Buat `usulan`                   | Buat/atur status | Buat/atur status                        |
| `/pertandingan/{id}`            | `GET`                    | `401`       | Milik sendiri\*                 | Semua data       | Semua data                              |
| `/pertandingan/{id}`            | `PUT`, `PATCH`, `DELETE` | `401`       | Milik sendiri & status `usulan` | Semua data       | Semua data                              |
| `/pertandingan/{id}/cuaca`      | `GET`                    | `401`       | Semua laga                      | Semua laga       | Semua laga                              |
| `/logs`                         | `GET`                    | `401`       | `403`                           | `403`            | Diizinkan                               |

_\*Catatan: Daftar `GET /pertandingan` dan cuaca `GET /pertandingan/{id}/cuaca` dibuka untuk seluruh role terautentikasi._

---

## Akun Uji (Database Awal)

| Role         | Username   | Password      |
| ------------ | ---------- | ------------- |
| **Admin**    | `admin`    | `admin123`    |
| **Pengurus** | `pengurus` | `pengurus123` |
| **Anggota**  | `aurell`   | `aurell123`   |

---

## Cara Menjalankan

### 1. Persiapan Lingkungan & Database

1. Pastikan **Laragon** (Apache + MySQL + PHP 8+) sudah berjalan.
2. Buat database baru di MySQL, lalu import file schema dan seed SQL proyek ke database tersebut.
3. Salin file `.env.example` menjadi `.env`, lalu sesuaikan konfigurasi database dan `JWT_SECRET`:
   env
   DB_HOST=127.0.0.1
   DB_NAME=nama_database_anda
   DB_USER=root
   DB_PASS=
   JWT_SECRET=ganti_dengan_secret_kuat
   API_TIMEOUT_SECONDS=5
   API_CACHE_TTL_SECONDS=900
