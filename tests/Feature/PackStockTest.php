<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Satuan bertingkat (sachet, renceng, dus), stok masuk lewat scan, dan pendaftaran barcode baru. */
class PackStockTest extends TestCase
{
    private function mieBody(array $over = []): array
    {
        return array_merge([
            'name' => 'Mi instan', 'price' => 3500, 'unit' => 'bungkus', 'category' => 'Kebutuhan pokok', 'stock' => 24,
            'barcode' => '8991001000028',
            'packs' => [
                ['label' => 'Renceng', 'qty' => 5, 'price' => 16500, 'barcode' => '8991001000097'],
                ['label' => 'Dus', 'qty' => 40, 'price' => null, 'barcode' => '18991001000025'],
            ],
        ], $over);
    }

    private function setupMie(string $cookie, array $over = []): array
    {
        return $this->api('PUT', '/api/admin/products/mie', $this->mieBody($over), $cookie, true)->assertStatus(200)->json('product');
    }

    private function packId(array $product, string $label): int
    {
        return collect($product['packs'])->firstWhere('label', $label)['id'];
    }

    public function test_kemasan_disimpan_dan_tampil_di_katalog(): void
    {
        $cookie = $this->login();
        $p = $this->setupMie($cookie);
        $this->assertCount(2, $p['packs']);
        $this->assertSame(['Renceng', 5, 16500, '8991001000097'], [$p['packs'][0]['label'], $p['packs'][0]['qty'], $p['packs'][0]['price'], $p['packs'][0]['barcode']]);
        $this->assertNull($p['packs'][1]['price']);

        $shop = collect($this->api('GET', '/api/shop')->json('products'))->firstWhere('id', 'mie');
        $this->assertCount(2, $shop['packs']);
        $this->assertSame([], collect($this->api('GET', '/api/shop')->json('products'))->firstWhere('id', 'minyak')['packs']);

        // id kemasan tetap saat diubah, kemasan yang tidak dikirim dihapus
        $rid = $this->packId($p, 'Renceng');
        $p2 = $this->setupMie($cookie, ['packs' => [['id' => $rid, 'label' => 'Renceng', 'qty' => 10, 'price' => 32000, 'barcode' => '8991001000097']]]);
        $this->assertSame($rid, $p2['packs'][0]['id']);
        $this->assertSame(10, $p2['packs'][0]['qty']);
        $this->assertCount(1, $p2['packs']);

        // tanpa kunci packs, kemasan lama tetap
        $p3 = $this->api('PUT', '/api/admin/products/mie', array_diff_key($this->mieBody(), ['packs' => 1]), $cookie, true)->assertStatus(200)->json('product');
        $this->assertCount(1, $p3['packs']);

        // hapus barang ikut menghapus kemasan
        $this->api('DELETE', '/api/admin/products/mie', null, $cookie, true)->assertStatus(200);
        $this->assertSame(0, DB::table('product_packs')->count());
    }

    public function test_kemasan_tidak_valid_ditolak(): void
    {
        $cookie = $this->login();
        $bad = [
            [['label' => '', 'qty' => 5]],
            [['label' => 'Renceng', 'qty' => 1]],
            [['label' => 'Renceng', 'qty' => 2.5]],
            [['label' => 'Renceng', 'qty' => 10001]],
            [['label' => 'Renceng', 'qty' => 5, 'price' => -1]],
            [['label' => 'Renceng', 'qty' => 5], ['label' => 'renceng', 'qty' => 10]],
            [['label' => 'Bungkus', 'qty' => 5]],
            [['label' => 'A', 'qty' => 2], ['label' => 'B', 'qty' => 3], ['label' => 'C', 'qty' => 4], ['label' => 'D', 'qty' => 5], ['label' => 'E', 'qty' => 6]],
            [['label' => 'Renceng', 'qty' => 5, 'barcode' => '12']],
            [['label' => 'Renceng', 'qty' => 5, 'barcode' => '8991001000028']], // sama dengan barcode barangnya
            [['label' => 'Renceng', 'qty' => 5, 'barcode' => '777123'], ['label' => 'Dus', 'qty' => 40, 'barcode' => '777123']],
        ];
        foreach ($bad as $i => $packs) {
            $r = $this->api('PUT', '/api/admin/products/mie', $this->mieBody(['packs' => $packs]), $cookie, true);
            $this->assertContains($r->status(), [400, 409], "kasus $i");
        }
        $this->assertSame(0, DB::table('product_packs')->count());

        // barang bervarian tidak boleh punya kemasan
        $base = ['name' => 'Kecap', 'unit' => 'x', 'price' => 1, 'stock' => 0, 'category' => 'Kebutuhan pokok'];
        $this->api('POST', '/api/admin/products', $base + [
            'variants' => [['label' => 'Botol', 'price' => 9000, 'stock' => 2]],
            'packs' => [['label' => 'Dus', 'qty' => 12]],
        ], $cookie, true)->assertStatus(400);
        $this->setupMie($cookie);
        $this->api('PUT', '/api/admin/products/mie', array_diff_key($this->mieBody(), ['packs' => 1]) + [
            'variants' => [['label' => 'Goreng', 'price' => 3500, 'stock' => 5]],
        ], $cookie, true)->assertStatus(400);
    }

