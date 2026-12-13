# Toko Sri Binangkit — versi Laravel

Website pesan-antar Toko Sri Binangkit, dipindahkan dari Node.js/Express ke **Laravel 13**.
Fitur, aturan toko, keamanan, dan tampilannya sama dengan versi Node.js: pesanan, stok, harga, dan akun admin
tersimpan di database, konfirmasi pesanan tetap lewat **WhatsApp**, dan Panel admin ada di halaman yang sama.

Bedanya sekarang: jalan di **Laragon** dan di **hosting PHP biasa** (shared hosting), tidak perlu Node.js lagi.

## Yang dibutuhkan

- **Laragon** dengan **PHP 8.3 atau lebih baru** (cek: buka Terminal Laragon, ketik `php -v`).
  Kalau masih PHP 8.1/8.2: unduh PHP 8.3/8.4 (versi *Thread Safe*, x64) dari windows.php.net, ekstrak ke
  `C:\laragon\bin\php\`, lalu pilih lewat **Menu Laragon › PHP › Version**.
- **Composer** (sudah ada di Laragon).
- Database: **MySQL** bawaan Laragon (disarankan), atau **SQLite** kalau tidak mau pakai MySQL.

## Cara pasang di Laragon

1. Taruh folder proyek ini di `C:\laragon\www\toko-sri-binangkit`
   (bisa lewat `git clone`, atau unduh ZIP dari GitHub lalu ekstrak).
2. Klik **Start All** di Laragon, lalu buka **Terminal** dari Laragon dan masuk ke foldernya:
   ```
   cd C:\laragon\www\toko-sri-binangkit
   composer install
   copy .env.example .env
   php artisan key:generate
   ```
3. Buat database MySQL bernama `toko_sri_binangkit`, masih di Terminal Laragon:
   ```
   mysql -u root -e "CREATE DATABASE toko_sri_binangkit CHARACTER SET utf8mb4"
   ```
   (Atau lewat HeidiSQL dari tombol **Database** di Laragon.) Pengaturan bawaan di `.env` sudah cocok
   dengan Laragon (user `root`, tanpa kata sandi).
4. (Opsional) Tentukan kata sandi owner sendiri: buka `.env`, isi `ADMIN_PASSWORD=kataSandiKuat123`.
5. Buat tabel dan data awal:
   ```
   php artisan migrate --seed
   ```
   Kalau `ADMIN_PASSWORD` dikosongkan, terminal menampilkan **kata sandi owner** acak (hanya sekali). **Catat.**
6. Klik kanan Laragon › **Reload** (atau Stop lalu Start All). Buka **http://toko-sri-binangkit.test**
   Laragon membuat alamat `.test` otomatis dari nama folder. Kalau tidak muncul, jalankan `php artisan serve`
   lalu buka **http://localhost:8000**.
7. Panel admin: buka **http://toko-sri-binangkit.test/#admin**, klik **Panel admin** di bagian bawah halaman,
   masuk dengan kata sandi owner.

Menguji dari HP di Wi‑Fi yang sama: jalankan `php artisan serve --host=0.0.0.0 --port=8000`,
lalu buka `http://IP-KOMPUTER:8000` di HP (cek IP dengan `ipconfig`).

### Pakai SQLite (tanpa MySQL)

Di `.env`, ganti semua baris `DB_...` dengan satu baris `DB_CONNECTION=sqlite`, lalu buat file kosong
`database\database.sqlite` (misalnya `type nul > database\database.sqlite` di Terminal), baru jalankan
`php artisan migrate --seed`.

## Perintah

| Perintah | Fungsi |
|---|---|
| `php artisan migrate --seed` | Membuat tabel + data awal toko + akun owner (aman diulang, data yang ada tidak ditimpa) |
| `php artisan test` | 40 uji otomatis (pesanan, stok, jam WIB, varian, diskon, admin, keamanan) |
| `php artisan toko:password` | Mengatur ulang kata sandi owner (lupa kata sandi), semua sesi lama dikeluarkan |
| `php artisan toko:backup` | Cadangan database ke `storage/app/backups/` (SQLite langsung; MySQL butuh `mysqldump` di PATH) |
| `php artisan serve` | Menjalankan website tanpa Laragon/Apache, di http://localhost:8000 |

## Struktur

