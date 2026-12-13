<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Satuan kemasan (renceng, dus) untuk barang tanpa varian.
 * Stok barang selalu dihitung dalam satuan dasar; kemasan hanya menyimpan isinya.
 * Contoh: Mi instan satuan "bungkus", Renceng isi 5, Dus isi 40.
 */
final class Packs
{
    public const MAX = 4;

    public const MAX_QTY = 10_000;

    /** @return list<object> */
    public static function of(string $productId): array
    {
        return DB::table('product_packs')->where('product_id', $productId)->orderBy('position')->orderBy('id')->get()->all();
    }

    /** @return array<string, list<object>> */
    public static function byProduct(): array
    {
        $out = [];
        foreach (DB::table('product_packs')->orderBy('position')->orderBy('id')->get() as $k) {
            $out[$k->product_id][] = $k;
        }

        return $out;
    }

    public static function json(object $k): array
    {
        return [
            'id' => (int) $k->id,
            'label' => $k->label,
            'qty' => (int) $k->qty,
            'price' => $k->price === null ? null : (int) $k->price,
            'barcode' => $k->barcode ?? '',
        ];
    }
}