    public function test_barcode_kemasan_unik_di_semua_barang(): void
    {
        $cookie = $this->login();
        $this->setupMie($cookie);
        $r = $this->api('PUT', '/api/admin/products/minyak', [
            'name' => 'Minyak goreng', 'price' => 17500, 'unit' => '1 liter', 'category' => 'Kebutuhan pokok', 'stock' => 10, 'barcode' => '8991001000097',
        ], $cookie, true)->assertStatus(409);
        $this->assertStringContainsString('Renceng', $r->json('error'));
        $this->api('PUT', '/api/admin/products/minyak', [
            'name' => 'Minyak goreng', 'price' => 17500, 'unit' => '1 liter', 'category' => 'Kebutuhan pokok', 'stock' => 10,
            'packs' => [['label' => 'Dus', 'qty' => 12, 'barcode' => '18991001000025']],
        ], $cookie, true)->assertStatus(409);
        // barcode bisa dipindah antar kemasan di barang yang sama
        $p = $this->setupMie($cookie, ['packs' => [
            ['label' => 'Renceng', 'qty' => 5, 'price' => 16500, 'barcode' => '18991001000025'],
            ['label' => 'Dus', 'qty' => 40, 'barcode' => '8991001000097'],
        ]]);
        $this->assertSame('18991001000025', $p['packs'][0]['barcode']);
    }

    public function test_jual_per_renceng_di_kasir_mengurangi_stok_satuan_dan_batal_mengembalikan(): void
    {
        $cookie = $this->login();
        $p = $this->setupMie($cookie);
        $rid = $this->packId($p, 'Renceng');
        $r = $this->api('POST', '/api/admin/sales', [
            'payment' => 'Tunai', 'cashReceived' => 50000,
            'items' => [['id' => 'mie', 'packId' => $rid, 'qty' => 2], ['id' => 'mie', 'qty' => 3]],
        ], $cookie, true)->assertStatus(201);
        $o = $r->json('order');
        $this->assertSame(2 * 16500 + 3 * 3500, $o['total']);
        $this->assertSame(24 - 10 - 3, $this->stockOf('mie'));
        $line = collect($o['items'])->firstWhere('packId', $rid);
        $this->assertSame('Renceng', $line['unit']);
        $this->assertSame(16500, $line['price']);
        $this->assertSame(5, $line['packQty']);
        $this->assertSame(10, (int) DB::table('order_items')->where('order_id', $o['id'])->where('pack_id', $rid)->value('stock_reserved'));

        $this->api('PATCH', '/api/admin/orders/'.$o['id'], ['status' => 'cancelled'], $cookie, true)->assertStatus(200);
        $this->assertSame(24, $this->stockOf('mie'));
    }

