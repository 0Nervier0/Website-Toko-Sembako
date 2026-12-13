<?php

use App\Http\Controllers\StorefrontController;
use Illuminate\Support\Facades\Route;

// Halaman toko & Panel admin (satu halaman; app.js dan styles.css ada di folder public/)
Route::get('/', [StorefrontController::class, 'index']);
Route::get('/index.html', [StorefrontController::class, 'index']);

// Foto produk & foto toko yang diunggah dari Panel admin
Route::get('/uploads/{file}', [StorefrontController::class, 'upload'])->where('file', '[a-f0-9]{24}\.(jpg|png|webp)');
