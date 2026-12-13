<?php

use App\Http\Controllers\AdminApiController as Admin;
use App\Http\Controllers\ShopApiController as Shop;
use Illuminate\Support\Facades\Route;

// ---------- Publik ----------
Route::get('/health', [Shop::class, 'health']);
Route::get('/shop', [Shop::class, 'shop']);
Route::post('/orders', [Shop::class, 'createOrder'])->middleware('json.body:20');
Route::post('/orders/status', [Shop::class, 'orderStatus'])->middleware('json.body:20');

// ---------- Admin ----------
Route::prefix('admin')->group(function () {
    Route::get('/me', [Admin::class, 'me']);
    Route::post('/login', [Admin::class, 'login'])->middleware('json.body:20');

    // Wajib login + header X-Requested-With (perlindungan CSRF)
    Route::middleware('admin')->group(function () {
        Route::post('/logout', [Admin::class, 'logout']);
        Route::get('/orders', [Admin::class, 'orders']);
        Route::patch('/orders/{id}', [Admin::class, 'updateOrder'])->middleware('json.body:20');
        Route::post('/sales', [Admin::class, 'createSale'])->middleware('json.body:20');

        Route::get('/stock-in', [Admin::class, 'stockIn']);
        Route::post('/stock-in', [Admin::class, 'saveStockIn'])->middleware('json.body:40');
        Route::post('/barcodes', [Admin::class, 'registerBarcode'])->middleware('json.body:20');

        Route::post('/products', [Admin::class, 'createProduct'])->middleware('json.body:3072');
        Route::put('/products/{id}', [Admin::class, 'updateProduct'])->middleware('json.body:3072');
        Route::delete('/products/{id}', [Admin::class, 'deleteProduct']);

        Route::post('/categories', [Admin::class, 'addCategory'])->middleware('json.body:20');
        Route::put('/categories', [Admin::class, 'renameCategory'])->middleware('json.body:20');
        Route::delete('/categories/{name}', [Admin::class, 'deleteCategory'])->where('name', '.*');

        Route::post('/profile/photos', [Admin::class, 'addProfilePhoto'])->middleware('json.body:3072');
        Route::delete('/profile/photos/{file}', [Admin::class, 'removeProfilePhoto']);
        Route::put('/settings', [Admin::class, 'updateSettings'])->middleware('json.body:20');

        Route::post('/password', [Admin::class, 'changePassword'])->middleware('json.body:20');
    });
});

Route::any('/{any?}', fn () => response()->json(['error' => 'Endpoint tidak ditemukan.'], 404))->where('any', '.*');