    public function test_stok_kemasan_dihitung_bersama_satuan_dan_kemasan_tanpa_harga_ditolak(): void
    {
        $cookie = $this->login();
        $p = $this->setupMie($cookie);
        $rid = $this->packId($p, 'Renceng');
        $did = $this->packId($p, 'Dus');
        // 4 renceng = 20, ditambah 5 bungkus = 25 > 24
        $r = $this->api('POST', '/api/admin/sales', ['payment' => 'QRIS', 'items' => [['id' => 'mie', 'packId' => $rid, 'qty' => 4], ['id' => 'mie', 'qty' => 5]]], $cookie, true)->assertStatus(409);
        $this->assertStringContainsString('tinggal 4', $r->json('error'));
        $r = $this->api('POST', '/api/admin/sales', ['payment' => 'QRIS', 'items' => [['id' => 'mie', 'qty' => 5], ['id' => 'mie', 'packId' => $rid, 'qty' => 4]]], $cookie, true)->assertStatus(409);
        $this->assertStringContainsString('tinggal 3 Renceng', $r->json('error'));
        // dus belum punya harga jual
        $r = $this->api('POST', '/api/admin/sales', ['payment' => 'QRIS', 'items' => [['id' => 'mie', 'packId' => $did, 'qty' => 1]]], $cookie, true)->assertStatus(400);
        $this->assertStringContainsString('belum punya harga', $r->json('error'));
        // kemasan milik barang lain / varian + kemasan
        $this->api('POST', '/api/admin/sales', ['payment' => 'QRIS', 'items' => [['id' => 'minyak', 'packId' => $rid, 'qty' => 1]]], $cookie, true)->assertStatus(400);
        $this->api('POST', '/api/admin/sales', ['payment' => 'QRIS', 'items' => [['id' => 'mie', 'packId' => $rid, 'variantId' => 1, 'qty' => 1]]], $cookie, true)->assertStatus(400);
        $this->assertSame(24, $this->stockOf('mie'));
    }

    public function test_pembeli_online_bisa_pesan_per_renceng(): void
    {
        $cookie = $this->login();
        $rid = $this->packId($this->setupMie($cookie), 'Renceng');
        $r = $this->order(['items' => [['id' => 'mie', 'packId' => $rid, 'qty' => 1]]])->assertStatus(201);
        $this->assertSame(16500, $r->json('order.subtotal'));
        $this->assertSame(19, $this->stockOf('mie'));
        $this->assertStringContainsString('Renceng', $r->json('whatsappText') ?? json_encode($r->json()));
        // lima renceng = 25 > sisa 19
        $this->order(['items' => [['id' => 'mie', 'packId' => $rid, 'qty' => 5]]])->assertStatus(409);
    }

    public function test_stok_masuk_menambah_stok_dari_dus_dan_mencatat_riwayat(): void
    {
        $this->api('POST', '/api/admin/stock-in', ['items' => [['id' => 'mie', 'qty' => 1]]], null, true)->assertStatus(401);
        $cookie = $this->login();
        $p = $this->setupMie($cookie);
        $did = $this->packId($p, 'Dus');
        $r = $this->api('POST', '/api/admin/stock-in', [
            'items' => [['id' => 'mie', 'packId' => $did, 'qty' => 2], ['id' => 'minyak', 'qty' => 6]],
            'note' => 'Dari agen',
        ], $cookie, true)->assertStatus(201);
        $this->assertSame(2, $r->json('saved'));
        $this->assertSame(24 + 80, $this->stockOf('mie'));
        $this->assertSame(16, $this->stockOf('minyak'));
        $mieEntry = collect($r->json('entries'))->firstWhere('productId', 'mie');
        $this->assertSame(['Dus', 40, 2, 80, 'bungkus', 104, 'Dari agen'], [$mieEntry['unit'], $mieEntry['packQty'], $mieEntry['qty'], $mieEntry['units'], $mieEntry['baseUnit'], $mieEntry['stockAfter'], $mieEntry['note']]);

        $list = $this->api('GET', '/api/admin/stock-in', null, $cookie, true)->assertStatus(200)->json('entries');
        $this->assertCount(2, $list);
        $this->assertSame('Minyak goreng', $list[0]['name']);
    }

