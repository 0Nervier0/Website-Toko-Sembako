<?php

use App\Http\Controllers\StorefrontController;
use App\Support\AdminPath;
use Illuminate\Support\Facades\Route;

// Halaman toko (satu halaman; app.js dan styles.css ada di folder public/)
Route::get('/', [StorefrontController::class, 'index']);
Route::get('/index.html', [StorefrontController::class, 'index']);

// Panel admin hanya lewat alamat rahasia dari ADMIN_PATH. Tidak ada tombol atau tautan ke sini di website.
if ($adminPath = AdminPath::current()) {
    Route::get('/'.$adminPath, [StorefrontController::class, 'admin']);
}

// Foto produk & foto toko yang diunggah dari Panel admin
Route::get('/uploads/{file}', [StorefrontController::class, 'upload'])->where('file', '[a-f0-9]{24}\.(jpg|png|webp)');
