<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

class Backup extends Command
{
    protected $signature = 'toko:backup {--keep=14 : Jumlah cadangan terbaru yang disimpan}';

    protected $description = 'Membuat cadangan database (aman saat website hidup)';

    public function handle(): int
    {
        $dir = (string) config('toko.backups_path');
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $stamp = now()->utc()->format('Ymd-Hi');
        $driver = DB::getDriverName();

        if ($driver === 'sqlite') {
            $target = $dir.DIRECTORY_SEPARATOR."toko-$stamp.db";
            if (file_exists($target)) {
                unlink($target);
            }
            DB::statement('VACUUM INTO ?', [$target]);
        } elseif (in_array($driver, ['mysql', 'mariadb'], true)) {
            $target = $dir.DIRECTORY_SEPARATOR."toko-$stamp.sql";
            $bin = (new ExecutableFinder)->find('mysqldump') ?? (new ExecutableFinder)->find('mariadb-dump');
            if (! $bin) {
                $this->error('mysqldump tidak ditemukan. Di Laragon: Menu > MySQL > mysqldump ada di folder bin MySQL, atau tambahkan ke PATH (Laragon > Menu > Tools > Path > Add Laragon to Path). Bisa juga ekspor lewat HeidiSQL.');

                return self::FAILURE;
            }
            $c = config("database.connections.$driver");
            $args = [$bin, '--single-transaction', '--routines', '--default-character-set=utf8mb4',
                '-h', (string) $c['host'], '-P', (string) $c['port'], '-u', (string) $c['username'], '--result-file='.$target, (string) $c['database']];
            $proc = new Process($args, null, ['MYSQL_PWD' => (string) $c['password']]);
            $proc->setTimeout(600)->run();
            if (! $proc->isSuccessful()) {
                $this->error('Gagal membuat cadangan: '.trim($proc->getErrorOutput()));

                return self::FAILURE;
            }
        } else {
            $this->error("Database $driver belum didukung oleh perintah ini.");

            return self::FAILURE;
        }

        // Simpan N cadangan terbaru
        $files = array_merge(glob($dir.DIRECTORY_SEPARATOR.'toko-*.db') ?: [], glob($dir.DIRECTORY_SEPARATOR.'toko-*.sql') ?: []);
        rsort($files);
        foreach (array_slice($files, max(1, (int) $this->option('keep'))) as $old) {
            @unlink($old);
        }
        $this->info("Cadangan dibuat: $target");
        $this->line('Foto produk ada di folder: '.config('toko.uploads_path').' (salin juga folder ini).');

        return self::SUCCESS;
    }
}