    public function test_stok_masuk_varian_dan_data_salah(): void
    {
        $cookie = $this->login();
        $base = ['name' => 'Kecap', 'unit' => 'x', 'price' => 1, 'stock' => 0, 'category' => 'Kebutuhan pokok'];
        $k = $this->api('POST', '/api/admin/products', $base + ['variants' => [['label' => 'Botol', 'price' => 9000, 'stock' => 2], ['label' => 'Sachet', 'price' => 2000, 'stock' => 1]]], $cookie, true)->assertStatus(201)->json('product');
        $vid = $k['variants'][1]['id'];
        $this->api('POST', '/api/admin/stock-in', ['items' => [['id' => $k['id'], 'variantId' => $vid, 'qty' => 9]]], $cookie, true)->assertStatus(201);
        $this->assertSame(10, (int) DB::table('product_variants')->where('id', $vid)->value('stock'));
        $this->assertSame(12, $this->stockOf($k['id']));

        $before = $this->stockOf('minyak');
        foreach ([
            ['items' => []],
            ['items' => [['id' => $k['id'], 'qty' => 1]]], // varian wajib dipilih
            ['items' => [['id' => 'minyak', 'qty' => 0]]],
            ['items' => [['id' => 'minyak', 'qty' => 1000]]],
            ['items' => [['id' => 'tidak-ada', 'qty' => 1]]],
            ['items' => [['id' => 'minyak', 'qty' => 1], ['id' => 'minyak', 'qty' => 2]]],
            ['items' => [['id' => 'minyak', 'qty' => 1], ['id' => 'tidak-ada', 'qty' => 1]]], // satu salah, semua batal
            ['items' => [['id' => 'minyak', 'qty' => 1]], 'note' => str_repeat('a', 201)],
            ['items' => [['id' => 'minyak', 'packId' => 999, 'qty' => 1]]],
        ] as $i => $body) {
            $this->assertSame(400, $this->api('POST', '/api/admin/stock-in', $body, $cookie, true)->status(), "kasus $i");
        }
        $this->assertSame($before, $this->stockOf('minyak'));
        $this->assertSame(1, DB::table('stock_entries')->count());

        // batas stok
        DB::table('products')->where('id', 'minyak')->update(['stock' => 999_990]);
        $this->api('POST', '/api/admin/stock-in', ['items' => [['id' => 'minyak', 'qty' => 11]]], $cookie, true)->assertStatus(400);
    }

    public function test_daftarkan_barcode_baru_sebagai_kemasan_atau_satuan(): void
    {
        $cookie = $this->login();
        // kemasan baru untuk minyak
        $p = $this->api('POST', '/api/admin/barcodes', [
            'barcode' => '18990000000012', 'productId' => 'minyak', 'as' => 'pack', 'pack' => ['label' => 'Dus', 'qty' => 12, 'price' => null],
        ], $cookie, true)->assertStatus(200)->json('product');
        $this->assertSame('18990000000012', $p['packs'][0]['barcode']);
        $this->assertSame(12, $p['packs'][0]['qty']);
        // barcode yang sama tidak bisa didaftarkan lagi
        $this->api('POST', '/api/admin/barcodes', ['barcode' => '18990000000012', 'productId' => 'gula', 'as' => 'base'], $cookie, true)->assertStatus(409);
        // satuan dasar
        $this->api('POST', '/api/admin/barcodes', ['barcode' => '8990000000015', 'productId' => 'gula', 'as' => 'base'], $cookie, true)
            ->assertStatus(200)->assertJsonPath('product.barcode', '8990000000015');
        // gula sudah punya barcode
        $this->api('POST', '/api/admin/barcodes', ['barcode' => '8990000000022', 'productId' => 'gula', 'as' => 'base'], $cookie, true)->assertStatus(409);
        // data salah
        $this->api('POST', '/api/admin/barcodes', ['barcode' => '8990000000039', 'productId' => 'tidak-ada', 'as' => 'base'], $cookie, true)->assertStatus(404);
        $this->api('POST', '/api/admin/barcodes', ['barcode' => '8990000000039', 'productId' => 'beras', 'as' => 'lain'], $cookie, true)->assertStatus(400);
        $this->api('POST', '/api/admin/barcodes', ['barcode' => '8990000000039', 'productId' => 'beras', 'as' => 'pack', 'pack' => ['label' => 'Karung', 'qty' => 1]], $cookie, true)->assertStatus(400);

        // varian: wajib pilih varian
        $base = ['name' => 'Kecap', 'unit' => 'x', 'price' => 1, 'stock' => 0, 'category' => 'Kebutuhan pokok'];
        $k = $this->api('POST', '/api/admin/products', $base + ['variants' => [['label' => 'Botol', 'price' => 9000, 'stock' => 2]]], $cookie, true)->json('product');
        $this->api('POST', '/api/admin/barcodes', ['barcode' => '8990000000046', 'productId' => $k['id'], 'as' => 'base'], $cookie, true)->assertStatus(400);
        $this->api('POST', '/api/admin/barcodes', ['barcode' => '8990000000046', 'productId' => $k['id'], 'as' => 'pack', 'pack' => ['label' => 'Dus', 'qty' => 12]], $cookie, true)->assertStatus(400);
        $this->api('POST', '/api/admin/barcodes', ['barcode' => '8990000000046', 'productId' => $k['id'], 'as' => 'base', 'variantId' => $k['variants'][0]['id']], $cookie, true)
            ->assertStatus(200)->assertJsonPath('product.variants.0.barcode', '8990000000046');
    }
}
