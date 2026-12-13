<?php

return [
    // Kata sandi awal owner (min. 8 karakter). Dipakai HANYA saat akun admin belum ada.
    // Bila dikosongkan, dibuat kata sandi acak dan ditampilkan sekali di terminal.
    'admin_password' => env('ADMIN_PASSWORD', ''),

    // Alamat rahasia Panel admin, misalnya "kelola-3f9a1c7e2b" -> https://tokomu.com/kelola-3f9a1c7e2b
    // Huruf, angka, - atau _ (8–64 karakter). Bila kosong, Panel admin tidak bisa dibuka.
    // Buat otomatis dengan: php artisan toko:admin-path
    'admin_path' => env('ADMIN_PATH', ''),

    // Folder foto produk & foto toko. Di hosting, arahkan ke disk yang permanen.
    'uploads_path' => env('TOKO_UPLOADS_PATH') ?: storage_path('app/uploads'),

    // Folder cadangan database (php artisan toko:backup)
    'backups_path' => env('TOKO_BACKUPS_PATH') ?: storage_path('app/backups'),

    // Isi 1 bila di belakang proxy/hosting HTTPS (Cloudflare, Nginx, dll.)
    'trust_proxy' => in_array(env('TRUST_PROXY', '0'), ['1', 'true', true, 1], true),

    // auto | true | false  (cookie hanya lewat HTTPS)
    'cookie_secure' => (string) env('COOKIE_SECURE', 'auto'),

    'session_hours' => (int) env('SESSION_HOURS', 12) ?: 12,

    // Penundaan setelah kata sandi salah (milidetik), memperlambat tebak-tebakan
    'login_delay_ms' => (int) env('LOGIN_DELAY_MS', 400),

    'limits' => [
        'login' => (int) env('LIMIT_LOGIN', 5) ?: 5,     // percobaan gagal per 15 menit per IP
        'order' => (int) env('LIMIT_ORDER', 20) ?: 20,   // pesanan per jam per IP
        'status' => (int) env('LIMIT_STATUS', 40) ?: 40, // cek status per jam per IP
    ],
];
