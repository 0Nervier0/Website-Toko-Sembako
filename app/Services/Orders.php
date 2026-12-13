<?php

namespace App\Services;

use App\Exceptions\HttpError;
use App\Support\Js;
use App\Support\Time;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/** Aturan pesanan: harga dihitung server, stok atomik, jam WIB. */
final class Orders
{
    public const PAYMENTS = ['Tunai saat diterima', 'Transfer', 'QRIS'];

    /** Cara bayar untuk penjualan langsung di toko (kasir). */
    public const STORE_PAYMENTS = ['Tunai', 'Transfer', 'QRIS'];

    public const STORE_LABEL = 'Beli langsung di toko';

    public const MAX_ITEMS = 40;

    public const MAX_QTY = 99;

    private static function isVegetable(string $category): bool
    {
        return str_contains(mb_strtolower($category, 'UTF-8'), 'sayur');
    }

    public static function normalizePhone(mixed $value): string
    {
        $digits = preg_replace('/\D/', '', Js::str($value));
        if (str_starts_with($digits, '0')) {
            $digits = '62'.substr($digits, 1);
        }

        return $digits;
    }

    private static function str(mixed $v, int $min, int $max, string $label): string
    {
        $s = Js::trim($v);
        $n = Js::len($s);
        if ($n < $min || $n > $max) {
            throw new HttpError(400, "$label tidak valid ({$min}–{$max} karakter).");
        }

        return $s;
    }

    /** "24 bungkus" untuk satuan "per bungkus", "12 × 1 liter" untuk satuan "1 liter" */
    public static function countOf(int $n, string $unit): string
    {
        $u = trim(preg_replace('/^per\s+/iu', '', $unit));

        return $u === '' ? (string) $n : (preg_match('/^[\d½¼¾]/u', $u) ? "$n × $u" : "$n $u");
    }

    public static function formatPrice(int|float $n): string
    {
        return 'Rp '.number_format(round($n), 0, ',', '.');
    }

    private static function validateInput(mixed $body): array
    {
        if (! is_array($body)) {
            throw new HttpError(400, 'Data pesanan tidak valid.');
        }
        $c = is_array($body['customer'] ?? null) ? $body['customer'] : [];
        $name = self::str($c['name'] ?? null, 2, 80, 'Nama penerima');
        $address = self::str($c['address'] ?? null, 5, 300, 'Alamat');
        $phone = is_string($c['phone'] ?? null) ? Js::trim($c['phone']) : '';
        $phoneNorm = self::normalizePhone($phone);
        if (! preg_match('/^62\d{8,13}$/', $phoneNorm)) {
            throw new HttpError(400, 'Nomor WhatsApp tidak valid. Contoh: 0812 3456 7890.');
        }
        $note = ($body['note'] ?? null) === null || $body['note'] === '' ? '' : self::str($body['note'], 0, 300, 'Catatan');
        if (! in_array($body['payment'] ?? null, self::PAYMENTS, true)) {
            throw new HttpError(400, 'Metode pembayaran tidak dikenal.');
        }
        $d = is_array($body['delivery'] ?? null) ? $body['delivery'] : [];
        $type = $d['type'] ?? null;
        if ($type !== 'instant' && $type !== 'scheduled') {
            throw new HttpError(400, 'Jenis pengantaran tidak valid.');
        }
        $date = null;
        $time = null;
        if ($type === 'scheduled') {
            if (! Time::isValidDate($d['date'] ?? null)) {
                throw new HttpError(400, 'Tanggal pengantaran tidak valid.');
            }
            if (! is_string($d['time'] ?? null) || ! preg_match('/^(0[7-9]|1\d|2[01]):00\z/', $d['time'])) {
                throw new HttpError(400, 'Jam pengantaran harus antara 07.00 dan 21.00.');
            }
            $date = $d['date'];
            $time = $d['time'];
        }
        $items = self::parseItems($body['items'] ?? null);

        return compact('name', 'address', 'phone', 'phoneNorm', 'note', 'items') + [
            'payment' => $body['payment'],
            'delivery' => ['type' => $type, 'date' => $date, 'time' => $time],
        ];
    }

