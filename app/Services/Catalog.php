<?php

namespace App\Services;

use App\Exceptions\HttpError;
use App\Support\Js;
use App\Support\Time;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/** Barang, kategori, foto, dan pengaturan toko. */
final class Catalog
{
    public const MAX_PROFILE_PHOTOS = 4;

    // ---------- Bentuk JSON (sama persis dengan versi Node.js) ----------
    public static function variantJson(object $v): array
    {
        return [
            'id' => (int) $v->id,
            'label' => $v->label,
            'price' => (int) $v->price,
            'discountPrice' => $v->discount_price === null ? null : (int) $v->discount_price,
            'stock' => (int) $v->stock,
            'barcode' => $v->barcode ?? '',
        ];
    }

    public static function productJson(object $r, array $variants = []): array
    {
        return [
            'id' => $r->id,
            'name' => $r->name,
            'unit' => $r->unit,
            'price' => (int) $r->price,
            'category' => $r->category,
            'emoji' => $r->emoji,
            'stock' => (int) $r->stock,
            'color' => $r->color,
            'tag' => $r->tag,
            'image' => $r->image,
            'description' => $r->description ?? '',
            'discountPrice' => $r->discount_price === null ? null : (int) $r->discount_price,
            'variants' => array_map([self::class, 'variantJson'], $variants),
            'barcode' => $r->barcode ?? '',
        ];
    }

    public static function getProduct(string $id): array
    {
        return self::productJson(DB::table('products')->where('id', $id)->first(), Variants::of($id));
    }

    /** @return list<string> */
    public static function listCategories(): array
    {
        return DB::table('categories')->orderBy('position')->orderBy('name')->pluck('name')->all();
    }

    public static function listProducts(): array
    {
        $byProduct = [];
        foreach (DB::table('product_variants')->orderBy('position')->orderBy('id')->get() as $v) {
            $byProduct[$v->product_id][] = $v;
        }

        return DB::table('products')->orderBy('position')->orderBy('created_at')->orderBy('id')->get()
            ->map(fn ($r) => self::productJson($r, $byProduct[$r->id] ?? []))->all();
    }

    public static function shopPayload(): array
    {
        return ['shop' => Settings::get(), 'categories' => self::listCategories(), 'products' => self::listProducts()];
    }

    private static function text(mixed $v, int $min, int $max, string $label): string
    {
        $s = Js::trim($v);
        $n = Js::len($s);
        if ($n < $min || $n > $max) {
            throw new HttpError(400, "$label wajib diisi ({$min}–{$max} karakter).");
        }

        return $s;
    }

    private static function optionalText(mixed $v, int $max, string $label): string
    {
        $s = Js::trim($v);
        if (Js::len($s) > $max) {
            throw new HttpError(400, "$label maksimal $max karakter.");
        }

        return $s;
    }

    private static function has(array $a, string $k): bool
    {
        return array_key_exists($k, $a);
    }

    private static function present(array $a, string $k): bool
    {
        return array_key_exists($k, $a) && $a[$k] !== null && $a[$k] !== '';
    }

    // ---------- Barcode ----------
    /** Barcode opsional: kosong = tanpa barcode. Disimpan dalam huruf besar supaya pencarian tidak peka huruf. */
    private static function parseBarcode(mixed $v, string $label = 'Barcode'): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        $s = strtoupper(Js::trim(is_scalar($v) ? (string) $v : ''));
        if ($s === '') {
            return null;
        }
        if (! preg_match('/^[A-Z0-9.\-]{3,32}$/', $s)) {
            throw new HttpError(400, "$label hanya boleh huruf, angka, titik, atau tanda minus (3–32 karakter).");
        }

