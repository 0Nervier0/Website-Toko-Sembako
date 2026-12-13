<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Alamat admin rahasia, barcode, kasir toko (penjualan offline), dan data untuk resi. */
class StoreTest extends TestCase
{
    // ---------------- alamat admin rahasia ----------------
    public function test_halaman_toko_tanpa_tombol_admin_dan_admin_hanya_di_alamat_rahasia(): void
    {
        $home = $this->get('/')->assertStatus(200)->getContent();
        $this->assertStringNotContainsString('openAdmin', $home);
        $this->assertStringNotContainsString('toko-admin', $home);

        $r = $this->get('/kelola-uji-123')->assertStatus(200);
        $this->assertStringContainsString('<meta name="toko-admin" content="1">', $r->getContent());
        $this->assertStringContainsString('noindex', $r->getContent());
        $this->assertSame('noindex, nofollow', $r->headers->get('X-Robots-Tag'));
        $this->assertStringContainsString('no-store', $r->headers->get('Cache-Control'));

        $this->get('/admin')->assertStatus(404);
        $this->get('/kelola-uji-124')->assertStatus(404);
    }

    public function test_alamat_admin_divalidasi(): void
    {
        $this->assertTrue(\App\Support\AdminPath::isValid('kelola-abc123'));
        $this->assertFalse(\App\Support\AdminPath::isValid('pendek'));
        $this->assertFalse(\App\Support\AdminPath::isValid('admin'));
        $this->assertFalse(\App\Support\AdminPath::isValid('ada/garis-miring'));
        $this->assertFalse(\App\Support\AdminPath::isValid('index.php'));
        $this->assertMatchesRegularExpression('/^kelola-[0-9a-f]{12}$/', \App\Support\AdminPath::generate());
    }

    // ---------------- barcode ----------------
    private function editMinyak(string $cookie, array $over = [])
    {
        return $this->api('PUT', '/api/admin/products/minyak', array_merge([
            'name' => 'Minyak goreng', 'price' => 17500, 'unit' => '1 liter', 'category' => 'Kebutuhan pokok', 'stock' => 10,
        ], $over), $cookie, true);
    }

    public function test_barcode_disimpan_huruf_besar_dan_tampil_di_katalog(): void
    {
        $cookie = $this->login();
        $this->editMinyak($cookie, ['barcode' => ' 8991234567890 '])->assertStatus(200)->assertJsonPath('product.barcode', '8991234567890');
        $this->editMinyak($cookie, ['barcode' => 'ab-12.x'])->assertStatus(200)->assertJsonPath('product.barcode', 'AB-12.X');
        $shop = collect($this->api('GET', '/api/shop')->json('products'))->firstWhere('id', 'minyak');
        $this->assertSame('AB-12.X', $shop['barcode']);
        $this->editMinyak($cookie, ['barcode' => ''])->assertStatus(200)->assertJsonPath('product.barcode', '');
        $this->assertNull(DB::table('products')->where('id', 'minyak')->value('barcode'));
    }

    public function test_barcode_tidak_valid_atau_ganda_ditolak(): void
    {
        $cookie = $this->login();
        $this->editMinyak($cookie, ['barcode' => '12'])->assertStatus(400);
        $this->editMinyak($cookie, ['barcode' => 'ada spasi'])->assertStatus(400);
        $this->editMinyak($cookie, ['barcode' => str_repeat('1', 33)])->assertStatus(400);
        $this->editMinyak($cookie, ['barcode' => '8990001'])->assertStatus(200);

        // dipakai barang lain
        $r = $this->api('PUT', '/api/admin/products/gula', ['name' => 'Gula pasir', 'price' => 17500, 'unit' => '1 kg', 'category' => 'Kebutuhan pokok', 'stock' => 8, 'barcode' => '8990001'], $cookie, true);
        $r->assertStatus(409);
        $this->assertStringContainsString('Minyak goreng', $r->json('error'));

        // dipakai varian barang lain, dan ganda di dalam satu barang
        $base = ['name' => 'Kecap', 'unit' => 'x', 'price' => 1, 'stock' => 0, 'category' => 'Kebutuhan pokok'];
        $this->api('POST', '/api/admin/products', $base + ['variants' => [['label' => 'Botol', 'price' => 9000, 'stock' => 2, 'barcode' => '8990001']]], $cookie, true)->assertStatus(409);
        $this->api('POST', '/api/admin/products', $base + ['variants' => [['label' => 'Botol', 'price' => 9000, 'stock' => 2, 'barcode' => '777001'], ['label' => 'Sachet', 'price' => 2000, 'stock' => 2, 'barcode' => '777001']]], $cookie, true)->assertStatus(400);
        $this->assertSame(12, DB::table('products')->count());
    }

