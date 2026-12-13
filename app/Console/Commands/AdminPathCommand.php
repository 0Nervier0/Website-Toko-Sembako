<?php

namespace App\Console\Commands;

use App\Support\AdminPath;
use Illuminate\Console\Command;

class AdminPathCommand extends Command
{
    protected $signature = 'toko:admin-path
        {path? : Alamat yang diinginkan (huruf, angka, - atau _, 8–64 karakter). Kosongkan untuk dibuat acak}
        {--show : Hanya tampilkan alamat yang sekarang}
        {--force : Ganti alamat yang sudah ada}';

    protected $description = 'Membuat atau menampilkan alamat rahasia Panel admin (ADMIN_PATH di .env)';

    public function handle(): int
    {
        $current = AdminPath::current();
        $base = rtrim((string) config('app.url'), '/');

        if ($this->option('show')) {
            if (! $current) {
                $this->warn('Alamat Panel admin belum diatur. Jalankan: php artisan toko:admin-path');

                return self::FAILURE;
            }
            $this->line("Alamat Panel admin: {$base}/{$current}");

            return self::SUCCESS;
        }

        if ($current && ! $this->option('force') && $this->argument('path') === null) {
            $this->line("Alamat Panel admin sudah ada: {$base}/{$current}");
            $this->line('Untuk menggantinya: php artisan toko:admin-path --force');

            return self::SUCCESS;
        }

        $path = $this->argument('path') ?? AdminPath::generate();
        if (! AdminPath::isValid($path)) {
            $this->error('Alamat tidak valid. Pakai huruf, angka, - atau _ (8–64 karakter), dan bukan nama yang sudah dipakai website.');

            return self::FAILURE;
        }

        $env = base_path('.env');
        if (! is_file($env)) {
            $this->error('File .env belum ada. Salin dulu dari .env.example.');

            return self::FAILURE;
        }
        $content = file_get_contents($env);
        $content = preg_match('/^ADMIN_PATH=.*$/m', $content)
            ? preg_replace('/^ADMIN_PATH=.*$/m', 'ADMIN_PATH='.$path, $content)
            : rtrim($content, "\r\n").PHP_EOL.'ADMIN_PATH='.$path.PHP_EOL;
        file_put_contents($env, $content);

        if ($this->laravel->configurationIsCached()) {
            $this->call('config:clear');
        }
        if ($this->laravel->routesAreCached()) {
            $this->call('route:clear');
        }

        $this->info("Alamat Panel admin: {$base}/{$path}");
        $this->line('Simpan alamat ini baik-baik. Tidak ada tombol atau tautan ke Panel admin di website.');

        return self::SUCCESS;
    }
}