        return $s;
    }

    /**
     * Satu barcode hanya boleh dipakai satu barang atau satu varian di seluruh toko.
     *
     * @param  array<string, string>  $codes  barcode => nama yang ditampilkan di pesan error
     */
    private static function assertBarcodesFree(array $codes, ?string $productId): void
    {
        if (! $codes) {
            return;
        }
        $keys = array_map('strval', array_keys($codes));
        $p = DB::table('products')->whereIn('barcode', $keys)->when($productId, fn ($q) => $q->where('id', '!=', $productId))->first(['barcode', 'name']);
        if ($p) {
            throw new HttpError(409, "Barcode {$p->barcode} sudah dipakai untuk {$p->name}.");
        }
        $v = DB::table('product_variants')->join('products', 'products.id', '=', 'product_variants.product_id')
            ->whereIn('product_variants.barcode', $keys)->when($productId, fn ($q) => $q->where('product_variants.product_id', '!=', $productId))
            ->first(['product_variants.barcode', 'product_variants.label', 'products.name']);
        if ($v) {
            throw new HttpError(409, "Barcode {$v->barcode} sudah dipakai untuk {$v->name} ({$v->label}).");
        }
    }

    /** Kumpulkan barcode dari barang dan variannya, sekaligus tolak barcode ganda di dalam satu barang. */
    private static function collectBarcodes(?string $productBarcode, ?array $variants, string $name): array
    {
        $codes = [];
        $add = function (?string $code, string $shown) use (&$codes) {
            if ($code === null) {
                return;
            }
            if (isset($codes[$code])) {
                throw new HttpError(400, "Barcode $code dipakai dua kali.");
            }
            $codes[$code] = $shown;
        };
        $add($productBarcode, $name);
        foreach ($variants ?? [] as $v) {
            $add($v['barcode'], "$name ({$v['label']})");
        }

        return $codes;
    }

    /** Pengaman terakhir bila dua admin menyimpan barcode yang sama bersamaan. */
    private static function guardUnique(callable $fn): void
    {
        try {
            $fn();
        } catch (UniqueConstraintViolationException) {
            throw new HttpError(409, 'Barcode sudah dipakai barang lain. Muat ulang lalu coba lagi.');
        }
    }

    // ---------- Barang ----------
    /** Varian opsional: null = jangan ubah, [] = hapus semua varian, daftar = ganti sesuai daftar */
    private static function parseVariants(array $body): ?array
    {
        if (! self::has($body, 'variants')) {
            return null;
        }
        $raw = $body['variants'];
        if (! is_array($raw) || ! array_is_list($raw)) {
            throw new HttpError(400, 'Daftar varian tidak valid.');
        }
        if (count($raw) > Variants::MAX) {
            throw new HttpError(400, 'Maksimal '.Variants::MAX.' varian per barang.');
        }
        $seen = [];
        $out = [];
        foreach ($raw as $i => $v) {
            if (! is_array($v) || array_is_list($v) && $v !== []) {
                throw new HttpError(400, 'Varian tidak valid.');
            }
            $label = self::text($v['label'] ?? null, 1, 40, 'Nama varian ke-'.($i + 1));
            $key = mb_strtolower($label, 'UTF-8');
            if (isset($seen[$key])) {
                throw new HttpError(400, "Nama varian \"$label\" dipakai dua kali.");
            }
            $seen[$key] = true;
            $price = Js::num($v['price'] ?? NAN);
            $stock = Js::num($v['stock'] ?? NAN);
            if (! Js::isInt($price) || $price < 0 || $price > 100_000_000) {
                throw new HttpError(400, "Harga varian \"$label\" harus bilangan bulat rupiah.");
            }
            if (! Js::isInt($stock) || $stock < 0 || $stock > 100_000) {
                throw new HttpError(400, "Stok varian \"$label\" harus bilangan bulat 0 atau lebih.");
            }
            $discount = null;
            if (self::present($v, 'discountPrice')) {
                $d = Js::num($v['discountPrice']);
                if (! Js::isInt($d) || $d < 0) {
                    throw new HttpError(400, "Harga diskon varian \"$label\" harus bilangan bulat rupiah.");
                }
                if ($d >= $price) {
                    throw new HttpError(400, "Harga diskon varian \"$label\" harus lebih rendah dari harga normalnya.");
                }
                $discount = (int) $d;
            }
            $idNum = Js::num($v['id'] ?? null);
            $id = Js::isInt($idNum) && $idNum > 0 ? (int) $idNum : null;
            $barcode = self::parseBarcode($v['barcode'] ?? null, "Barcode varian \"$label\"");
            $out[] = ['id' => $id, 'label' => $label, 'price' => (int) $price, 'discountPrice' => $discount, 'stock' => (int) $stock, 'barcode' => $barcode];
        }

        return $out;
    }

    private static function writeVariants(string $productId, array $variants): void
    {
        $existing = array_map(fn ($v) => (int) $v->id, Variants::of($productId));
        // Lepas dulu barcode lama barang ini, supaya barcode boleh dipindah antar varian tanpa bentrok
        DB::table('product_variants')->where('product_id', $productId)->update(['barcode' => null]);
        $keep = [];
        foreach ($variants as $i => $v) {
            if ($v['id'] && in_array($v['id'], $existing, true) && ! in_array($v['id'], $keep, true)) {
                DB::table('product_variants')->where('id', $v['id'])->where('product_id', $productId)->update([
                    'label' => $v['label'], 'price' => $v['price'], 'discount_price' => $v['discountPrice'], 'stock' => $v['stock'], 'position' => $i, 'barcode' => $v['barcode'],
                ]);
                $keep[] = $v['id'];
            } else {
                $keep[] = (int) DB::table('product_variants')->insertGetId([
                    'product_id' => $productId, 'label' => $v['label'], 'price' => $v['price'],
                    'discount_price' => $v['discountPrice'], 'stock' => $v['stock'], 'position' => $i, 'barcode' => $v['barcode'],
                ]);
            }
        }
        foreach ($existing as $id) {
            if (! in_array($id, $keep, true)) {
                DB::table('product_variants')->where('id', $id)->delete();
            }
        }
    }

    private static function parseProduct(mixed $body, array $categories): array
    {
        if (! is_array($body)) {
            throw new HttpError(400, 'Data barang tidak valid.');
        }
        $price = Js::num(self::has($body, 'price') ? $body['price'] : NAN);
        $stock = Js::num(self::has($body, 'stock') ? $body['stock'] : NAN);
        if (! Js::isInt($price) || $price < 0 || $price > 100_000_000) {
            throw new HttpError(400, 'Harga harus bilangan bulat rupiah (0 – 100.000.000).');
        }
        if (! Js::isInt($stock) || $stock < 0 || $stock > 100_000) {
            throw new HttpError(400, 'Stok harus bilangan bulat 0 atau lebih.');
        }
        $category = self::text($body['category'] ?? null, 1, 60, 'Kategori');
        if (! in_array($category, $categories, true)) {
            throw new HttpError(400, 'Kategori tidak ditemukan.');
        }
        // Harga diskon (opsional): kosong/null = tanpa diskon; bila diisi harus lebih rendah dari harga normal
        $discount = null;
        if (self::present($body, 'discountPrice')) {
            $d = Js::num($body['discountPrice']);
            if (! Js::isInt($d) || $d < 0) {
                throw new HttpError(400, 'Harga diskon harus bilangan bulat rupiah.');
            }
            if ($d >= $price) {
                throw new HttpError(400, 'Harga diskon harus lebih rendah dari harga normal.');
            }
            $discount = (int) $d;
        }
        $emoji = is_string($body['emoji'] ?? null) ? mb_substr(Js::trim($body['emoji']), 0, 8, 'UTF-8') : '';
        $color = is_string($body['color'] ?? null) && preg_match('/^#[0-9a-f]{6}\z/i', $body['color']) ? $body['color'] : '#e8eddf';

        return [
            'name' => self::text($body['name'] ?? null, 1, 80, 'Nama barang'),
            'unit' => self::text($body['unit'] ?? null, 1, 40, 'Satuan'),
            'price' => (int) $price, 'discount_price' => $discount, 'stock' => (int) $stock,
            'category' => $category, 'emoji' => $emoji, 'color' => $color,
            'tag' => is_string($body['tag'] ?? null) ? mb_substr(Js::trim($body['tag']), 0, 30, 'UTF-8') : '',
            'description' => self::optionalText($body['description'] ?? null, 400, 'Deskripsi barang'),
            'barcode' => self::parseBarcode($body['barcode'] ?? null),
        ];
    }

    /** Bila barang punya varian, kolom harga/stok/satuan diisi dari varian (server yang menghitung) */
    private static function withVariantFields(array $body): array
    {
        $variants = self::parseVariants($body);
        if ($variants) {
            // Barang bervarian: barcode ada di tiap varian, bukan di barangnya
            $body = array_merge($body, ['price' => $variants[0]['price'], 'discountPrice' => null, 'stock' => 0, 'unit' => $variants[0]['label'], 'barcode' => null]);
        }

        return [$variants, $body];
    }

    public static function createProduct(mixed $raw, CarbonInterface $now): array
    {
        if (! is_array($raw)) {
            throw new HttpError(400, 'Data barang tidak valid.');
        }
        [$variants, $body] = self::withVariantFields($raw);
        $f = self::parseProduct($body, self::listCategories());
        self::assertBarcodesFree(self::collectBarcodes($f['barcode'], $variants, $f['name']), null);
        $id = 'item-'.bin2hex(random_bytes(5));
        $image = '';
        if (! empty($body['image'])) {
            $image = Images::save($body['image']);
        }
        $ts = Time::iso($now);
        self::guardUnique(fn () => DB::transaction(function () use ($id, $f, $image, $ts, $variants) {
            $pos = (int) DB::table('products')->max('position');
            $pos = DB::table('products')->exists() ? $pos + 1 : 0;
            DB::table('products')->insert($f + ['id' => $id, 'image' => $image, 'position' => $pos, 'created_at' => $ts, 'updated_at' => $ts]);
            if ($variants) {
                self::writeVariants($id, $variants);
                Variants::syncProduct($id, $ts);
            }
        }));

        return self::getProduct($id);
    }

    public static function updateProduct(string $id, mixed $raw, CarbonInterface $now): array
    {
        $cur = DB::table('products')->where('id', $id)->first();
        if (! $cur) {
            throw new HttpError(404, 'Barang tidak ditemukan.');
        }
        if (! is_array($raw)) {
            throw new HttpError(400, 'Data barang tidak valid.');
        }
        // Tanpa kiriman varian, barang yang sudah bervarian tetap memakai varian lamanya
        if (! self::has($raw, 'variants') && Variants::of($id)) {
            $raw['variants'] = array_map(fn ($v) => [
                'id' => (int) $v->id, 'label' => $v->label, 'price' => (int) $v->price,
                'discountPrice' => $v->discount_price === null ? null : (int) $v->discount_price, 'stock' => (int) $v->stock, 'barcode' => $v->barcode,
            ], Variants::of($id));
        }
        [$variants, $body] = self::withVariantFields($raw);
        $f = self::parseProduct($body, self::listCategories());
        self::assertBarcodesFree(self::collectBarcodes($f['barcode'], $variants, $f['name']), $id);
        // image: data URL = ganti foto, "" / null = hapus foto, tidak dikirim = pertahankan
        $image = $cur->image;
        if (self::has($body, 'image') && ($body['image'] === '' || $body['image'] === null)) {
            $image = '';
        } elseif (is_string($body['image'] ?? null) && str_starts_with($body['image'], 'data:')) {
            $image = Images::save($body['image']);
        }
        $ts = Time::iso($now);
        self::guardUnique(fn () => DB::transaction(function () use ($id, $f, $image, $ts, $variants) {
            DB::table('products')->where('id', $id)->update($f + ['image' => $image, 'updated_at' => $ts]);
            if ($variants !== null) {
                self::writeVariants($id, $variants);
                if ($variants) {
                    Variants::syncProduct($id, $ts);
                }
            }
        }));
        if ($image !== $cur->image) {
            Images::remove($cur->image);
        }

        return self::getProduct($id);
    }

    public static function deleteProduct(string $id): void
    {
        $cur = DB::table('products')->where('id', $id)->first();
        if (! $cur) {
            throw new HttpError(404, 'Barang tidak ditemukan.');
        }
        DB::transaction(function () use ($id) {
            DB::table('product_variants')->where('product_id', $id)->delete();
            DB::table('products')->where('id', $id)->delete();
        });
        Images::remove($cur->image);
    }

    // ---------- Kategori ----------
    private static function categoryExistsCi(string $name): bool
    {
        $lower = mb_strtolower($name, 'UTF-8');
        foreach (self::listCategories() as $c) {
            if (mb_strtolower($c, 'UTF-8') === $lower) {
                return true;
            }
        }

        return false;
    }

    public static function addCategory(mixed $body): array
    {
        $name = self::text(is_array($body) ? ($body['name'] ?? null) : null, 1, 60, 'Nama kategori');
        if (self::categoryExistsCi($name)) {
            throw new HttpError(409, 'Kategori sudah ada.');
        }
        $pos = DB::table('categories')->exists() ? (int) DB::table('categories')->max('position') + 1 : 0;
        DB::table('categories')->insert(['name' => $name, 'position' => $pos]);

        return self::listCategories();
    }

    public static function renameCategory(mixed $body): array
    {
        $body = is_array($body) ? $body : [];
        $from = self::text($body['name'] ?? null, 1, 60, 'Kategori');
        $to = self::text($body['newName'] ?? null, 1, 60, 'Nama baru');
        if (! in_array($from, self::listCategories(), true)) {
            throw new HttpError(404, 'Kategori tidak ditemukan.');
        }
        if ($from !== $to && self::categoryExistsCi($to) && mb_strtolower($from, 'UTF-8') !== mb_strtolower($to, 'UTF-8')) {
            throw new HttpError(409, 'Nama kategori sudah dipakai.');
        }
        // Barang ikut berubah (ON UPDATE CASCADE)
        DB::table('categories')->where('name', $from)->update(['name' => $to]);

        return self::listCategories();
    }

    public static function deleteCategory(string $name): array
    {
        if (! in_array($name, self::listCategories(), true)) {
            throw new HttpError(404, 'Kategori tidak ditemukan.');
        }
        if (DB::table('products')->where('category', $name)->exists()) {
            throw new HttpError(409, 'Pindahkan atau hapus barang dalam kategori ini terlebih dahulu.');
        }
        DB::table('categories')->where('name', $name)->delete();

        return self::listCategories();
    }

    // ---------- Pengaturan ----------
    public static function parseMapsUrl(mixed $value): string
    {
        $s = Js::trim(is_scalar($value) ? (string) $value : '');
        if ($s === '') {
            return '';
        }
        if (Js::len($s) > 500) {
            throw new HttpError(400, 'Tautan peta terlalu panjang.');
        }
        $u = parse_url($s);
        if ($u === false || ! isset($u['scheme'], $u['host']) || preg_match('/[\s<>"\x00-\x1f]/', $s)) {
            throw new HttpError(400, 'Tautan peta tidak valid. Salin tautan dari Google Maps (tombol Bagikan).');
        }
        $h = strtolower($u['host']);
        $allowed = $h === 'google.com' || str_ends_with($h, '.google.com') || $h === 'goo.gl' || str_ends_with($h, '.goo.gl') || $h === 'g.page';
        if (strtolower($u['scheme']) !== 'https' || isset($u['user']) || isset($u['pass']) || ! $allowed || ! preg_match('#^https://#i', $s)) {
            throw new HttpError(400, 'Tautan peta harus berupa tautan https dari Google Maps.');
        }

        return $s;
    }

    public static function updateSettings(mixed $body): array
    {
        $body = is_array($body) ? $body : [];
        $name = self::text($body['shopName'] ?? null, 2, 60, 'Nama warung');
        $number = preg_replace('/\D/', '', is_scalar($body['whatsapp'] ?? null) ? (string) $body['whatsapp'] : '');
        if ($number !== '' && ! preg_match('/^62\d{8,13}$/', $number)) {
            throw new HttpError(400, 'Nomor WhatsApp harus diawali 62, misalnya 6281234567890.');
        }
        // Profil toko (opsional): hanya diubah bila dikirim
        $profile = null;
        if (isset($body['profile']) && is_array($body['profile'])) {
            $p = $body['profile'];
            $profile = [
                'profile_description' => self::optionalText($p['description'] ?? null, 400, 'Deskripsi toko'),
                'profile_address' => self::optionalText($p['address'] ?? null, 250, 'Alamat toko'),
                'profile_hours' => self::optionalText($p['hours'] ?? null, 80, 'Jam buka'),
                'profile_maps_url' => self::parseMapsUrl($p['mapsUrl'] ?? ''),
            ];
        }
        DB::transaction(function () use ($name, $number, $profile) {
            Settings::put('shop_name', $name);
            Settings::put('whatsapp_number', $number);
            foreach ($profile ?? [] as $k => $v) {
                Settings::put($k, $v);
            }
        });

        return Settings::get();
    }

    private static function setProfilePhotos(array $photos): void
    {
        Settings::put('profile_photos', json_encode(array_values($photos), JSON_UNESCAPED_SLASHES));
    }

    public static function addProfilePhoto(mixed $body): array
    {
        $photos = Settings::get()['profile']['photos'];
        if (count($photos) >= self::MAX_PROFILE_PHOTOS) {
            throw new HttpError(409, 'Maksimal '.self::MAX_PROFILE_PHOTOS.' foto toko. Hapus salah satu dulu.');
        }
        $url = Images::save(is_array($body) ? ($body['image'] ?? null) : null);
        self::setProfilePhotos([...$photos, $url]);

        return Settings::get()['profile']['photos'];
    }

    public static function removeProfilePhoto(string $file): array
    {
        $url = '/uploads/'.$file;
        $photos = Settings::get()['profile']['photos'];
        if (! in_array($url, $photos, true)) {
            throw new HttpError(404, 'Foto tidak ditemukan.');
        }
        self::setProfilePhotos(array_filter($photos, fn ($p) => $p !== $url));
        Images::remove($url);

        return Settings::get()['profile']['photos'];
    }
}