    public function test_barcode_varian_bisa_ditukar_dan_barcode_barang_dikosongkan_saat_ada_varian(): void
    {
        $cookie = $this->login();
        $base = ['name' => 'Kecap', 'unit' => 'x', 'price' => 1, 'stock' => 0, 'category' => 'Kebutuhan pokok', 'barcode' => '555000'];
        $r = $this->api('POST', '/api/admin/products', $base + ['variants' => [['label' => 'Botol', 'price' => 9000, 'stock' => 2, 'barcode' => '555001'], ['label' => 'Sachet', 'price' => 2000, 'stock' => 5, 'barcode' => '555002']]], $cookie, true)->assertStatus(201);
        $p = $r->json('product');
        $this->assertSame('', $p['barcode']);
        $this->assertSame(['555001', '555002'], array_column($p['variants'], 'barcode'));
        $swap = [
            ['id' => $p['variants'][0]['id'], 'label' => 'Botol', 'price' => 9000, 'stock' => 2, 'barcode' => '555002'],
            ['id' => $p['variants'][1]['id'], 'label' => 'Sachet', 'price' => 2000, 'stock' => 5, 'barcode' => '555001'],
        ];
        $r = $this->api('PUT', "/api/admin/products/{$p['id']}", $base + ['variants' => $swap], $cookie, true)->assertStatus(200);
        $this->assertSame(['555002', '555001'], array_column($r->json('product.variants'), 'barcode'));
        // Barcode bebas lagi setelah barangnya dihapus
        $this->api('DELETE', "/api/admin/products/{$p['id']}", null, $cookie, true)->assertStatus(200);
        $this->editMinyak($cookie, ['barcode' => '555001'])->assertStatus(200);
    }

    // ---------------- kasir toko ----------------
    private function sale(string $cookie, array $over = [])
    {
        return $this->api('POST', '/api/admin/sales', array_merge([
            'items' => [['id' => 'minyak', 'qty' => 2], ['id' => 'mie', 'qty' => 3]],
            'payment' => 'Tunai',
            'cashReceived' => 50000,
        ], $over), $cookie, true);
    }

    public function test_kasir_wajib_login_dan_header(): void
    {
        $this->api('POST', '/api/admin/sales', ['items' => [['id' => 'mie', 'qty' => 1]], 'payment' => 'Tunai'], null, true)->assertStatus(401);
        $cookie = $this->login();
        $this->api('POST', '/api/admin/sales', ['items' => [['id' => 'mie', 'qty' => 1]], 'payment' => 'Tunai'], $cookie, false)->assertStatus(403);
    }

    public function test_penjualan_toko_lunas_stok_berkurang_kembalian_dihitung(): void
    {
        $cookie = $this->login();
        $minyak = $this->stockOf('minyak');
        $mie = $this->stockOf('mie');
        $r = $this->sale($cookie, ['customerName' => 'Pak RT', 'note' => 'bayar pas', 'shipping' => 9999, 'total' => 1])->assertStatus(201);
        $o = $r->json('order');
        $this->assertMatchesRegularExpression('/^KS-\d{8}$/', $o['id']);
        $this->assertSame('store', $o['channel']);
        $this->assertSame('paid', $o['status']);
        $this->assertNotNull($o['confirmedAt']);
        $this->assertSame(35000 + 10500, $o['total']);
        $this->assertSame(0, $o['shipping']);
        $this->assertSame(50000, $o['cashReceived']);
        $this->assertSame(50000 - 45500, $o['change']);
        $this->assertSame('Pak RT', $o['customer']['name']);
        $this->assertSame('Beli langsung di toko', $o['delivery']);
        $this->assertSame($minyak - 2, $this->stockOf('minyak'));
        $this->assertSame($mie - 3, $this->stockOf('mie'));

        // ikut daftar pesanan admin dengan saluran yang benar
        $list = collect($this->api('GET', '/api/admin/orders', null, $cookie, true)->json('orders'));
        $this->assertSame('store', $list->firstWhere('id', $o['id'])['channel']);
    }

