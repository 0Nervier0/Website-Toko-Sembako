# Toko Sri Binangkit — Tahap 1: server, database, dan API

Website pesan-antar dengan server sungguhan. Pesanan, stok, harga, dan akun admin tersimpan di **database di server**,
sehingga pemilik toko melihat pesanan dari perangkat mana pun dan perubahan harga/stok langsung terlihat oleh semua pembeli.

Konfirmasi pesanan tetap lewat **WhatsApp** (masa percobaan): setelah memesan, pembeli diarahkan membuka chat
WhatsApp warung berisi rincian pesanan. Pesanan juga sudah tercatat otomatis di server dan tampil di Panel admin.

## Menjalankan di komputer sendiri (Windows / Laragon / mana pun)

1. Pasang **Node.js versi 22.13 atau lebih baru** (disarankan LTS terbaru) dari nodejs.org. Tidak perlu mengompilasi apa pun: database memakai SQLite bawaan Node.js. Pesan "ExperimentalWarning: SQLite" di terminal itu normal.
2. Buka terminal di folder ini, lalu:
   ```
   npm install
   npm start
   ```
3. Buka **http://localhost:3000**
4. Saat pertama kali dijalankan, terminal menampilkan **kata sandi owner** (hanya sekali). Catat.
   Atau tentukan sendiri sebelum menjalankan: `set ADMIN_PASSWORD=kataSandiKuat123` (Windows CMD) /
   `$env:ADMIN_PASSWORD="kataSandiKuat123"` (PowerShell) / `export ADMIN_PASSWORD=...` (Linux/Mac).
5. Panel admin: buka **http://localhost:3000/#admin**, klik tombol **Panel admin** di bagian bawah halaman, masuk dengan kata sandi owner.

Menguji dari HP di jaringan Wi‑Fi yang sama: buka `http://IP-KOMPUTER:3000` (cek IP dengan `ipconfig`).

## Perintah

| Perintah | Fungsi |
|---|---|
| `npm start` | Menjalankan server |
| `npm test` | 24 uji otomatis untuk API (pesanan, stok, jam, admin, keamanan) |
| `npm run set-password` | Mengatur ulang kata sandi owner (lupa kata sandi) |
| `npm run backup` | Membuat cadangan database ke `data/backups/` (aman saat server hidup) |

## Struktur

```
server.js            titik masuk
src/app.js           rute API + header keamanan
src/orders.js        aturan pesanan: harga dihitung server, stok atomik, jam WIB
src/catalog.js       barang, kategori, foto, pengaturan
src/auth.js          kata sandi (scrypt), sesi
src/db.js            skema database SQLite + data awal
public/              tampilan website (HTML, CSS, JS)
data/                (dibuat otomatis) toko.db, uploads/ foto produk, backups/
tests/               uji otomatis
```

## API ringkas

Publik: `GET /api/shop` · `POST /api/orders` · `POST /api/orders/status`
Admin (wajib login): `POST /api/admin/login` · `GET /api/admin/orders` · `PATCH /api/admin/orders/:id` ·
`POST|PUT|DELETE /api/admin/products` · `POST|PUT|DELETE /api/admin/categories` · `PUT /api/admin/settings` · `POST /api/admin/password`

## Aturan bisnis yang dijaga server

- **Profil toko:** alamat, jam buka, deskripsi, tautan Google Maps, dan hingga 4 foto toko diatur di Panel admin › Pengaturan, lalu tampil di bagian "Profil toko" website (belum diisi → tampil ilustrasi toko dan tulisan "Alamat toko belum diisi"). Tautan peta hanya menerima https dari Google Maps.
- **Panel admin:** tabel barang punya pencarian, filter kategori, dan urutan (nama, harga, stok, diskon).

- **Harga diskon:** setiap barang bisa diberi harga diskon (harus lebih rendah dari harga normal). Barang diskon tampil merah dengan lencana persen dan harga normal dicoret; ada filter "Diskon" untuk pembeli. Server memakai harga diskon saat menghitung pesanan dan menyimpan harga normalnya di pesanan.

- Harga dan ongkir **selalu dihitung ulang di server**; harga dari browser diabaikan.
- Stok berkurang secara **atomik**: dua pembeli tidak bisa memesan barang terakhir yang sama. Pesanan dibatalkan → stok kembali.
- Semua aturan jam memakai **WIB**, apa pun zona waktu perangkat/server:
  kirim instan 07.00–20.59; jadwal 07.00–21.00 dan minimal 1 jam ke depan (maks. 30 hari);
  sayur stok 0 = pre-order, paling cepat besok.
- Pesanan menyimpan salinan nama & harga saat dibeli, jadi laporan tetap benar walau barang diubah/dihapus.
- **Varian barang**: satu barang bisa punya sampai 8 varian (mis. 1 liter, ½ liter), masing-masing dengan harga, harga diskon, dan stok sendiri. Harga/stok/satuan pada barang diringkas otomatis (harga termurah, total stok). Server menghitung harga dan mengurangi stok per varian; pembatalan pesanan mengembalikan stok ke varian yang sama. Pembeli wajib memilih varian saat memesan.
- **Daftar barang di website** ditampilkan maksimal 30 per halaman; bila lebih, muncul navigasi halaman (‹ Sebelumnya 1 2 3 … Berikutnya ›). Pindah kategori atau mencari otomatis kembali ke halaman 1.

## Keamanan (yang sudah ada)

Kata sandi di-hash (scrypt) · sesi di cookie HttpOnly + SameSite=Strict (+ Secure di HTTPS) · pembatasan login (5 gagal/15 menit)
dan pembatasan pesanan per IP · header CSP/anti-clickjacking · validasi semua input · foto diperiksa isinya (bukan hanya ekstensi) ·
CSV dilindungi dari formula injection · perlindungan CSRF untuk semua aksi admin.

## Memasang di internet (hosting)

GitHub Pages **tidak bisa** menjalankan server ini. Anda butuh hosting yang menjalankan **Node.js** dan punya **disk permanen**
untuk folder `data/` (database + foto):

- VPS kecil (paling fleksibel), atau
- layanan PaaS yang menyediakan *persistent volume/disk* (Railway, Render, Fly.io, dll.), atau
- hosting Indonesia yang mendukung **Node.js App** (cek di paketnya; sebagian paket shared hosting tidak ada).

Catatan pemasangan:
1. Atur variabel: `ADMIN_PASSWORD`, `DATA_DIR` (ke disk permanen), `TRUST_PROXY=1` bila di belakang proxy HTTPS.
2. **Wajib HTTPS** (biasanya otomatis di PaaS; di VPS pakai Nginx + Let's Encrypt / Caddy).
3. Jalankan `npm run backup` terjadwal (mis. harian) dan salin juga folder `data/uploads/`.
4. Pastikan versi Node di server ≥ 22.13.

## Batasan tahap 1 (jujur)

- Satu akun admin (pemilik). Belum ada banyak akun/peran.
- Konfirmasi pesanan masih manual lewat WhatsApp; belum ada notifikasi otomatis ke pemilik (tahap berikutnya).
- Belum ada pembayaran online; QRIS/transfer dikonfirmasi manual oleh pemilik.
- Pembatas permintaan berada di memori satu server (cukup untuk satu toko; reset saat server restart).
- SQLite cocok untuk satu toko dan satu server. Bila kelak sangat ramai/butuh beberapa server, pindah ke MySQL/PostgreSQL.
