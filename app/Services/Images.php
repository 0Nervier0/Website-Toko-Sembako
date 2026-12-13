<?php

namespace App\Services;

use App\Exceptions\HttpError;

/** Foto produk & foto toko: isi file diperiksa (bukan hanya ekstensi), nama file acak. */
final class Images
{
    public const MAX_BYTES = 1_500_000;

    public static function dir(): string
    {
        $dir = (string) config('toko.uploads_path');
        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        return $dir;
    }

    public static function detect(string $buf): ?string
    {
        if (strlen($buf) > 3 && str_starts_with($buf, "\xFF\xD8\xFF")) {
            return 'jpg';
        }
        if (strlen($buf) > 8 && str_starts_with($buf, "\x89PNG\r\n\x1A\n")) {
            return 'png';
        }
        if (strlen($buf) > 12 && substr($buf, 0, 4) === 'RIFF' && substr($buf, 8, 4) === 'WEBP') {
            return 'webp';
        }

        return null;
    }

    /** Menyimpan data URL base64 dan mengembalikan alamat /uploads/xxx.ext */
    public static function save(mixed $dataUrl): string
    {
        $s = is_string($dataUrl) ? $dataUrl : '';
        if (! preg_match('/^data:image\/(?:jpeg|png|webp);base64,([A-Za-z0-9+\/=]++)\z/', $s, $m)) {
            throw new HttpError(400, 'Format foto tidak didukung (gunakan JPG, PNG, atau WebP).');
        }
        $buf = base64_decode($m[1]);
        if ($buf === false) {
            throw new HttpError(400, 'Isi file bukan gambar yang valid.');
        }
        if (strlen($buf) > self::MAX_BYTES) {
            throw new HttpError(413, 'Ukuran foto terlalu besar.');
        }
        $ext = self::detect($buf);
        if (! $ext) {
            throw new HttpError(400, 'Isi file bukan gambar yang valid.');
        }
        $name = bin2hex(random_bytes(12)).'.'.$ext;
        if (file_put_contents(self::dir().DIRECTORY_SEPARATOR.$name, $buf) === false) {
            throw new HttpError(500, 'Gagal menyimpan foto. Coba lagi.');
        }

        return '/uploads/'.$name;
    }

    public static function remove(?string $url): void
    {
        if (! $url || ! preg_match(Settings::PHOTO_PATTERN, $url)) {
            return;
        }
        $file = self::dir().DIRECTORY_SEPARATOR.basename($url);
        if (is_file($file)) {
            @unlink($file);
        }
    }
}
