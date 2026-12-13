<?php

namespace App\Support;

/** Alamat rahasia Panel admin (ADMIN_PATH di .env), misalnya "kelola-3f9a1c7e2b". */
final class AdminPath
{
    private const RESERVED = ['api', 'uploads', 'index.html', 'index.php', 'app.js', 'styles.css', 'favicon.ico', 'robots.txt', 'up', 'storage', 'build', 'admin'];

    public static function isValid(?string $path): bool
    {
        return is_string($path)
            && preg_match('/^[A-Za-z0-9_-]{8,64}$/', $path) === 1
            && ! in_array(strtolower($path), self::RESERVED, true);
    }

    /** Alamat yang berlaku, atau null bila belum diatur / tidak valid (panel admin tidak bisa dibuka). */
    public static function current(): ?string
    {
        $path = trim((string) config('toko.admin_path'), " /\t\n\r");

        return self::isValid($path) ? $path : null;
    }

    public static function generate(): string
    {
        return 'kelola-'.bin2hex(random_bytes(6));
    }
}
