<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

final class Settings
{
    public const PHOTO_PATTERN = '/^\/uploads\/[a-f0-9]{24}\.(jpg|png|webp)$/';

    public static function get(): array
    {
        $m = DB::table('settings')->pluck('value', 'key')->all();
        $photos = [];
        $decoded = json_decode($m['profile_photos'] ?? '[]', true);
        if (is_array($decoded)) {
            $photos = array_values(array_filter($decoded, fn ($p) => is_string($p) && preg_match(self::PHOTO_PATTERN, $p)));
        }

        return [
            'name' => ($m['shop_name'] ?? '') !== '' ? $m['shop_name'] : 'Toko Sri Binangkit',
            'whatsappNumber' => $m['whatsapp_number'] ?? '',
            'shippingFee' => (int) ($m['shipping_fee'] ?? 0),
            'currency' => 'id-ID',
            'profile' => [
                'description' => $m['profile_description'] ?? '',
                'address' => $m['profile_address'] ?? '',
                'hours' => $m['profile_hours'] ?? '',
                'mapsUrl' => $m['profile_maps_url'] ?? '',
                'photos' => $photos,
            ],
        ];
    }

    public static function put(string $key, string $value): void
    {
        DB::table('settings')->upsert([['key' => $key, 'value' => $value]], ['key'], ['value']);
    }
}
