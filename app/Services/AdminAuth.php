<?php

namespace App\Services;

use App\Exceptions\HttpError;
use App\Support\Time;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Throwable;

/** Satu akun owner, sesi di tabel admin_sessions (token di cookie HttpOnly, yang disimpan hanya hash-nya). */
final class AdminAuth
{
    public const USERNAME = 'owner';

    public static function hashPassword(string $password): string
    {
        return Hash::make($password);
    }

    public static function verifyPassword(string $password, ?string $stored): bool
    {
        try {
            return $stored !== null && Hash::check($password, $stored);
        } catch (Throwable) {
            return false;
        }
    }

    public static function validatePassword(mixed $pw): void
    {
        if (! is_string($pw) || mb_strlen($pw, 'UTF-8') < 8) {
            throw new HttpError(400, 'Kata sandi minimal 8 karakter.');
        }
        if (mb_strlen($pw, 'UTF-8') > 200) {
            throw new HttpError(400, 'Kata sandi terlalu panjang.');
        }
    }

    /** Membuat akun owner bila belum ada. Mengembalikan kata sandi acak bila dibuat otomatis. */
    public static function ensureAdmin(string $envPassword, callable $log): ?string
    {
        if (DB::table('admins')->exists()) {
            return null;
        }
        $password = $envPassword;
        $generated = false;
        if (mb_strlen($password) < 8) {
            $password = rtrim(strtr(base64_encode(random_bytes(12)), '+/', '-_'), '=');
            $generated = true;
        }
        DB::table('admins')->insert(['username' => self::USERNAME, 'password_hash' => self::hashPassword($password), 'created_at' => Time::iso(now())]);
        if ($generated) {
            $log('');
            $log('==============================================================');
            $log(' AKUN ADMIN DIBUAT. Simpan kata sandi ini (hanya tampil sekali):');
            $log("   Kata sandi owner: $password");
            $log(' Ganti lewat Panel admin > Pengaturan, atau: php artisan toko:password');
            $log('==============================================================');
            $log('');
        } else {
            $log('Akun admin dibuat dari variabel ADMIN_PASSWORD.');
        }

        return $generated ? $password : null;
    }

    private static function nowMs(): int
    {
        return (int) floor(microtime(true) * 1000);
    }

    /** @return array{token:string,expires:int} */
    public static function createSession(int $adminId, int $hours): array
    {
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $expires = self::nowMs() + $hours * 3_600_000;
        DB::table('admin_sessions')->where('expires_at', '<', self::nowMs())->delete();
        DB::table('admin_sessions')->insert(['token_hash' => hash('sha256', $token), 'admin_id' => $adminId, 'expires_at' => $expires]);

        return ['token' => $token, 'expires' => $expires];
    }

    public static function sessionFromRequest(Request $request): ?object
    {
        $token = $request->cookies->get('sid');
        if (! is_string($token) || $token === '') {
            return null;
        }
        $row = DB::table('admin_sessions as s')->join('admins as a', 'a.id', '=', 's.admin_id')
            ->where('s.token_hash', hash('sha256', $token))
            ->first(['s.token_hash', 's.admin_id', 's.expires_at', 'a.username']);
        if (! $row || (int) $row->expires_at < self::nowMs()) {
            return null;
        }

        return $row;
    }
}
