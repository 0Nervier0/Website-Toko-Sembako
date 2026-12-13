# Toko Sri Binangkit — versi Laravel

Website pesan-antar Toko Sri Binangkit, dipindahkan dari Node.js/Express ke **Laravel 13**.
Fitur, aturan toko, keamanan, dan tampilannya sama dengan versi Node.js: pesanan, stok, harga, dan akun admin
tersimpan di database, dan konfirmasi pesanan tetap lewat **WhatsApp**.

Tambahan di versi ini:
- **Panel admin tersembunyi**: tidak ada tombol admin di website. Panel hanya terbuka di alamat rahasia
  (`ADMIN_PATH` di `.env`), misalnya `http://toko-sri-binangkit.test/kelola-3f9a1c7b2e40`.
- **Kasir toko** untuk penjualan langsung (offline): scan **barcode** pakai scanner USB/Bluetooth, atau ketik nama barang.
  Stok langsung berkurang, kembalian dihitung otomatis.
- **Cetak resi** untuk pesanan online dan penjualan toko, ukuran kertas thermal **58 mm** atau **80 mm**.
- **Satuan bertingkat**: satu barang bisa punya kemasan (mis. *Renceng isi 10*, *Dus isi 40*), masing-masing dengan barcode
  dan harga sendiri. Stok tetap dihitung dalam satuan terkecil, jadi jual 1 renceng mengurangi stok 10 sachet.
- **Stok masuk**: scan barcode dus saat barang datang, stok bertambah sesuai isinya. Barcode yang belum dikenal bisa langsung
  dihubungkan ke barang. Semua stok masuk tercatat di riwayat.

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
   php artisan toko:admin-path
   ```
   Perintah terakhir membuat **alamat rahasia Panel admin** dan menampilkannya. **Catat alamat itu.**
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
7. Panel admin: buka alamat rahasia dari langkah 2, misalnya **http://toko-sri-binangkit.test/kelola-3f9a1c7b2e40**,
   lalu masuk dengan kata sandi owner. Lupa alamatnya? Jalankan `php artisan toko:admin-path --show`.
   Tidak ada tombol atau tautan ke Panel admin di website, dan halaman itu diberi tanda agar tidak masuk Google.
   Menutup Panel admin akan kembali ke halaman toko.

### Scanner barcode & printer resi

- **Scanner barcode** USB atau Bluetooth biasa bekerja seperti keyboard: colok/pasangkan, tidak perlu aplikasi tambahan.
  Pastikan scanner diatur menekan **Enter** setelah scan (pengaturan bawaan kebanyakan scanner).
- **Isi barcode barang**: Panel admin › Barang & kategori › Ubah › klik kolom **Barcode** › scan barangnya › Simpan.
  Barang bervarian: barcode diisi per varian. Satu barcode hanya boleh dipakai satu barang/varian.
- **Satuan kemasan**: Barang & kategori › Ubah › **Satuan kemasan** › *+ Tambah kemasan* › isi nama (Renceng, Dus), isi
  (jumlah satuan terkecil di dalamnya), harga (opsional) dan barcode. Kosongkan harga bila kemasan itu tidak dijual utuh
  (misalnya dus hanya untuk stok masuk). Kemasan hanya untuk barang **tanpa varian**.
- **Barang datang**: Panel admin › **Stok masuk** › scan barcode dus/renceng/satuan (scan dua kali = 2 dus) › cek daftar › isi
  catatan bila perlu › **Simpan stok masuk**. Barcode baru yang belum terdaftar memunculkan form singkat untuk
  menghubungkannya ke barang (sebagai kemasan baru atau barcode satuan), lalu langsung masuk daftar.
- Barcode dus pabrik biasanya **ITF-14** (14 angka). Kalau scanner tidak bereaksi saat scan dus, aktifkan jenis ITF/Interleaved
  2 of 5 di pengaturan scanner (lihat buku panduannya; biasanya dengan scan kode pengaturan).
- **Jualan di toko**: Panel admin › **Kasir toko** › scan barang (scan dua kali = jumlah 2) › pilih Tunai/Transfer/QRIS ›
  isi uang diterima (kosongkan bila uang pas) › **Simpan & cetak resi**.
- **Kamera HP** sebagai scanner: tombol *Scan pakai kamera* hanya muncul di browser yang mendukung (misalnya Chrome di Android)
  dan bila website dibuka lewat **HTTPS**. Di Laragon (http://…test) pakai scanner USB atau ketik kodenya.
- **Printer thermal**: pasang driver printer di Windows dan atur ukuran kertasnya (58 atau 80 mm). Pilih ukuran yang sama di
  pilihan **Kertas resi**, lalu di dialog cetak pilih printer itu, margin *None*, dan matikan *Headers and footers*.
- Resi bisa dicetak ulang kapan saja dari tab **Pesanan & pendapatan** (tombol *Cetak resi* di setiap pesanan).
- Penjualan toko yang salah input bisa **dibatalkan**; stoknya kembali dan tidak dihitung sebagai pendapatan.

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
| `php artisan test` | 61 uji otomatis (pesanan, stok, jam WIB, varian, kemasan, stok masuk, diskon, barcode, kasir, admin, keamanan) |
| `php artisan toko:admin-path` | Membuat alamat rahasia Panel admin. `--show` menampilkan yang sekarang, `--force` menggantinya, atau tulis sendiri: `php artisan toko:admin-path kelola-tokoku-77` |
| `php artisan toko:password` | Mengatur ulang kata sandi owner (lupa kata sandi), semua sesi lama dikeluarkan |
| `php artisan toko:backup` | Cadangan database ke `storage/app/backups/` (SQLite langsung; MySQL butuh `mysqldump` di PATH) |
| `php artisan serve` | Menjalankan website tanpa Laragon/Apache, di http://localhost:8000 |

## Struktur

```
app/Services/Orders.php       aturan pesanan: harga dihitung server, stok atomik, jam WIB
app/Services/Catalog.php      barang, varian, kemasan, kategori, foto, pengaturan & profil toko
app/Services/StockIn.php      stok masuk (scan dus) dan riwayatnya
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

