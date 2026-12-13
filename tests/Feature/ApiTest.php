<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Tes API, dipindahkan dari tests/api.test.js versi Node.js (aturan dan angka yang sama). */
class ApiTest extends TestCase
{
    private const PNG = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    // ---------------- katalog publik ----------------
    public function test_get_shop_mengembalikan_toko_kategori_dan_barang(): void
    {
        $r = $this->api('GET', '/api/shop')->assertStatus(200);
        $this->assertCount(12, $r->json('products'));
        $this->assertCount(3, $r->json('categories'));
        $this->assertSame(1000, $r->json('shop.shippingFee'));
        $this->assertSame('6285136336150', $r->json('shop.whatsappNumber'));
    }

    public function test_header_keamanan_terpasang(): void
    {
        $r = $this->api('GET', '/api/shop');
        $this->assertMatchesRegularExpression("/default-src 'self'/", $r->headers->get('Content-Security-Policy'));
        $this->assertSame('nosniff', $r->headers->get('X-Content-Type-Options'));
        $this->assertSame('DENY', $r->headers->get('X-Frame-Options'));
        $this->assertNull($r->headers->get('X-Powered-By'));
        $this->assertNull($r->headers->get('Access-Control-Allow-Origin'));
        $this->assertStringContainsString('no-store', $r->headers->get('Cache-Control'));
    }

    public function test_halaman_website_dan_endpoint_tidak_dikenal(): void
    {
        $page = $this->get('/')->assertStatus(200);
        $this->assertStringContainsString('<script src="app.js"></script>', $page->getContent());
        $this->assertMatchesRegularExpression("/frame-ancestors 'none'/", $page->headers->get('Content-Security-Policy'));
        $this->api('GET', '/api/tidak-ada')->assertStatus(404)->assertJson(['error' => 'Endpoint tidak ditemukan.']);
        $this->api('DELETE', '/api/shop')->assertStatus(404);
    }

    // ---------------- membuat pesanan ----------------
    public function test_pesanan_berhasil_total_dihitung_server_stok_berkurang_pesan_wa_lengkap(): void
    {
        $before = $this->stockOf('minyak');
        $r = $this->order(['items' => [['id' => 'minyak', 'qty' => 2, 'price' => 1]], 'total' => 1])->assertStatus(201);
        $this->assertMatchesRegularExpression('/^WK-\d{8}$/', $r->json('order.id'));
        $this->assertSame(35000, $r->json('order.subtotal'));
        $this->assertSame(36000, $r->json('order.total'));
        $this->assertSame('pending', $r->json('order.status'));
        $this->assertSame($before - 2, $this->stockOf('minyak'));
        $this->assertMatchesRegularExpression('/Total: Rp 36\.000/', $r->json('whatsapp.text'));
        $this->assertStringContainsString($r->json('order.id'), $r->json('whatsapp.text'));
        $this->assertSame('6285136336150', $r->json('whatsapp.number'));
    }

    public function test_stok_tidak_cukup_ditolak_dan_stok_tidak_berubah(): void
    {
        $before = $this->stockOf('beras');
        $this->order(['items' => [['id' => 'beras', 'qty' => $before + 1]]])->assertStatus(409);
        $this->assertSame($before, $this->stockOf('beras'));
    }

    public function test_satu_barang_gagal_membatalkan_seluruh_pesanan_atomik(): void
    {
        $m = $this->stockOf('gula');
        $this->order(['items' => [['id' => 'gula', 'qty' => 1], ['id' => 'telur', 'qty' => 99]]])->assertStatus(409);
        $this->assertSame($m, $this->stockOf('gula'));
        $this->assertSame(0, DB::table('orders')->count());
    }