    public function test_tunai_tanpa_uang_diterima_dianggap_uang_pas_nontunai_tanpa_kembalian(): void
    {
        $cookie = $this->login();
        $o = $this->sale($cookie, ['cashReceived' => null])->assertStatus(201)->json('order');
        $this->assertSame($o['total'], $o['cashReceived']);
        $this->assertSame(0, $o['change']);
        $this->assertSame('Pembeli di toko', $o['customer']['name']);
        $o = $this->sale($cookie, ['payment' => 'QRIS', 'cashReceived' => 999999])->assertStatus(201)->json('order');
        $this->assertNull($o['cashReceived']);
        $this->assertNull($o['change']);
    }

    public function test_penjualan_toko_ditolak_bila_data_salah_dan_stok_tidak_berubah(): void
    {
        $cookie = $this->login();
        $before = $this->stockOf('minyak');
        $this->assertStringContainsString('kurang', $this->sale($cookie, ['cashReceived' => 1000])->assertStatus(400)->json('error'));
        $this->sale($cookie, ['payment' => 'Tunai saat diterima'])->assertStatus(400);
        $this->sale($cookie, ['items' => []])->assertStatus(400);
        $this->sale($cookie, ['cashReceived' => -5])->assertStatus(400);
        $this->sale($cookie, ['items' => [['id' => 'minyak', 'qty' => 11]]])->assertStatus(409);
        // sayur stok 0 tidak bisa dijual di kasir (tidak ada pre-order)
        $this->assertStringContainsString('Perbarui stok', $this->sale($cookie, ['items' => [['id' => 'bayam', 'qty' => 1]]])->assertStatus(409)->json('error'));
        $this->assertSame($before, $this->stockOf('minyak'));
        $this->assertSame(0, DB::table('orders')->count());
    }

    public function test_penjualan_varian_memakai_harga_dan_stok_varian(): void
    {
        $cookie = $this->login();
        $p = $this->api('POST', '/api/admin/products', ['name' => 'Kecap', 'unit' => 'x', 'price' => 1, 'stock' => 0, 'category' => 'Kebutuhan pokok', 'variants' => [
            ['label' => 'Botol', 'price' => 9000, 'stock' => 2, 'barcode' => '555001'],
            ['label' => 'Sachet', 'price' => 2000, 'discountPrice' => 1500, 'stock' => 5, 'barcode' => '555002'],
        ]], $cookie, true)->json('product');
        $sachet = $p['variants'][1]['id'];
        $o = $this->sale($cookie, ['items' => [['id' => $p['id'], 'variantId' => $sachet, 'qty' => 4]], 'cashReceived' => 10000])->assertStatus(201)->json('order');
        $this->assertSame(6000, $o['total']);
        $this->assertSame(4000, $o['change']);
        $this->assertSame('Sachet', $o['items'][0]['unit']);
        $this->assertSame(1, (int) DB::table('product_variants')->where('id', $sachet)->value('stock'));
        $this->assertSame(3, $this->stockOf($p['id']));
    }

    public function test_batal_penjualan_toko_mengembalikan_stok_sekali_saja(): void
    {
        $cookie = $this->login();
        $before = $this->stockOf('minyak');
        $id = $this->sale($cookie)->json('order.id');
        $this->api('PATCH', "/api/admin/orders/$id", ['status' => 'paid'], $cookie, true)->assertStatus(409);
        $this->api('PATCH', "/api/admin/orders/$id", ['status' => 'cancelled'], $cookie, true)->assertStatus(200)->assertJsonPath('order.status', 'cancelled');
        $this->assertSame($before, $this->stockOf('minyak'));
        $this->api('PATCH', "/api/admin/orders/$id", ['status' => 'cancelled'], $cookie, true)->assertStatus(409);
        $this->assertSame($before, $this->stockOf('minyak'));
    }

    public function test_penjualan_toko_tidak_bisa_dicek_lewat_status_publik(): void
    {
        $cookie = $this->login();
        $id = $this->sale($cookie)->json('order.id');
        $this->api('POST', '/api/orders/status', ['orderId' => $id, 'phone' => ''])->assertStatus(404);
        $this->api('POST', '/api/orders/status', ['orderId' => $id, 'phone' => 'abc'])->assertStatus(404);
        // pesanan online tetap bisa dicek seperti biasa dan bersaluran online
        $online = $this->order()->assertStatus(201)->json('order');
        $this->assertSame('online', $online['channel']);
        $this->assertNull($online['cashReceived']);
        $this->api('POST', '/api/orders/status', ['orderId' => $online['id'], 'phone' => '081234567890'])->assertStatus(200);
    }
}