## API ringkas

Publik: `GET /api/shop` · `POST /api/orders` · `POST /api/orders/status`
Admin (wajib login): `POST /api/admin/login` · `GET /api/admin/orders` · `PATCH /api/admin/orders/:id` ·
`POST|PUT|DELETE /api/admin/products` · `POST|PUT|DELETE /api/admin/categories` · `POST|DELETE /api/admin/profile/photos` ·
`PUT /api/admin/settings` · `POST /api/admin/password` · `POST /api/admin/sales` (penjualan kasir toko) ·
`GET|POST /api/admin/stock-in` (riwayat & simpan stok masuk) · `POST /api/admin/barcodes` (hubungkan barcode baru ke barang)

Baris barang di pesanan/penjualan/stok masuk: `{ id, qty }`, `{ id, variantId, qty }`, atau `{ id, packId, qty }` untuk kemasan.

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
- **Barcode**: opsional, 3–32 karakter (huruf, angka, titik, minus), unik di seluruh barang, varian, dan kemasan.
- **Satuan kemasan**: maksimal 4 per barang, isi 2–10.000 satuan, nama tidak boleh sama dengan satuan lain barang itu.
  Stok disimpan dalam satuan terkecil; kemasan dan satuan memakai stok yang sama (4 renceng isi 5 + 5 sachet butuh stok 25).
  Kemasan hanya bisa dijual bila punya harga, tidak bisa pre-order, dan tidak bisa digabung dengan varian.
- **Stok masuk**: maksimal 40 baris dan 999 per baris sekali simpan, stok satu barang maksimal 1.000.000.
  Satu baris salah = seluruh penyimpanan batal (tidak ada stok yang masuk setengah).
- **Kasir toko**: penjualan langsung tercatat lunas (nomor `KS-…`), tanpa ongkir, stok harus cukup (tidak ada pre-order),
  tunai harus ≥ total. Penjualan toko tidak bisa dicek lewat *Cek status pesanan* di website, dan bisa dibatalkan pemilik
  (stok kembali). Laporan Excel/PDF punya kolom **Saluran** (Online/Toko).

## Keamanan

Kata sandi di-hash (bcrypt) · sesi di cookie HttpOnly + SameSite=Strict (+ Secure di HTTPS), yang disimpan di database hanya hash token ·
pembatasan login (5 gagal/15 menit), pesanan dan cek status per IP · header CSP/anti-clickjacking · validasi semua input ·
foto diperiksa isinya (bukan hanya ekstensi) dan diberi nama acak · perlindungan CSRF untuk semua aksi admin · CORS tidak dibuka.

## Memasang di internet (hosting)

Sekarang bisa di **hosting PHP biasa** (cPanel/shared hosting) yang menyediakan PHP 8.3+, MySQL, dan Composer/SSH:

1. Unggah proyek, arahkan *document root* domain ke folder **`public/`**.
2. Buat database MySQL di panel hosting, isi `.env`: `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://domainmu`,
   data `DB_...`, dan `TRUST_PROXY=1` bila di belakang Cloudflare/proxy.
3. Jalankan `composer install --no-dev --optimize-autoloader`, `php artisan key:generate`, `php artisan toko:admin-path`,
   `php artisan migrate --seed --force`, lalu `php artisan config:cache`. (Setelah `config:cache`, mengganti `.env`
   termasuk `ADMIN_PATH` baru berlaku setelah `php artisan config:cache` dijalankan lagi.)
4. **Wajib HTTPS** (biasanya ada SSL gratis di panel hosting).
5. Cadangkan rutin: `php artisan toko:backup` (atau fitur backup MySQL di panel hosting) dan salin folder `storage/app/uploads/`.

## Batasan (jujur)

- Satu akun admin (pemilik). Belum ada banyak akun/peran, jadi kasir memakai akun pemilik.
- Alamat admin rahasia menyembunyikan pintunya, tapi yang menjaga tetap **kata sandi**. Pakai kata sandi yang kuat.
- Resi dicetak lewat dialog cetak browser (bukan langsung ke printer). Kamera sebagai scanner hanya di browser tertentu dan wajib HTTPS.
- Konfirmasi pesanan masih manual lewat WhatsApp; belum ada notifikasi otomatis ke pemilik.
- Belum ada pembayaran online; QRIS/transfer dikonfirmasi manual oleh pemilik.
- Isi dus diisi sendiri sekali per barang; barcode pabrik tidak membawa informasi isi.
- Kemasan belum ada untuk barang bervarian (pakai varian, atau pisahkan jadi barang sendiri).
- Stok masuk hanya menambah stok. Untuk koreksi (barang rusak, hilang, salah hitung) ubah angka stok di tab Barang & kategori.
- Data dari database Node.js lama (`data/toko.db`) tidak ikut pindah otomatis; versi ini mulai dari data awal.