    public function test_validasi_input_pesanan(): void
    {
        $bad = [
            ['customer' => ['name' => 'A', 'phone' => '0812 3456 7890', 'address' => 'Jl. Melati 5']],
            ['customer' => ['name' => 'Bu Ani', 'phone' => '12345', 'address' => 'Jl. Melati 5']],
            ['payment' => 'Bitcoin'],
            ['items' => []],
            ['items' => [['id' => 'minyak', 'qty' => 0]]],
            ['items' => [['id' => 'minyak', 'qty' => 100]]],
            ['items' => [['id' => 'minyak', 'qty' => 1], ['id' => 'minyak', 'qty' => 1]]],
            ['items' => [['id' => 'tidak-ada', 'qty' => 1]]],
            ['delivery' => ['type' => 'terbang']],
        ];
        foreach ($bad as $over) {
            $this->assertSame(400, $this->order($over)->status(), json_encode($over));
        }
        // JSON rusak
        $this->call('POST', '/api/orders', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{rusak')->assertStatus(400)->assertJson(['error' => 'Format data tidak valid.']);
        // terlalu besar (> 20 KB)
        $this->order(['note' => str_repeat('x', 25000)])->assertStatus(413);
    }

    // ---------------- aturan jam pengantaran (WIB) ----------------
    public function test_kirim_instan_hanya_07_00_sampai_20_59_wib(): void
    {
        $this->at('2026-12-09T23:30:00Z'); // 06.30 WIB
        $this->order()->assertStatus(400);
        $this->at('2026-12-10T00:00:00Z'); // 07.00 WIB
        $this->order()->assertStatus(201);
        $this->at('2026-12-10T13:59:00Z'); // 20.59 WIB
        $this->order()->assertStatus(201);
        $this->at('2026-12-10T14:00:00Z'); // 21.00 WIB
        $this->order()->assertStatus(400);
    }

    public function test_jadwal_minimal_1_jam_jam_07_21_maksimal_30_hari(): void
    {
        $sched = fn ($date, $time) => $this->order(['delivery' => ['type' => 'scheduled', 'date' => $date, 'time' => $time]])->status();
        $this->assertSame(400, $sched('2026-12-10', '12:00')); // < 1 jam
        $this->assertSame(201, $sched('2026-12-10', '14:00'));
        $this->assertSame(400, $sched('2026-12-11', '06:00')); // sebelum buka
        $this->assertSame(201, $sched('2026-12-11', '21:00')); // batas akhir
        $this->assertSame(400, $sched('2027-03-01', '10:00')); // > 30 hari
        $this->assertSame(400, $sched('2026-02-30', '10:00')); // tanggal palsu
    }

    public function test_sayur_preorder_tidak_bisa_instan_atau_hari_ini_bisa_besok_tanpa_mengurangi_stok(): void
    {
        $items = [['id' => 'bayam', 'qty' => 3]];
        $this->order(['items' => $items])->assertStatus(400);
        $this->order(['items' => $items, 'delivery' => ['type' => 'scheduled', 'date' => '2026-12-10', 'time' => '18:00']])->assertStatus(400);
        $ok = $this->order(['items' => $items, 'delivery' => ['type' => 'scheduled', 'date' => '2026-12-11', 'time' => '09:00']])->assertStatus(201);
        $this->assertSame(0, $this->stockOf('bayam'));
        $this->assertSame(0, $ok->json('order.items.0.stockReserved'));
    }

    public function test_zona_waktu_server_tidak_mempengaruhi_aturan(): void
    {
        $this->at('2026-12-10T23:00:00Z'); // 06.00 WIB 11 Des
        $this->order()->assertStatus(400);
    }

    // ---------------- cek status pesanan ----------------
    public function test_cek_status_cocok_dengan_id_dan_nomor_hp_salah_nomor_ditolak(): void
    {
        $id = $this->order()->json('order.id');
        $good = $this->api('POST', '/api/orders/status', ['orderId' => strtolower($id), 'phone' => '+62 812-3456-7890'])->assertStatus(200);
        $this->assertSame('pending', $good->json('order.status'));
        $this->assertNull($good->json('order.customer')); // alamat tidak dibocorkan
        $this->api('POST', '/api/orders/status', ['orderId' => $id, 'phone' => '0899 0000 1111'])->assertStatus(404);
    }

    // ---------------- admin: akses dan pesanan ----------------
    public function test_admin_tanpa_login_ditolak(): void
    {
        $this->api('GET', '/api/admin/orders')->assertStatus(401);
        $this->api('POST', '/api/admin/products', [], null, true)->assertStatus(401);
        $this->assertFalse($this->api('GET', '/api/admin/me')->json('authenticated'));
    }

    public function test_login_salah_ditolak_login_benar_membuat_cookie_httponly_samesite_strict(): void
    {
        $this->api('POST', '/api/admin/login', ['password' => 'salah-banget'])->assertStatus(401);
        $r = $this->api('POST', '/api/admin/login', ['password' => self::PASSWORD])->assertStatus(200);
        $c = $r->headers->all('set-cookie')[0];
        $this->assertMatchesRegularExpression('/httponly/i', $c);
        $this->assertMatchesRegularExpression('/samesite=strict/i', $c);
        $token = $this->login();
        $this->assertTrue($this->api('GET', '/api/admin/me', null, $token)->json('authenticated'));
    }

    public function test_permintaan_tulis_tanpa_header_x_requested_with_ditolak_csrf(): void
    {
        $cookie = $this->login();
        $this->api('PUT', '/api/admin/settings', ['shopName' => 'X', 'whatsapp' => ''], $cookie)->assertStatus(403);
    }

    public function test_daftar_pesanan_tandai_lunas_batalkan_mengembalikan_stok_status_final(): void
    {
        $cookie = $this->login();
        $before = $this->stockOf('mie');
        $o = $this->order(['items' => [['id' => 'mie', 'qty' => 4]]])->json('order');
        $this->assertSame($before - 4, $this->stockOf('mie'));
        $list = $this->api('GET', '/api/admin/orders', null, $cookie)->json('orders');
        $this->assertTrue(collect($list)->contains(fn ($x) => $x['id'] === $o['id'] && str_contains($x['customer']['address'], 'Melati')));
        $this->api('PATCH', "/api/admin/orders/{$o['id']}", ['status' => 'cancelled'], $cookie, true)->assertStatus(200);
        $this->assertSame($before, $this->stockOf('mie'));
        $this->api('PATCH', "/api/admin/orders/{$o['id']}", ['status' => 'cancelled'], $cookie, true)->assertStatus(409);
        $this->api('PATCH', "/api/admin/orders/{$o['id']}", ['status' => 'paid'], $cookie, true)->assertStatus(409);
        $o2 = $this->order()->json('order');
        $paid = $this->api('PATCH', "/api/admin/orders/{$o2['id']}", ['status' => 'paid'], $cookie, true);
        $this->assertSame('paid', $paid->json('order.status'));
        $this->assertNotEmpty($paid->json('order.confirmedAt'));
    }

    public function test_stok_terakhir_hanya_bisa_dipesan_sekali(): void
    {
        // Versi bersamaan (dua permintaan sekaligus) ada di ConcurrencyTest.
        $cookie = $this->login();
        $p = $this->api('POST', '/api/admin/products', ['name' => 'Kopi', 'unit' => 'sachet', 'price' => 2000, 'category' => 'Snack & minuman', 'stock' => 1], $cookie, true)->json('product');
        $statuses = [$this->order(['items' => [['id' => $p['id'], 'qty' => 1]]])->status(), $this->order(['items' => [['id' => $p['id'], 'qty' => 1]]])->status()];
        sort($statuses);
        $this->assertSame([201, 409], $statuses);
        $this->assertSame(0, $this->stockOf($p['id']));
    }

    // ---------------- admin: katalog ----------------
    public function test_tambah_ubah_hapus_barang_dengan_foto(): void
    {
        $cookie = $this->login();
        $body = ['name' => 'Teh celup', 'unit' => 'isi 25', 'price' => 9500, 'category' => 'Snack & minuman', 'stock' => 7, 'emoji' => '🍵', 'tag' => 'Baru', 'image' => self::PNG];
        $c = $this->api('POST', '/api/admin/products', $body, $cookie, true)->assertStatus(201);
        $p = $c->json('product');
        $this->assertMatchesRegularExpression('/^\/uploads\/[a-f0-9]{24}\.png$/', $p['image']);
        $img = $this->get($p['image'])->assertStatus(200);
        $this->assertSame('image/png', $img->headers->get('Content-Type'));
        $noImage = $body;
        unset($noImage['image']);
        $u = $this->api('PUT', "/api/admin/products/{$p['id']}", array_merge($noImage, ['price' => 10000, 'stock' => 3]), $cookie, true);
        $this->assertSame(10000, $u->json('product.price'));
        $this->assertSame($p['image'], $u->json('product.image')); // foto dipertahankan
        $r = $this->api('PUT', "/api/admin/products/{$p['id']}", array_merge($body, ['image' => '']), $cookie, true);
        $this->assertSame('', $r->json('product.image'));
        $this->assertFileDoesNotExist($this->uploads.'/'.basename($p['image']));
        $this->api('DELETE', "/api/admin/products/{$p['id']}", null, $cookie, true)->assertStatus(200);
        $this->assertFalse(collect($this->api('GET', '/api/shop')->json('products'))->contains('id', $p['id']));
    }

    public function test_pesanan_lama_tetap_menyimpan_nama_dan_harga_setelah_barang_dihapus(): void
    {
        $cookie = $this->login();
        $p = $this->api('POST', '/api/admin/products', ['name' => 'Sabun', 'unit' => '1 pcs', 'price' => 3000, 'category' => 'Kebutuhan pokok', 'stock' => 5], $cookie, true)->json('product');
        $o = $this->order(['items' => [['id' => $p['id'], 'qty' => 2]]])->json('order');
        $this->api('DELETE', "/api/admin/products/{$p['id']}", null, $cookie, true);
        $list = collect($this->api('GET', '/api/admin/orders', null, $cookie)->json('orders'))->firstWhere('id', $o['id']);
        $this->assertSame('Sabun', $list['items'][0]['name']);
        $this->assertSame(3000, $list['items'][0]['price']);
    }

    public function test_menolak_data_tidak_valid_dan_file_palsu(): void
    {
        $cookie = $this->login();
        $ok = ['name' => 'X', 'unit' => 'u', 'price' => 1000, 'category' => 'Kebutuhan pokok', 'stock' => 1];
        $bads = [
            array_merge($ok, ['price' => -1]), array_merge($ok, ['price' => 1.5]), array_merge($ok, ['stock' => -3]),
            array_merge($ok, ['category' => 'Tidak ada']), array_merge($ok, ['name' => '']),
            array_merge($ok, ['image' => 'data:image/png;base64,'.base64_encode('<?php echo 1;')]),
            array_merge($ok, ['image' => 'data:text/html;base64,PGgxPmhpPC9oMT4=']),
        ];
        foreach ($bads as $b) {
            $this->assertSame(400, $this->api('POST', '/api/admin/products', $b, $cookie, true)->status(), substr(json_encode($b), 0, 70));
        }
        $this->assertSame([], glob($this->uploads.'/*'));
    }

    public function test_kategori_tambah_ganti_nama_barang_ikut_hapus_hanya_jika_kosong(): void
    {
        $cookie = $this->login();
        $add = $this->api('POST', '/api/admin/categories', ['name' => 'Perlengkapan'], $cookie, true);
        $this->assertContains('Perlengkapan', $add->json('categories'));
        $this->api('POST', '/api/admin/categories', ['name' => 'perlengkapan'], $cookie, true)->assertStatus(409);
        $this->api('POST', '/api/admin/products', ['name' => 'Sapu', 'unit' => '1', 'price' => 15000, 'category' => 'Perlengkapan', 'stock' => 2], $cookie, true);
        $ren = $this->api('PUT', '/api/admin/categories', ['name' => 'Perlengkapan', 'newName' => 'Rumah tangga'], $cookie, true);
        $this->assertTrue(collect($ren->json('products'))->contains(fn ($p) => $p['name'] === 'Sapu' && $p['category'] === 'Rumah tangga'));
        $this->api('DELETE', '/api/admin/categories/'.rawurlencode('Rumah tangga'), null, $cookie, true)->assertStatus(409);
        $this->api('POST', '/api/admin/categories', ['name' => 'Kosong'], $cookie, true);
        $del = $this->api('DELETE', '/api/admin/categories/Kosong', null, $cookie, true)->assertStatus(200);
        $this->assertNotContains('Kosong', $del->json('categories'));
    }

    public function test_pengaturan_nama_dan_nomor_whatsapp_divalidasi(): void
    {
        $cookie = $this->login();
        $this->api('PUT', '/api/admin/settings', ['shopName' => 'Toko Sri Binangkit', 'whatsapp' => '0812'], $cookie, true)->assertStatus(400);
        $this->api('PUT', '/api/admin/settings', ['shopName' => 'Toko Sri Binangkit', 'whatsapp' => '6285136336150'], $cookie, true)->assertStatus(200);
        $this->assertSame('6285136336150', $this->api('GET', '/api/shop')->json('shop.whatsappNumber'));
    }

    // ---------------- harga diskon ----------------
    private function discountBase(): array
    {
        return ['name' => 'Gula merah', 'unit' => '500 g', 'price' => 20000, 'category' => 'Kebutuhan pokok', 'stock' => 10];
    }

    public function test_server_memakai_harga_diskon_untuk_total_dan_menyimpan_harga_normal(): void
    {
        $cookie = $this->login();
        $p = $this->api('POST', '/api/admin/products', $this->discountBase() + ['discountPrice' => 15000], $cookie, true)->json('product');
        $this->assertSame(15000, $p['discountPrice']);
        $shop = collect($this->api('GET', '/api/shop')->json('products'))->firstWhere('id', $p['id']);
        $this->assertSame(15000, $shop['discountPrice']);
        $this->assertSame(20000, $shop['price']);
        $o = $this->order(['items' => [['id' => $p['id'], 'qty' => 2]]])->json();
        $this->assertSame(30000, $o['order']['subtotal']); // 2 x 15.000, bukan 2 x 20.000
        $this->assertSame(31000, $o['order']['total']);
        $this->assertSame(15000, $o['order']['items'][0]['price']);
        $this->assertSame(20000, $o['order']['items'][0]['listPrice']);
        $this->assertMatchesRegularExpression('/harga diskon, normal Rp 40\.000/', $o['whatsapp']['text']);
    }

    public function test_diskon_dicabut_harga_kembali_normal_pesanan_lama_tidak_berubah(): void
    {
        $cookie = $this->login();
        $p = $this->api('POST', '/api/admin/products', $this->discountBase() + ['discountPrice' => 15000], $cookie, true)->json('product');
        $old = $this->order(['items' => [['id' => $p['id'], 'qty' => 1]]])->json('order');
        $u = $this->api('PUT', "/api/admin/products/{$p['id']}", $this->discountBase() + ['discountPrice' => null], $cookie, true);
        $this->assertNull($u->json('product.discountPrice'));
        $now = $this->order(['items' => [['id' => $p['id'], 'qty' => 1]]])->json('order');
        $this->assertSame(20000, $now['subtotal']);
        $list = collect($this->api('GET', '/api/admin/orders', null, $cookie)->json('orders'))->firstWhere('id', $old['id']);
        $this->assertSame(15000, $list['subtotal']);
    }

    public function test_diskon_tidak_valid_ditolak(): void
    {
        $cookie = $this->login();
        foreach ([20000, 25000, -1, 1500.5, 'abc'] as $d) {
            $this->assertSame(400, $this->api('POST', '/api/admin/products', $this->discountBase() + ['discountPrice' => $d], $cookie, true)->status(), "diskon $d");
        }
        $this->api('POST', '/api/admin/products', $this->discountBase() + ['discountPrice' => 0], $cookie, true)->assertStatus(201); // harga promo 0 diizinkan
        $p = $this->api('POST', '/api/admin/products', $this->discountBase() + ['discountPrice' => 15000], $cookie, true)->json('product');
        $this->api('PUT', "/api/admin/products/{$p['id']}", array_merge($this->discountBase(), ['price' => 12000, 'discountPrice' => 15000]), $cookie, true)->assertStatus(400);
    }

    // ---------------- profil toko ----------------
    public function test_profil_bawaan_tersedia_untuk_publik(): void
    {
        $s = $this->api('GET', '/api/shop')->json('shop');
        $this->assertSame('', $s['profile']['address']);
        $this->assertSame('Setiap hari · 05.00–21.00', $s['profile']['hours']);
        $this->assertSame([], $s['profile']['photos']);
    }

    public function test_admin_mengisi_alamat_jam_tautan_peta_publik_langsung_melihat(): void
    {
        $cookie = $this->login();
        $body = ['shopName' => 'Toko Sri Binangkit', 'whatsapp' => '6285136336150', 'profile' => ['description' => 'Warung keluarga.', 'address' => 'Jl. Melati No. 5, RT 02/RW 03', 'hours' => 'Setiap hari · 05.00–21.00', 'mapsUrl' => 'https://maps.app.goo.gl/abc123']];
        $this->api('PUT', '/api/admin/settings', $body, $cookie, true)->assertStatus(200);
        $pub = $this->api('GET', '/api/shop')->json('shop.profile');
        $this->assertSame('Jl. Melati No. 5, RT 02/RW 03', $pub['address']);
        $this->assertSame('https://maps.app.goo.gl/abc123', $pub['mapsUrl']);
    }

    public function test_tautan_peta_berbahaya_atau_bukan_google_maps_ditolak(): void
    {
        $cookie = $this->login();
        foreach (['javascript:alert(1)', 'http://maps.google.com/x', 'https://evil.example.com/maps', 'https://google.com.evil.io/x', 'https://user:pw@google.com/x', 'bukan url'] as $u) {
            $this->assertSame(400, $this->api('PUT', '/api/admin/settings', ['shopName' => 'Toko', 'whatsapp' => '', 'profile' => ['mapsUrl' => $u]], $cookie, true)->status(), $u);
        }
        $this->api('PUT', '/api/admin/settings', ['shopName' => 'Toko', 'whatsapp' => '', 'profile' => ['address' => str_repeat('x', 251)]], $cookie, true)->assertStatus(400);
    }

    public function test_foto_toko_tambah_maks_4_hapus_file_palsu_ditolak(): void
    {
        $cookie = $this->login();
        $add = fn ($img) => $this->api('POST', '/api/admin/profile/photos', ['image' => $img], $cookie, true);
        $first = $add(self::PNG)->assertStatus(201);
        $file = $first->json('photos.0');
        $this->assertMatchesRegularExpression('/^\/uploads\/[a-f0-9]{24}\.png$/', $file);
        $this->get($file)->assertStatus(200);
        $add('data:image/png;base64,'.base64_encode('bukan gambar'))->assertStatus(400);
        for ($i = 0; $i < 3; $i++) {
            $add(self::PNG)->assertStatus(201);
        }
        $add(self::PNG)->assertStatus(409); // sudah 4
        $this->assertCount(4, $this->api('GET', '/api/shop')->json('shop.profile.photos'));
        $del = $this->api('DELETE', '/api/admin/profile/photos/'.basename($file), null, $cookie, true);
        $this->assertCount(3, $del->json('photos'));
        $this->api('DELETE', '/api/admin/profile/photos/ffffffffffffffffffffffff.png', null, $cookie, true)->assertStatus(404);
        $this->api('POST', '/api/admin/profile/photos', ['image' => self::PNG], null, true)->assertStatus(401);
    }

    // ---------------- varian barang ----------------
    private function variantBase(): array
    {
        return ['name' => 'Minyak Tes', 'unit' => 'x', 'price' => 1, 'stock' => 0, 'category' => 'Kebutuhan pokok'];
    }

    private function vs(): array
    {
        return [
            ['label' => '1 liter', 'price' => 17500, 'stock' => 5],
            ['label' => '½ liter', 'price' => 9500, 'discountPrice' => 8500, 'stock' => 3],
        ];
    }

    private function mk(array $over = []): array
    {
        $cookie = $this->login();
        $r = $this->api('POST', '/api/admin/products', array_merge($this->variantBase(), ['variants' => $this->vs(), 'description' => 'Minyak sawit'], $over), $cookie, true);

        return [$cookie, $r];
    }

    public function test_barang_bervarian_ringkasan_harga_termurah_total_stok_deskripsi(): void
    {
        [, $r] = $this->mk();
        $r->assertStatus(201);
        $p = $r->json('product');
        $this->assertCount(2, $p['variants']);
        $this->assertSame(8, $p['stock']);
        $this->assertSame(9500, $p['price']);
        $this->assertSame(8500, $p['discountPrice']);
        $this->assertSame('½ liter', $p['unit']);
        $this->assertSame('Minyak sawit', $p['description']);
        $shop = collect($this->api('GET', '/api/shop')->json('products'))->firstWhere('id', $p['id']);
        $this->assertSame(8500, $shop['variants'][1]['discountPrice']);
    }

    public function test_validasi_varian_nama_ganda_diskon_lebih_besar_maksimal_8(): void
    {
        $this->mk(['variants' => [['label' => 'A', 'price' => 100, 'stock' => 1], ['label' => 'a', 'price' => 200, 'stock' => 1]]])[1]->assertStatus(400);
        $this->mk(['variants' => [['label' => 'A', 'price' => 100, 'discountPrice' => 100, 'stock' => 1]]])[1]->assertStatus(400);
        $many = array_map(fn ($i) => ['label' => "V$i", 'price' => 100, 'stock' => 1], range(0, 8));
        $this->mk(['variants' => $many])[1]->assertStatus(400);
    }

    public function test_pesanan_varian_harga_dan_stok_per_varian_ringkasan_ikut_turun(): void
    {
        $p = $this->mk()[1]->json('product');
        $small = $p['variants'][1];
        $o = $this->order(['items' => [['id' => $p['id'], 'variantId' => $small['id'], 'qty' => 2]]])->assertStatus(201);
        $this->assertSame(2 * 8500, $o->json('order.subtotal'));
        $this->assertSame('½ liter', $o->json('order.items.0.unit'));
        $this->assertSame(9500, $o->json('order.items.0.listPrice'));
        $after = collect($this->api('GET', '/api/shop')->json('products'))->firstWhere('id', $p['id']);
        $this->assertSame(1, $after['variants'][1]['stock']);
        $this->assertSame(5, $after['variants'][0]['stock']);
        $this->assertSame(6, $after['stock']);
    }

    public function test_pesanan_varian_ditolak_tanpa_varian_varian_asing_stok_kurang(): void
    {
        $p = $this->mk()[1]->json('product');
        $this->order(['items' => [['id' => $p['id'], 'qty' => 1]]])->assertStatus(400);
        $this->order(['items' => [['id' => $p['id'], 'variantId' => 999999, 'qty' => 1]]])->assertStatus(400);
        $this->order(['items' => [['id' => 'minyak', 'variantId' => $p['variants'][0]['id'], 'qty' => 1]]])->assertStatus(400);
        $over = $this->order(['items' => [['id' => $p['id'], 'variantId' => $p['variants'][0]['id'], 'qty' => 6]]])->assertStatus(409);
        $this->assertStringContainsString('1 liter', $over->json('error'));
    }

    public function test_dua_varian_barang_sama_boleh_dalam_satu_pesanan_batal_mengembalikan_stok_varian(): void
    {
        [$cookie, $r] = $this->mk();
        $p = $r->json('product');
        [$a, $b] = $p['variants'];
        $o = $this->order(['items' => [['id' => $p['id'], 'variantId' => $a['id'], 'qty' => 1], ['id' => $p['id'], 'variantId' => $b['id'], 'qty' => 1]]])->assertStatus(201);
        $this->order(['items' => [['id' => $p['id'], 'variantId' => $a['id'], 'qty' => 1], ['id' => $p['id'], 'variantId' => $a['id'], 'qty' => 1]]])->assertStatus(400);
        $this->api('PATCH', '/api/admin/orders/'.$o->json('order.id'), ['status' => 'cancelled'], $cookie, true)->assertStatus(200);
        $back = collect($this->api('GET', '/api/shop')->json('products'))->firstWhere('id', $p['id']);
        $this->assertSame([5, 3], array_column($back['variants'], 'stock'));
        $this->assertSame(8, $back['stock']);
    }

    public function test_ubah_varian_mempertahankan_id_hapus_semua_varian_kembali_ke_harga_biasa(): void
    {
        [$cookie, $r] = $this->mk();
        $p = $r->json('product');
        $upd = $this->api('PUT', "/api/admin/products/{$p['id']}", array_merge($this->variantBase(), ['variants' => [
            ['id' => $p['variants'][0]['id'], 'label' => '1 liter', 'price' => 18000, 'stock' => 4], ['label' => '2 liter', 'price' => 33000, 'stock' => 2],
        ]]), $cookie, true)->assertStatus(200);
        $this->assertSame($p['variants'][0]['id'], $upd->json('product.variants.0.id'));
        $this->assertCount(2, $upd->json('product.variants'));
        $this->assertSame(18000, $upd->json('product.price'));
        $keep = $this->api('PUT', "/api/admin/products/{$p['id']}", $this->variantBase(), $cookie, true);
        $this->assertCount(2, $keep->json('product.variants'));
        $clear = $this->api('PUT', "/api/admin/products/{$p['id']}", array_merge($this->variantBase(), ['price' => 20000, 'stock' => 7, 'unit' => '1 liter', 'variants' => []]), $cookie, true);
        $this->assertCount(0, $clear->json('product.variants'));
        $this->assertSame(20000, $clear->json('product.price'));
        $this->assertSame(7, $clear->json('product.stock'));
    }

    // ---------------- admin: kata sandi dan pembatasan ----------------
    public function test_ganti_kata_sandi_lama_salah_ditolak_baru_berlaku(): void
    {
        $cookie = $this->login();
        $this->api('POST', '/api/admin/password', ['current' => 'bukan', 'next' => 'sandi-baru-123'], $cookie, true)->assertStatus(400);
        $this->api('POST', '/api/admin/password', ['current' => self::PASSWORD, 'next' => 'pendek'], $cookie, true)->assertStatus(400);
        $other = $this->login();
        $this->api('POST', '/api/admin/password', ['current' => self::PASSWORD, 'next' => 'sandi-baru-123'], $cookie, true)->assertStatus(200);
        $this->api('POST', '/api/admin/login', ['password' => self::PASSWORD])->assertStatus(401);
        $this->api('POST', '/api/admin/login', ['password' => 'sandi-baru-123'])->assertStatus(200);
        $this->api('GET', '/api/admin/orders', null, $cookie)->assertStatus(200); // sesi yang mengganti tetap masuk
        $this->api('GET', '/api/admin/orders', null, $other)->assertStatus(401); // sesi lain dikeluarkan
    }

    public function test_logout_menghapus_sesi(): void
    {
        $cookie = $this->login();
        $this->api('POST', '/api/admin/logout', null, $cookie, true)->assertStatus(200);
        $this->api('GET', '/api/admin/orders', null, $cookie)->assertStatus(401);
    }

    public function test_login_dibatasi_setelah_5_kali_gagal_walau_lalu_benar(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->api('POST', '/api/admin/login', ['password' => 'salah-'.$i]);
        }
        $this->api('POST', '/api/admin/login', ['password' => self::PASSWORD])->assertStatus(429);
    }

    public function test_pembatasan_pesanan_per_ip(): void
    {
        config(['toko.limits.order' => 2]);
        $this->order()->assertStatus(201);
        $this->order()->assertStatus(201);
        $this->order()->assertStatus(429);
    }
}
