<?php

namespace Database\Seeders;

use App\Support\Time;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/** Data awal toko. Aman dijalankan berulang: hanya mengisi yang masih kosong. */
class ShopSeeder extends Seeder
{
    public const CATEGORIES = ['Kebutuhan pokok', 'Snack & minuman', 'Sayur pre-order'];

    public const PRODUCTS = [
        ['id' => 'beras', 'name' => 'Beras Ramos', 'unit' => '5 kg', 'price' => 73500, 'category' => 'Kebutuhan pokok', 'emoji' => '🌾', 'stock' => 8, 'color' => '#f1ebd8', 'tag' => 'Sering dicari'],
        ['id' => 'minyak', 'name' => 'Minyak goreng', 'unit' => '1 liter', 'price' => 17500, 'category' => 'Kebutuhan pokok', 'emoji' => '🫙', 'stock' => 10, 'color' => '#f4ead2', 'tag' => ''],
        ['id' => 'telur', 'name' => 'Telur ayam', 'unit' => '1 kg', 'price' => 29000, 'category' => 'Kebutuhan pokok', 'emoji' => '🥚', 'stock' => 6, 'color' => '#f5ecde', 'tag' => 'Pilihan keluarga'],
        ['id' => 'gula', 'name' => 'Gula pasir', 'unit' => '1 kg', 'price' => 17500, 'category' => 'Kebutuhan pokok', 'emoji' => '🧂', 'stock' => 8, 'color' => '#e9eee4', 'tag' => ''],
        ['id' => 'mie', 'name' => 'Mi instan', 'unit' => 'per bungkus', 'price' => 3500, 'category' => 'Kebutuhan pokok', 'emoji' => '🍜', 'stock' => 24, 'color' => '#f4e9d1', 'tag' => ''],
        ['id' => 'air', 'name' => 'Air mineral', 'unit' => '600 ml', 'price' => 4000, 'category' => 'Snack & minuman', 'emoji' => '💧', 'stock' => 18, 'color' => '#e5eef0', 'tag' => 'Dingin'],
        ['id' => 'roti', 'name' => 'Roti isi', 'unit' => 'per bungkus', 'price' => 6000, 'category' => 'Snack & minuman', 'emoji' => '🥐', 'stock' => 8, 'color' => '#f2e4d4', 'tag' => ''],
        ['id' => 'biskuit', 'name' => 'Biskuit cokelat', 'unit' => 'per bungkus', 'price' => 8500, 'category' => 'Snack & minuman', 'emoji' => '🍪', 'stock' => 10, 'color' => '#eee6dd', 'tag' => ''],
        ['id' => 'susu', 'name' => 'Susu UHT', 'unit' => '250 ml', 'price' => 6500, 'category' => 'Snack & minuman', 'emoji' => '🥛', 'stock' => 12, 'color' => '#e8eddf', 'tag' => ''],
        ['id' => 'bayam', 'name' => 'Bayam hijau', 'unit' => 'per ikat', 'price' => 5000, 'category' => 'Sayur pre-order', 'emoji' => '🥬', 'stock' => 0, 'color' => '#e4eddf', 'tag' => 'Pre-order'],
        ['id' => 'wortel', 'name' => 'Wortel', 'unit' => 'per ½ kg', 'price' => 9000, 'category' => 'Sayur pre-order', 'emoji' => '🥕', 'stock' => 0, 'color' => '#f5e7d9', 'tag' => 'Pre-order'],
        ['id' => 'tomat', 'name' => 'Tomat segar', 'unit' => 'per ½ kg', 'price' => 10000, 'category' => 'Sayur pre-order', 'emoji' => '🍅', 'stock' => 0, 'color' => '#f2e4df', 'tag' => 'Pre-order'],
    ];

    public const SETTINGS = [
        'shop_name' => 'Toko Sri Binangkit',
        'whatsapp_number' => '6285136336150',
        'shipping_fee' => '1000',
        'profile_description' => 'Warung sembako untuk warga sekitar: kebutuhan pokok, camilan, dan sayur segar, diantar sampai depan pintu.',
        'profile_address' => '',
        'profile_hours' => 'Setiap hari · 05.00–21.00',
        'profile_maps_url' => '',
        'profile_photos' => '[]',
    ];

    public function run(): void
    {
        $now = Time::iso(now());
        DB::transaction(function () use ($now) {
            if (DB::table('categories')->count() === 0) {
                foreach (self::CATEGORIES as $i => $name) {
                    DB::table('categories')->insert(['name' => $name, 'position' => $i]);
                }
            }
            if (DB::table('products')->count() === 0) {
                foreach (self::PRODUCTS as $i => $p) {
                    DB::table('products')->insert($p + ['image' => '', 'description' => '', 'position' => $i, 'created_at' => $now, 'updated_at' => $now]);
                }
            }
            foreach (self::SETTINGS as $key => $value) {
                DB::table('settings')->insertOrIgnore(['key' => $key, 'value' => $value]);
            }
        });
    }
}
