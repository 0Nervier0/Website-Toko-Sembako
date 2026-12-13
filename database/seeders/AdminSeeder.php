<?php

namespace Database\Seeders;

use App\Services\AdminAuth;
use App\Support\AdminPath;
use Illuminate\Database\Seeder;

/** Membuat akun owner bila belum ada (kata sandi dari ADMIN_PASSWORD atau acak). */
class AdminSeeder extends Seeder
{
    public function run(): void
    {
        AdminAuth::ensureAdmin((string) config('toko.admin_password'), fn (string $line) => $this->say($line));

        $path = AdminPath::current();
        $this->say($path
            ? 'Alamat Panel admin: '.rtrim((string) config('app.url'), '/').'/'.$path
            : 'Alamat Panel admin belum diatur. Jalankan: php artisan toko:admin-path');
    }

    private function say(string $line): void
    {
        if ($this->command) {
            $this->command->line($line);
        } else {
            fwrite(STDOUT, $line.PHP_EOL);
        }
    }
}