    /** @return list<array{id: string, variantId: ?int, packId: ?int, qty: int}> */
    private static function parseItems(mixed $rawItems): array
    {
        if (! is_array($rawItems) || ! array_is_list($rawItems) || count($rawItems) < 1 || count($rawItems) > self::MAX_ITEMS) {
            throw new HttpError(400, 'Keranjang kosong atau terlalu banyak barang.');
        }
        $seen = [];
        $items = [];
        foreach ($rawItems as $it) {
            $it = is_array($it) ? $it : [];
            $id = is_string($it['id'] ?? null) ? $it['id'] : '';
            $qty = Js::num($it['qty'] ?? NAN);
            $rawVariant = $it['variantId'] ?? null;
            $variantId = $rawVariant === null || $rawVariant === '' ? null : Js::num($rawVariant);
            $rawPack = $it['packId'] ?? null;
            $packId = $rawPack === null || $rawPack === '' ? null : Js::num($rawPack);
            if ($id === '' || Js::len($id) > 80) {
                throw new HttpError(400, 'Barang tidak valid.');
            }
            if ($variantId !== null && (! Js::isInt($variantId) || $variantId < 1)) {
                throw new HttpError(400, 'Varian tidak valid.');
            }
            if ($packId !== null && (! Js::isInt($packId) || $packId < 1 || $variantId !== null)) {
                throw new HttpError(400, 'Satuan kemasan tidak valid.');
            }
            $key = $id.'#'.($variantId ?? '').'@'.($packId ?? '');
            if (isset($seen[$key])) {
                throw new HttpError(400, 'Barang ganda di keranjang.');
            }
            $seen[$key] = true;
            if (! Js::isInt($qty) || $qty < 1 || $qty > self::MAX_QTY) {
                throw new HttpError(400, 'Jumlah barang harus 1–'.self::MAX_QTY.'.');
            }
            $items[] = ['id' => $id, 'variantId' => $variantId === null ? null : (int) $variantId, 'packId' => $packId === null ? null : (int) $packId, 'qty' => (int) $qty];
        }

        return $items;
    }

    private static function newOrderId(string $prefix = 'WK'): string
    {
        for ($i = 0; $i < 20; $i++) {
            $id = $prefix.'-'.str_pad((string) random_int(0, 99_999_999), 8, '0', STR_PAD_LEFT);
            if (! DB::table('orders')->where('id', $id)->exists()) {
                return $id;
            }
        }
        throw new HttpError(500, 'Gagal membuat ID pesanan. Coba lagi.');
    }

    /** @param list<object> $rows */
    private static function ordersToJson(array $rows): array
    {
        if (! $rows) {
            return [];
        }
        $items = [];
        $ids = array_map(fn ($r) => $r->id, $rows);
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach (DB::table('order_items')->whereIn('order_id', $chunk)->orderBy('id')->get() as $i) {
                $items[$i->order_id][] = $i;
            }
        }