```
app/Services/Orders.php       aturan pesanan: harga dihitung server, stok atomik, jam WIB
app/Services/Catalog.php      barang, varian, kategori, foto, pengaturan & profil toko
app/Services/AdminAuth.php    akun owner, kata sandi (bcrypt), sesi login
app/Http/Controllers/         rute API publik & admin, halaman website, foto
app/Http/Middleware/          header keamanan, batas ukuran JSON, wajib login + CSRF
routes/api.php                daftar endpoint API (sama dengan versi Node.js)
database/migrations/          skema database (MySQL & SQLite)
database/seeders/             data awal toko + akun owner
resources/shop/index.html     halaman website (toko + Panel admin)
public/app.js, styles.css     tampilan website (sama persis dengan versi Node.js)
storage/app/uploads/          foto produk & foto toko (dibuat otomatis)
tests/Feature/                uji otomatis
```

## API ringkas (tidak berubah)

Publik: `GET /api/shop` · `POST /api/orders` · `POST /api/orders/status`
Admin (wajib login): `POST /api/admin/login` · `GET /api/admin/orders` · `PATCH /api/admin/orders/:id` ·
`POST|PUT|DELETE /api/admin/products` · `POST|PUT|DELETE /api/admin/categories` · `POST|DELETE /api/admin/profile/photos` ·
`PUT /api/admin/settings` · `POST /api/admin/password`

## Aturan bisnis yang dijaga server

- Harga dan ongkir **selalu dihitung ulang di server**; harga dari browser diabaikan.
- Stok berkurang secara **atomik**: dua pembeli tidak bisa memesan barang terakhir yang sama (sudah diuji dengan pesanan bersamaan di MySQL dan SQLite). Pesanan dibatalkan → stok kembali.
- Semua aturan jam memakai **WIB**, apa pun zona waktu perangkat/server:
  kirim instan 07.00–20.59; jadwal 07.00–21.00 dan minimal 1 jam ke depan (maks. 30 hari);
  sayur stok 0 = pre-order, paling cepat besok.
- Pesanan menyimpan salinan nama & harga saat dibeli, jadi laporan tetap benar walau barang diubah/dihapus.
- **Harga diskon** harus lebih rendah dari harga normal; server memakai harga diskon dan menyimpan harga normalnya di pesanan.
- **Varian barang**: sampai 8 varian per barang, masing-masing dengan harga, harga diskon, dan stok sendiri; harga/stok barang diringkas otomatis (harga termurah, total stok). Pembeli wajib memilih varian.
- **Profil toko**: alamat, jam buka, deskripsi, tautan Google Maps (hanya https dari Google Maps), dan hingga 4 foto toko.
- Daftar barang di website maksimal 30 per halaman, dengan navigasi halaman.

## Keamanan

Kata sandi di-hash (bcrypt) · sesi di cookie HttpOnly + SameSite=Strict (+ Secure di HTTPS), yang disimpan di database hanya hash token ·
pembatasan login (5 gagal/15 menit), pesanan dan cek status per IP · header CSP/anti-clickjacking · validasi semua input ·
foto diperiksa isinya (bukan hanya ekstensi) dan diberi nama acak · perlindungan CSRF untuk semua aksi admin · CORS tidak dibuka.

## Memasang di internet (hosting)

Sekarang bisa di **hosting PHP biasa** (cPanel/shared hosting) yang menyediakan PHP 8.3+, MySQL, dan Composer/SSH:

1. Unggah proyek, arahkan *document root* domain ke folder **`public/`**.
2. Buat database MySQL di panel hosting, isi `.env`: `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://domainmu`,
   data `DB_...`, dan `TRUST_PROXY=1` bila di belakang Cloudflare/proxy.
3. Jalankan `composer install --no-dev --optimize-autoloader`, `php artisan key:generate`, `php artisan migrate --seed --force`,
   lalu `php artisan config:cache`.
4. **Wajib HTTPS** (biasanya ada SSL gratis di panel hosting).
5. Cadangkan rutin: `php artisan toko:backup` (atau fitur backup MySQL di panel hosting) dan salin folder `storage/app/uploads/`.

## Batasan (jujur)

- Satu akun admin (pemilik). Belum ada banyak akun/peran.
- Konfirmasi pesanan masih manual lewat WhatsApp; belum ada notifikasi otomatis ke pemilik.
- Belum ada pembayaran online; QRIS/transfer dikonfirmasi manual oleh pemilik.
- Data dari database Node.js lama (`data/toko.db`) tidak ikut pindah otomatis; versi ini mulai dari data awal.
