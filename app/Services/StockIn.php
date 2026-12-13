<?php

namespace App\Services;

use App\Exceptions\HttpError;
use App\Support\Js;
use App\Support\Time;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Stok masuk: menambah stok dari barang yang datang (misalnya scan barcode dus).
 * Stok selalu disimpan dalam satuan terkecil; 1 dus isi 40 menambah stok 40.
 * Tiap penyimpanan dicatat di stock_entries sebagai riwayat.
 */
final class StockIn
{
    public const MAX_LINES = 40;

    public const MAX_QTY = 999;

    /** Batas stok satu barang/varian (dalam satuan terkecil) */
    public const MAX_STOCK = 1_000_000;

    /** @return list<array{id: string, variantId: ?int, packId: ?int, qty: int}> */
    private static function parseItems(mixed $raw): array
    {
        if (! is_array($raw) || ! array_is_list($raw) || count($raw) === 0) {
            throw new HttpError(400, 'Daftar barang masuk masih kosong.');
        }
        if (count($raw) > self::MAX_LINES) {
            throw new HttpError(400, 'Maksimal '.self::MAX_LINES.' baris sekali simpan.');
        }
        $items = [];
        $seen = [];
        foreach ($raw as $it) {
            if (! is_array($it)) {
                throw new HttpError(400, 'Data barang masuk tidak valid.');
            }
            $id = Js::str($it['id'] ?? '');
            if ($id === '' || Js::len($id) > 40) {
                throw new HttpError(400, 'Data barang masuk tidak valid.');
            }
            $ids = [];
            foreach (['variantId', 'packId'] as $k) {
                $raw2 = $it[$k] ?? null;
                if ($raw2 === null || $raw2 === '') {
                    $ids[$k] = null;

                    continue;
                }
                $n = Js::num($raw2);
                if (! Js::isInt($n) || $n < 1) {
                    throw new HttpError(400, 'Data barang masuk tidak valid.');
                }
                $ids[$k] = (int) $n;
            }
            $qty = Js::num($it['qty'] ?? NAN);
            if (! Js::isInt($qty) || $qty < 1 || $qty > self::MAX_QTY) {
                throw new HttpError(400, 'Jumlah barang masuk harus 1 – '.self::MAX_QTY.'.');
            }
            $key = $id.'#'.($ids['variantId'] ?? '').'@'.($ids['packId'] ?? '');
            if (isset($seen[$key])) {
                throw new HttpError(400, 'Ada baris barang yang sama dua kali. Gabungkan jumlahnya.');
            }
            $seen[$key] = true;
            $items[] = ['id' => $id, 'variantId' => $ids['variantId'], 'packId' => $ids['packId'], 'qty' => (int) $qty];
        }

        return $items;
    }

    /** @return array{entries: list<array>} */
    public static function save(mixed $body, CarbonInterface $nowDate): array
    {
        if (! is_array($body)) {
            throw new HttpError(400, 'Data barang masuk tidak valid.');
        }
        $items = self::parseItems($body['items'] ?? null);
        $rawNote = $body['note'] ?? null;
        $note = $rawNote === null ? '' : Js::trim(Js::str($rawNote));
        if (Js::len($note) > 200) {
            throw new HttpError(400, 'Catatan maksimal 200 karakter.');
        }
        $nowIso = Time::iso($nowDate);

        $ids = DB::transaction(function () use ($items, $note, $nowIso) {
            Orders::lockForWrite(array_column($items, 'id'));
            $ids = [];
            foreach ($items as ['id' => $pid, 'variantId' => $variantId, 'packId' => $packId, 'qty' => $qty]) {
                $p = DB::table('products')->where('id', $pid)->first(['id', 'name', 'unit', 'stock']);
                if (! $p) {
                    throw new HttpError(400, 'Ada barang yang sudah dihapus. Muat ulang halaman.');
                }
                $hasVariants = DB::table('product_variants')->where('product_id', $pid)->exists();
                $v = null;
                $pack = null;
                if ($hasVariants) {
                    if ($variantId === null) {
                        throw new HttpError(400, "Pilih varian untuk {$p->name}.");
                    }
                    $v = DB::table('product_variants')->where('id', $variantId)->where('product_id', $pid)->first();
                    if (! $v) {
                        throw new HttpError(400, "Varian {$p->name} sudah tidak ada. Muat ulang halaman.");
                    }
                } elseif ($variantId !== null) {
                    throw new HttpError(400, 'Varian tidak valid. Muat ulang halaman.');
                }
                if ($packId !== null) {
                    $pack = $hasVariants ? null : DB::table('product_packs')->where('id', $packId)->where('product_id', $pid)->first();
                    if (! $pack) {
                        throw new HttpError(400, "Satuan kemasan {$p->name} sudah tidak ada. Muat ulang halaman.");
                    }
                }
                $per = $pack ? (int) $pack->qty : 1;
                $units = $qty * $per;
                $baseUnit = $v ? $v->label : $p->unit;
                $shown = $v ? "{$p->name} ({$v->label})" : $p->name;
                $current = $v ? (int) $v->stock : (int) $p->stock;
                if ($current + $units > self::MAX_STOCK) {
                    throw new HttpError(400, "Stok $shown jadi lebih dari ".number_format(self::MAX_STOCK, 0, ',', '.').'. Periksa lagi jumlahnya.');
                }
                if ($v) {
                    DB::update('UPDATE product_variants SET stock = stock + ? WHERE id = ?', [$units, $v->id]);
                    Variants::syncProduct($pid, $nowIso);
                } else {
                    DB::update('UPDATE products SET stock = stock + ?, updated_at = ? WHERE id = ?', [$units, $nowIso, $pid]);
                }
                $after = $v
                    ? (int) DB::table('product_variants')->where('id', $v->id)->value('stock')
                    : (int) DB::table('products')->where('id', $pid)->value('stock');
                $ids[] = DB::table('stock_entries')->insertGetId([
                    'created_at' => $nowIso, 'product_id' => $pid, 'variant_id' => $v ? (int) $v->id : null,
                    'name' => $shown, 'unit' => $pack ? $pack->label : $baseUnit, 'pack_qty' => $per, 'qty' => $qty,
                    'units' => $units, 'base_unit' => $baseUnit, 'stock_after' => $after, 'note' => $note,
                ]);
            }

            return $ids;
        }, 3);

        return ['saved' => count($ids), 'entries' => self::recent()];
    }

    /** @return list<array> */
    public static function recent(int $limit = 50): array
    {
        return DB::table('stock_entries')->orderByDesc('id')->limit($limit)->get()->map(fn ($r) => [
            'id' => (int) $r->id,
            'createdAt' => $r->created_at,
            'productId' => $r->product_id,
            'variantId' => $r->variant_id === null ? null : (int) $r->variant_id,
            'name' => $r->name,
            'unit' => $r->unit,
            'packQty' => (int) $r->pack_qty,
            'qty' => (int) $r->qty,
            'units' => (int) $r->units,
            'baseUnit' => $r->base_unit,
            'stockAfter' => (int) $r->stock_after,
            'note' => $r->note,
        ])->all();
    }
}