        return array_map(fn ($row) => [
            'id' => $row->id,
            'createdAt' => $row->created_at,
            'confirmedAt' => $row->confirmed_at,
            'status' => $row->status,
            'customer' => ['name' => $row->customer_name, 'phone' => $row->customer_phone, 'address' => $row->customer_address],
            'items' => array_map(fn ($i) => [
                'id' => $i->product_id,
                'variantId' => $i->variant_id === null ? null : (int) $i->variant_id,
                'packId' => ($i->pack_id ?? null) === null ? null : (int) $i->pack_id,
                'packQty' => ($i->pack_qty ?? null) === null ? null : (int) $i->pack_qty,
                'name' => $i->name,
                'unit' => $i->unit,
                'price' => (int) $i->price,
                'listPrice' => $i->list_price === null ? (int) $i->price : (int) $i->list_price,
                'qty' => (int) $i->qty,
                'stockReserved' => (int) $i->stock_reserved,
            ], $items[$row->id] ?? []),
            'subtotal' => (int) $row->subtotal,
            'shipping' => (int) $row->shipping,
            'total' => (int) $row->total,
            'delivery' => $row->delivery_label,
            'payment' => $row->payment,
            'note' => $row->note ?? '',
            'channel' => ($row->channel ?? 'online') === 'store' ? 'store' : 'online',
            'cashReceived' => $row->cash_received === null ? null : (int) $row->cash_received,
            'change' => $row->change_due === null ? null : (int) $row->change_due,
        ], $rows);
    }

    private static function find(string $id): array
    {
        return self::ordersToJson([DB::table('orders')->where('id', $id)->first()])[0];
    }

    private static function whatsappMessage(array $shop, array $order): string
    {
        $lines = implode("\n", array_map(function ($i) {
            $line = "• {$i['name']} ({$i['unit']}) x{$i['qty']} — ".self::formatPrice($i['price'] * $i['qty']);
            if ($i['listPrice'] > $i['price']) {
                $line .= ' (harga diskon, normal '.self::formatPrice($i['listPrice'] * $i['qty']).')';
            }

            return $line;
        }, $order['items']));

        return "Halo {$shop['name']}, saya ingin memesan:\n\n{$lines}\n\n"
            .'Subtotal barang: '.self::formatPrice($order['subtotal'])."\n"
            .'Ongkir satu kecamatan: '.self::formatPrice($order['shipping'])."\n"
            .'Total: '.self::formatPrice($order['total'])."\n"
            ."{$order['delivery']}\n"
            ."Nama: {$order['customer']['name']}\n"
            ."Telepon: {$order['customer']['phone']}\n"
            ."Alamat: {$order['customer']['address']}\n"
            ."Pembayaran: {$order['payment']}\n"
            .'Catatan: '.($order['note'] !== '' ? $order['note'] : '-')."\n"
            ."ID pesanan: {$order['id']}\n\nMohon konfirmasi pesanan.";
    }

    /**
     * Mengunci penulisan sejak awal transaksi, supaya dua pesanan bersamaan diproses bergiliran.
     * SQLite: pernyataan tulis pertama mengambil kunci tulis (setara BEGIN IMMEDIATE).
     * MySQL: baris barang dikunci dengan SELECT ... FOR UPDATE (urut id agar tidak deadlock).
     *
     * @param  list<string>  $productIds
     */
    public static function lockForWrite(array $productIds): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::update("UPDATE settings SET value = value WHERE key = 'shop_name'");

            return;
        }
        $ids = array_values(array_unique($productIds));
        sort($ids);
        if ($ids) {
            DB::table('products')->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->pluck('id');
        }
    }

    /**
     * Ambil harga dan stok terbaru untuk tiap baris keranjang. Dipanggil di dalam transaksi yang sudah terkunci.
     *
     * @param  list<array{id: string, variantId: ?int, qty: int}>  $items
     */
    private static function resolveLines(array $items, bool $strict): array
    {
        $lines = [];
        $used = []; // stok yang sudah dipakai baris sebelumnya (satuan dan kemasan berbagi stok yang sama)
        foreach ($items as ['id' => $pid, 'variantId' => $variantId, 'packId' => $packId, 'qty' => $qty]) {
            $base = DB::table('products')->where('id', $pid)->first(['id', 'name', 'unit', 'price', 'discount_price', 'category', 'stock']);
            if (! $base) {
                throw new HttpError(400, 'Ada barang yang sudah tidak tersedia. Muat ulang halaman.');
            }
            $hasVariants = DB::table('product_variants')->where('product_id', $pid)->exists();
            $p = (array) $base;
            $v = null;
            $pack = null;
            if ($hasVariants) {
                if ($variantId === null) {
                    throw new HttpError(400, "Pilih varian untuk {$base->name}.");
                }
                $v = DB::table('product_variants')->where('id', $variantId)->where('product_id', $pid)->first();
                if (! $v) {
                    throw new HttpError(400, "Varian {$base->name} sudah tidak tersedia. Muat ulang halaman.");
                }
                // harga, stok, dan satuan memakai data varian
                $p = array_merge($p, ['unit' => $v->label, 'price' => $v->price, 'discount_price' => $v->discount_price, 'stock' => $v->stock]);
            } elseif ($variantId !== null) {
                throw new HttpError(400, 'Varian tidak valid. Muat ulang halaman.');
            }
            if ($packId !== null) {
                $pack = $hasVariants ? null : DB::table('product_packs')->where('id', $packId)->where('product_id', $pid)->first();
                if (! $pack) {
                    throw new HttpError(400, "Satuan kemasan {$base->name} sudah tidak tersedia. Muat ulang halaman.");
                }
                if ($pack->price === null) {
                    throw new HttpError(400, "{$base->name} ({$pack->label}) belum punya harga jual. Isi harganya di tab Barang, atau jual per {$base->unit}.");
                }
                // kemasan: harga kemasan, stok tetap dihitung dari satuan dasar
                $p = array_merge($p, ['unit' => $pack->label, 'price' => $pack->price, 'discount_price' => null]);
            }
            $p['price'] = (int) $p['price'];
            $p['stock'] = (int) $p['stock'];
            $p['discount_price'] = $p['discount_price'] === null ? null : (int) $p['discount_price'];
            $per = $pack ? (int) $pack->qty : 1;
            $stockKey = $v ? 'v'.$v->id : 'p'.$pid;
            $avail = $p['stock'] - ($used[$stockKey] ?? 0);
            $shown = $v ? "{$base->name} ({$v->label})" : ($pack ? "{$base->name} ({$pack->label})" : $base->name);
            // Di kasir toko tidak ada pre-order: barang harus benar-benar ada di stok. Kemasan juga tidak bisa pre-order.
            $preorder = ! $strict && ! $pack && self::isVegetable($p['category']) && $p['stock'] <= 0;
            $need = $qty * $per;
            if (! $preorder) {
                if ($avail <= 0) {
                    throw new HttpError(409, $strict ? "Stok $shown di sistem 0. Perbarui stok di tab Barang dulu bila barangnya ada." : "$shown sedang habis.");
                }
                if ($need > $avail) {
                    $left = $pack
                        ? 'tinggal '.intdiv($avail, $per)." {$pack->label} (".self::countOf($avail, $base->unit).')'
                        : "tinggal $avail";
                    throw new HttpError(409, $strict ? "Stok $shown di sistem $left. Kurangi jumlahnya atau perbarui stok dulu." : "Stok $shown $left. Kurangi jumlahnya.");
                }
            }
            $reserved = $preorder ? 0 : $need;
            $used[$stockKey] = ($used[$stockKey] ?? 0) + $reserved;
            $lines[] = ['p' => $p, 'v' => $v, 'pack' => $pack, 'shown' => $shown, 'qty' => $qty, 'preorder' => $preorder, 'reserved' => $reserved];
        }

        return $lines;
    }

    /** Kurangi stok secara bersyarat dan simpan baris pesanan. */
    private static function writeLines(string $id, array $lines, string $nowIso): void
    {
        foreach ($lines as $l) {
            DB::table('order_items')->insert([
                'order_id' => $id, 'product_id' => $l['p']['id'], 'variant_id' => $l['v'] ? (int) $l['v']->id : null,
                'name' => $l['p']['name'], 'unit' => $l['p']['unit'], 'price' => Variants::effective($l['p']),
                'list_price' => $l['p']['price'], 'qty' => $l['qty'], 'stock_reserved' => $l['reserved'],
                'pack_id' => $l['pack'] ? (int) $l['pack']->id : null, 'pack_qty' => $l['pack'] ? (int) $l['pack']->qty : null,
            ]);
            if ($l['reserved'] > 0) {
                // Pengurangan bersyarat: gagal bila stok sudah berubah (tidak pernah minus)
                $changed = $l['v']
                    ? DB::update('UPDATE product_variants SET stock = stock - ? WHERE id = ? AND stock >= ?', [$l['reserved'], $l['v']->id, $l['reserved']])
                    : DB::update('UPDATE products SET stock = stock - ?, updated_at = ? WHERE id = ? AND stock >= ?', [$l['reserved'], $nowIso, $l['p']['id'], $l['reserved']]);
                if ($changed !== 1) {
                    throw new HttpError(409, "Stok {$l['shown']} baru saja berubah. Coba lagi.");
                }
                if ($l['v']) {
                    Variants::syncProduct($l['p']['id'], $nowIso);
                }
            }
        }
    }

    public static function createOrder(mixed $body, CarbonInterface $nowDate): array
    {
        $input = self::validateInput($body);
        $now = Time::jakartaParts($nowDate);
        $nowIso = Time::iso($nowDate);

        $id = DB::transaction(function () use ($input, $now, $nowDate, $nowIso) {
            self::lockForWrite(array_column($input['items'], 'id'));
            $shop = Settings::get();
            $lines = self::resolveLines($input['items'], false);
            $hasPreorder = (bool) array_filter($lines, fn ($l) => $l['preorder']);

            if ($input['delivery']['type'] === 'instant') {
                if ($hasPreorder) {
                    throw new HttpError(400, 'Sayur pre-order hanya tersedia untuk pengiriman terjadwal.');
                }
                if ($now['hour'] < Time::OPEN_HOUR || $now['hour'] >= Time::CLOSE_HOUR) {
                    throw new HttpError(400, 'Kirim instan hanya tersedia pukul 07.00–21.00. Pilih pengiriman terjadwal.');
                }
                $label = 'Kirim instan (07.00–21.00)';
            } else {
                $date = $input['delivery']['date'];
                $time = $input['delivery']['time'];
                if ($hasPreorder && $date <= $now['date']) {
                    throw new HttpError(400, 'Sayur pre-order paling cepat dikirim keesokan harinya.');
                }
                $whenMs = Time::jakartaInstant($date, $time)->getTimestampMs();
                $nowMs = $nowDate->getTimestampMs();
                if ($whenMs < $nowMs + 3_600_000) {
                    throw new HttpError(400, 'Pilih waktu pengantaran minimal satu jam dari sekarang.');
                }
                if (($whenMs - $nowMs) / 86_400_000 > 30) {
                    throw new HttpError(400, 'Jadwal pengantaran maksimal 30 hari ke depan.');
                }
                $label = "Jadwal $date pukul $time";
            }

            $subtotal = array_sum(array_map(fn ($l) => Variants::effective($l['p']) * $l['qty'], $lines));
            $shipping = $shop['shippingFee'];
            $id = self::newOrderId();
            DB::table('orders')->insert([
                'id' => $id, 'created_at' => $nowIso, 'status' => 'pending',
                'customer_name' => $input['name'], 'customer_phone' => $input['phone'], 'customer_phone_norm' => $input['phoneNorm'],
                'customer_address' => $input['address'], 'delivery_type' => $input['delivery']['type'],
                'delivery_date' => $input['delivery']['date'], 'delivery_time' => $input['delivery']['time'], 'delivery_label' => $label,
                'payment' => $input['payment'], 'note' => $input['note'], 'subtotal' => $subtotal, 'shipping' => $shipping, 'total' => $subtotal + $shipping,
            ]);
            self::writeLines($id, $lines, $nowIso);

            return $id;
        }, 3);

        $order = self::find($id);
        $shop = Settings::get();

        return ['order' => $order, 'whatsapp' => ['number' => $shop['whatsappNumber'], 'text' => self::whatsappMessage($shop, $order)]];
    }

    /**
     * Penjualan langsung di toko (kasir). Langsung lunas, stok berkurang saat itu juga.
     */
    public static function createSale(mixed $body, CarbonInterface $nowDate): array
    {
        if (! is_array($body)) {
            throw new HttpError(400, 'Data penjualan tidak valid.');
        }
        $items = self::parseItems($body['items'] ?? null);
        if (! in_array($body['payment'] ?? null, self::STORE_PAYMENTS, true)) {
            throw new HttpError(400, 'Metode pembayaran tidak dikenal.');
        }
        $payment = $body['payment'];
        $rawName = $body['customerName'] ?? null;
        $name = $rawName === null || Js::trim(Js::str($rawName)) === '' ? 'Pembeli di toko' : self::str($rawName, 2, 80, 'Nama pembeli');
        $note = ($body['note'] ?? null) === null || $body['note'] === '' ? '' : self::str($body['note'], 0, 300, 'Catatan');
        $rawCash = $body['cashReceived'] ?? null;
        $cash = null;
        if ($payment === 'Tunai' && $rawCash !== null && $rawCash !== '') {
            $n = Js::num($rawCash);
            if (! Js::isInt($n) || $n < 0 || $n > 1_000_000_000) {
                throw new HttpError(400, 'Uang diterima tidak valid.');
            }
            $cash = (int) $n;
        }
        $nowIso = Time::iso($nowDate);

        $id = DB::transaction(function () use ($items, $payment, $name, $note, $cash, $nowIso) {
            self::lockForWrite(array_column($items, 'id'));
            $lines = self::resolveLines($items, true);
            $total = array_sum(array_map(fn ($l) => Variants::effective($l['p']) * $l['qty'], $lines));
            $received = null;
            $change = null;
            if ($payment === 'Tunai') {
                $received = $cash ?? $total;
                if ($received < $total) {
                    throw new HttpError(400, 'Uang diterima kurang dari total '.self::formatPrice($total).'.');
                }
                $change = $received - $total;
            }
            $id = self::newOrderId('KS');
            DB::table('orders')->insert([
                'id' => $id, 'created_at' => $nowIso, 'confirmed_at' => $nowIso, 'status' => 'paid', 'channel' => 'store',
                'customer_name' => $name, 'customer_phone' => '', 'customer_phone_norm' => '', 'customer_address' => '',
                'delivery_type' => 'store', 'delivery_date' => null, 'delivery_time' => null, 'delivery_label' => self::STORE_LABEL,
                'payment' => $payment, 'note' => $note, 'subtotal' => $total, 'shipping' => 0, 'total' => $total,
                'cash_received' => $received, 'change_due' => $change,
            ]);
            self::writeLines($id, $lines, $nowIso);

            return $id;
        }, 3);

        return self::find($id);
    }

    public static function publicStatus(mixed $orderId, mixed $phone): array
    {
        $id = strtoupper(Js::trim(Js::str($orderId)));
        $norm = self::normalizePhone($phone);
        $row = $id === '' ? null : DB::table('orders')->where('id', $id)->first();
        // Hanya pesanan online yang bisa dicek pembeli; nomor kosong tidak pernah cocok
        if (! $row || ($row->channel ?? 'online') !== 'online' || $norm === '' || $row->customer_phone_norm === '' || ! hash_equals($row->customer_phone_norm, $norm)) {
            throw new HttpError(404, 'Pesanan tidak ditemukan. Periksa kembali ID pesanan dan nomor HP yang digunakan.');
        }
        $o = self::ordersToJson([$row])[0];

        return [
            'id' => $o['id'], 'status' => $o['status'], 'createdAt' => $o['createdAt'],
            'items' => array_map(fn ($i) => ['name' => $i['name'], 'qty' => $i['qty']], $o['items']),
            'delivery' => $o['delivery'], 'total' => $o['total'],
        ];
    }

    public static function listOrders(int $limit = 500): array
    {
        return self::ordersToJson(DB::table('orders')->orderByDesc('created_at')->orderByDesc('seq')->limit($limit)->get()->all());
    }

    public static function changeStatus(string $id, mixed $status, CarbonInterface $nowDate): array
    {
        if ($status !== 'paid' && $status !== 'cancelled') {
            throw new HttpError(400, 'Status tidak valid.');
        }
        $nowIso = Time::iso($nowDate);
        DB::transaction(function () use ($id, $status, $nowIso) {
            if (DB::getDriverName() === 'sqlite') {
                self::lockForWrite([]);
                $row = DB::table('orders')->where('id', $id)->first();
            } else {
                $row = DB::table('orders')->where('id', $id)->lockForUpdate()->first();
            }
            if (! $row) {
                throw new HttpError(404, 'Pesanan tidak ditemukan.');
            }
            $isStore = ($row->channel ?? 'online') === 'store';
            // Penjualan toko sudah lunas sejak awal; satu-satunya perubahan yang boleh adalah membatalkannya
            $allowed = $isStore ? ($row->status === 'paid' && $status === 'cancelled') : $row->status === 'pending';
            if (! $allowed) {
                throw new HttpError(409, 'Status pesanan ini sudah final dan tidak dapat diubah.');
            }
            if ($status === 'cancelled') {
                $items = DB::table('order_items')->where('order_id', $id)->get(['product_id', 'variant_id', 'stock_reserved']);
                if (DB::getDriverName() !== 'sqlite') {
                    self::lockForWrite($items->pluck('product_id')->filter()->all());
                }
                foreach ($items as $it) {
                    if (! $it->product_id || (int) $it->stock_reserved <= 0) {
                        continue;
                    }
                    if ($it->variant_id) {
                        DB::update('UPDATE product_variants SET stock = stock + ? WHERE id = ? AND product_id = ?', [$it->stock_reserved, $it->variant_id, $it->product_id]);
                        Variants::syncProduct($it->product_id, $nowIso);
                    } else {
                        DB::update('UPDATE products SET stock = stock + ?, updated_at = ? WHERE id = ?', [$it->stock_reserved, $nowIso, $it->product_id]);
                    }
                }
                DB::table('orders')->where('id', $id)->update(['status' => 'cancelled', 'stock_returned' => true]);
            } else {
                DB::table('orders')->where('id', $id)->update(['status' => 'paid', 'confirmed_at' => $nowIso]);
            }
        }, 3);

        return self::find($id);
    }
}
