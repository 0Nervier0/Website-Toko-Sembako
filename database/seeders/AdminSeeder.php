<?php

namespace Database\Seeders;

use App\Services\AdminAuth;
use Illuminate\Database\Seeder;

/** Membuat akun owner bila belum ada (kata sandi dari ADMIN_PASSWORD atau acak). */
class AdminSeeder extends Seeder
{
    public function run(): void
    {
        AdminAuth::ensureAdmin((string) config('toko.admin_password'), function (string $line) {
            if ($this->command) {
                $this->command->line($line);
            } else {
                fwrite(STDOUT, $line.PHP_EOL);
            }
        });
    }
}
