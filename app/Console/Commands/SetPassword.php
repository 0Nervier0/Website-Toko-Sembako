<?php

namespace App\Console\Commands;

use App\Exceptions\HttpError;
use App\Services\AdminAuth;
use App\Support\Time;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class SetPassword extends Command
{
    protected $signature = 'toko:password {password? : Kata sandi baru (min. 8 karakter)}';

    protected $description = 'Mengatur ulang kata sandi owner (lupa kata sandi) dan mengeluarkan semua sesi lama';

    public function handle(): int
    {
        $pw = $this->argument('password') ?? $this->secret('Kata sandi baru (min. 8 karakter)');
        try {
            AdminAuth::validatePassword($pw);
        } catch (HttpError $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $hash = AdminAuth::hashPassword($pw);
        $admin = DB::table('admins')->where('username', AdminAuth::USERNAME)->first();
        if ($admin) {
            DB::table('admins')->where('id', $admin->id)->update(['password_hash' => $hash]);
        } else {
            DB::table('admins')->insert(['username' => AdminAuth::USERNAME, 'password_hash' => $hash, 'created_at' => Time::iso(now())]);
        }
        DB::table('admin_sessions')->delete();
        $this->info('Kata sandi owner diperbarui. Semua sesi lama dikeluarkan.');

        return self::SUCCESS;
    }
}
