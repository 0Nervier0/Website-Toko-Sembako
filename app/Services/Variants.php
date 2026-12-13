<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Varian barang (contoh: 1 liter, ½ liter). Barang yang punya varian memakai harga/stok per varian;
 * kolom harga, stok, dan satuan pada tabel products dijadikan ringkasan otomatis (harga termurah, total stok).
 */
final class Variants
{
    public const MAX = 8;

    /** Harga yang dibayar: harga diskon bila ada dan lebih rendah, jika tidak harga normal */
    public static function effective(object|array $v): int
    {
        $v = (object) $v;
        $price = (int) $v->price;
        $dp = $v->discount_price;

        return $dp !== null && (int) $dp < $price ? (int) $dp : $price;
    }

    /** @return list<object> */
    public static function of(string $productId): array
    {
        return DB::table('product_variants')->where('product_id', $productId)->orderBy('position')->orderBy('id')->get()->all();
    }

    public static function syncProduct(string $productId, string $nowIso): void
    {
        $vs = self::of($productId);
        if (! $vs) {
            return;
        }
        $best = $vs[0];
        foreach ($vs as $v) {
            if (self::effective($v) < self::effective($best)) {
                $best = $v;
            }
        }
        $stock = array_sum(array_map(fn ($v) => (int) $v->stock, $vs));
        DB::table('products')->where('id', $productId)->update([
            'price' => (int) $best->price,
            'discount_price' => $best->discount_price === null ? null : (int) $best->discount_price,
            'unit' => $best->label,
            'stock' => $stock,
            'updated_at' => $nowIso,
        ]);
    }
}
